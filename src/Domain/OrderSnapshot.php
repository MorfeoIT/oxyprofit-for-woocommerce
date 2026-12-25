<?php
/**
 * Frozen economic inputs for one order.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Everything the engine needs to compute an order's profit, and nothing else.
 *
 * The snapshot is persisted before the calculation runs. That is what makes
 * invariant D1 hold: a later change to a product's cost cannot reach an order
 * that was already snapshotted, because recalculation reads this object rather
 * than the current cost tables.
 *
 * See docs/profit-formulas.md section 6.
 */
final class OrderSnapshot {

	/**
	 * Freeze an order's economic inputs.
	 *
	 * @param int                  $order_id                Order this snapshot describes.
	 * @param string               $currency                Order currency.
	 * @param string               $base_currency           Store reporting currency.
	 * @param int                  $rate_scaled             Exchange rate multiplied by LedgerEvent::RATE_SCALE.
	 * @param string               $event_at                UTC timestamp, "Y-m-d H:i:s".
	 * @param string               $event_date_local        Site-local date, "Y-m-d".
	 * @param list<ItemSnapshot>   $items                   Order lines.
	 * @param Money                $shipping_revenue        Shipping charged to the customer.
	 * @param list<OrderLevelCost> $order_level_costs       Shipping cost, fees, manual expenses.
	 * @param int                  $calculation_version     Engine version.
	 * @param list<Flag>           $flags                   Flags known before calculation.
	 * @param int|null             $replacement_of_order_id Original order, when this is a replacement.
	 * @param list<RefundSnapshot> $refunds                 Refunds against this order.
	 * @param bool                 $recover_cost_when_unknown Store policy for unrecorded returns.
	 */
	public function __construct(
		public readonly int $order_id,
		public readonly string $currency,
		public readonly string $base_currency,
		public readonly int $rate_scaled,
		public readonly string $event_at,
		public readonly string $event_date_local,
		public readonly array $items,
		public readonly Money $shipping_revenue,
		public readonly array $order_level_costs = array(),
		public readonly int $calculation_version = 1,
		public readonly array $flags = array(),
		public readonly ?int $replacement_of_order_id = null,
		public readonly array $refunds = array(),
		public readonly bool $recover_cost_when_unknown = false
	) {
	}

	/**
	 * Whether this order exists to replace an earlier sale.
	 *
	 * @return bool
	 */
	public function is_replacement(): bool {
		return null !== $this->replacement_of_order_id;
	}

	/**
	 * What this order costs the business, for attribution to the sale it
	 * replaces.
	 *
	 * Only meaningful for a replacement: it is the sum of what was sent out
	 * again, which is exactly what the original sale has to absorb.
	 *
	 * @return Money
	 */
	public function replacement_cost(): Money {
		$total = Money::zero( $this->currency );

		foreach ( $this->items as $item ) {
			foreach ( array( $item->unit_cogs, $item->unit_packaging, $item->unit_fulfillment, $item->unit_other_cost ) as $unit_cost ) {
				$line = $item->line_cost( $unit_cost );

				if ( null !== $line ) {
					$total = $total->add( $line );
				}
			}
		}

		foreach ( $this->order_level_costs as $cost ) {
			$total = $total->add( $cost->magnitude );
		}

		return $total;
	}

	/**
	 * Whether the order is billed in the store's reporting currency.
	 *
	 * @return bool
	 */
	public function is_base_currency(): bool {
		return Currency::normalise( $this->currency ) === Currency::normalise( $this->base_currency );
	}
}
