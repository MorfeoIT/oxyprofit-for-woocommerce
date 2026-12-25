<?php
/**
 * Fluent builder for the scenarios in docs/test-plan.md.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Support;

use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\Flag;
use Oxysoft\OxyProfit\Domain\ItemSnapshot;
use Oxysoft\OxyProfit\Domain\LedgerEvent;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\OrderLevelCost;
use Oxysoft\OxyProfit\Domain\OrderSnapshot;
use Oxysoft\OxyProfit\Domain\RefundItemSnapshot;
use Oxysoft\OxyProfit\Domain\RefundSnapshot;
use Oxysoft\OxyProfit\Domain\ReturnCondition;

/**
 * Keeps the scenarios readable so the expected figures stay the focus.
 */
final class ScenarioBuilder {

	/**
	 * Lines added so far.
	 *
	 * @var list<ItemSnapshot>
	 */
	private array $items = array();

	/**
	 * Order-level costs added so far.
	 *
	 * @var list<OrderLevelCost>
	 */
	private array $costs = array();

	/**
	 * Refunds added so far.
	 *
	 * @var list<RefundSnapshot>
	 */
	private array $refunds = array();

	/**
	 * Whether an unrecorded return condition writes the cost back.
	 *
	 * @var bool
	 */
	private bool $recover_when_unknown = false;

	/**
	 * The sale this order replaces, if any.
	 *
	 * @var int|null
	 */
	private ?int $replacement_of = null;

	/**
	 * Order currency.
	 *
	 * @var string
	 */
	private string $currency = 'EUR';

	/**
	 * Reporting currency.
	 *
	 * @var string
	 */
	private string $base_currency = 'EUR';

	/**
	 * Exchange rate, scaled.
	 *
	 * @var int
	 */
	private int $rate_scaled = LedgerEvent::RATE_SCALE;

	/**
	 * Shipping charged to the customer.
	 *
	 * @var string
	 */
	private string $shipping_revenue = '0';

	/**
	 * Order id used by the built snapshot.
	 *
	 * @var int
	 */
	private int $order_id = 4242;

	/**
	 * Next order item id to hand out.
	 *
	 * @var int
	 */
	private int $next_item_id = 1;

	/**
	 * Site-local date of the order.
	 *
	 * @var string
	 */
	private string $date_local = '2026-08-11';

	/**
	 * Start a scenario.
	 *
	 * @return self
	 */
	public static function order(): self {
		return new self();
	}

	/**
	 * Use a foreign order currency with an explicit rate.
	 *
	 * @param string $currency      Order currency.
	 * @param string $base_currency Reporting currency.
	 * @param int    $rate_scaled   Rate multiplied by LedgerEvent::RATE_SCALE.
	 * @return self
	 */
	public function in_currency( string $currency, string $base_currency, int $rate_scaled ): self {
		$this->currency      = $currency;
		$this->base_currency = $base_currency;
		$this->rate_scaled   = $rate_scaled;

		return $this;
	}

	/**
	 * Add an order line.
	 *
	 * @param string      $subtotal     Line revenue before coupons.
	 * @param string|null $total        Line revenue after coupons, defaults to $subtotal.
	 * @param float       $quantity     Units sold.
	 * @param string|null $unit_cogs    Cost of goods per unit, null when unresolvable.
	 * @param string|null $packaging    Packaging cost per unit.
	 * @param string|null $fulfillment  Fulfillment cost per unit.
	 * @param int         $product_id   Product id.
	 * @param int         $variation_id Variation id.
	 * @return self
	 */
	public function item(
		string $subtotal,
		?string $total = null,
		float $quantity = 1,
		?string $unit_cogs = null,
		?string $packaging = null,
		?string $fulfillment = null,
		int $product_id = 101,
		int $variation_id = 0
	): self {
		$this->items[] = new ItemSnapshot(
			$this->next_item_id++,
			$product_id,
			$variation_id,
			0,
			(int) round( $quantity * 10000 ),
			$this->money( $subtotal ),
			$this->money( $total ?? $subtotal ),
			null === $unit_cogs ? null : $this->money( $unit_cogs ),
			null === $packaging ? null : $this->money( $packaging ),
			null === $fulfillment ? null : $this->money( $fulfillment )
		);

		return $this;
	}

	/**
	 * Set shipping revenue and, optionally, the real shipping cost.
	 *
	 * @param string      $revenue Charged to the customer.
	 * @param string|null $cost    Paid to the carrier.
	 * @return self
	 */
	public function shipping( string $revenue, ?string $cost = null ): self {
		$this->shipping_revenue = $revenue;

		if ( null !== $cost ) {
			$this->cost( EventType::SHIPPING_COST, $cost );
		}

		return $this;
	}

	/**
	 * Add an order-level cost.
	 *
	 * @param EventType $type      Kind of cost.
	 * @param string    $magnitude Amount as a decimal string.
	 * @param string    $reference Distinguishes repeated costs of one type.
	 * @return self
	 */
	public function cost( EventType $type, string $magnitude, string $reference = '' ): self {
		$this->costs[] = new OrderLevelCost( $type, $this->money( $magnitude ), $reference );

		return $this;
	}

	/**
	 * Add a percentage-plus-fixed fee computed on a stated base.
	 *
	 * @param EventType $type         Kind of fee.
	 * @param string    $base         Fee base as a decimal string.
	 * @param int       $basis_points Percentage rate in basis points.
	 * @param string    $fixed        Fixed component as a decimal string.
	 * @return self
	 */
	public function fee( EventType $type, string $base, int $basis_points, string $fixed = '0' ): self {
		$amount = $this->money( $base )->percentage( $basis_points )->add( $this->money( $fixed ) );

		$this->costs[] = new OrderLevelCost( $type, $amount );

		return $this;
	}

	/**
	 * Mark this order as replacing an earlier one.
	 *
	 * @param int $original_order_id The sale being made good.
	 * @return self
	 */
	public function replaces( int $original_order_id ): self {
		$this->replacement_of = $original_order_id;

		return $this;
	}

	/**
	 * Refund part or all of the order.
	 *
	 * Each entry of $items is `[ 'item' => order item id, 'amount' => decimal,
	 * 'quantity' => units, 'condition' => ReturnCondition ]`. The unit cost and
	 * the product ids are taken from the original line, exactly as the real
	 * collector does: refunded goods are worth what they cost when sold.
	 *
	 * @param list<array<string, mixed>> $items        Lines being refunded.
	 * @param string                     $shipping     Shipping returned.
	 * @param string                     $fee_reversal Payment fee written back.
	 * @param string                     $return_cost  Cost of taking the goods back.
	 * @return self
	 */
	public function refund(
		array $items,
		string $shipping = '0',
		string $fee_reversal = '0',
		string $return_cost = '0'
	): self {
		$lines = array();

		foreach ( $items as $entry ) {
			$original = $this->item_by_id( (int) $entry['item'] );

			$lines[] = new RefundItemSnapshot(
				(int) $entry['item'],
				null === $original ? 0 : $original->product_id,
				null === $original ? 0 : $original->variation_id,
				(int) round( (float) ( $entry['quantity'] ?? 0 ) * 10000 ),
				$this->money( (string) ( $entry['amount'] ?? '0' ) ),
				$entry['condition'] ?? ReturnCondition::UNKNOWN,
				$original?->unit_cogs
			);
		}

		$this->refunds[] = new RefundSnapshot(
			count( $this->refunds ) + 1,
			$this->date_local . ' 12:00:00',
			$this->date_local,
			$lines,
			$this->money( $shipping ),
			$this->money( $fee_reversal ),
			$this->money( $return_cost )
		);

		return $this;
	}

	/**
	 * Whether an unrecorded return condition writes the cost back.
	 *
	 * @param bool $recover Store policy.
	 * @return self
	 */
	public function recover_when_unknown( bool $recover = true ): self {
		$this->recover_when_unknown = $recover;

		return $this;
	}

	/**
	 * Find an original line by its id.
	 *
	 * @param int $order_item_id Line to find.
	 * @return ItemSnapshot|null
	 */
	private function item_by_id( int $order_item_id ): ?ItemSnapshot {
		foreach ( $this->items as $item ) {
			if ( $item->order_item_id === $order_item_id ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Freeze the scenario.
	 *
	 * @return OrderSnapshot
	 */
	public function build(): OrderSnapshot {
		return new OrderSnapshot(
			$this->order_id,
			$this->currency,
			$this->base_currency,
			$this->rate_scaled,
			$this->date_local . ' 09:00:00',
			$this->date_local,
			$this->items,
			$this->money( $this->shipping_revenue ),
			$this->costs,
			1,
			null === $this->replacement_of ? array() : array( Flag::REPLACEMENT ),
			$this->replacement_of,
			$this->refunds,
			$this->recover_when_unknown
		);
	}

	/**
	 * Parse an amount in the order currency.
	 *
	 * @param string $amount Decimal string.
	 * @return Money
	 */
	private function money( string $amount ): Money {
		return Money::from_decimal_string( $amount, $this->currency );
	}
}
