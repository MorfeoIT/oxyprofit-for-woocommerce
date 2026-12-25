<?php
/**
 * One immutable economic fact.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

use InvalidArgumentException;

/**
 * A single entry in the profit ledger.
 *
 * Events are created with a positive magnitude; the event type decides the
 * direction, so no caller can book a cost as income. The base-currency amount
 * is derived once, here, from the exchange rate captured at creation time.
 *
 * See docs/profit-formulas.md section 3.
 */
final class LedgerEvent {

	/**
	 * Exchange rate scaling factor, matching DECIMAL(24,12) in the schema.
	 */
	public const RATE_SCALE = 1000000000000;

	/**
	 * Signed amount in the order's own currency.
	 *
	 * @var Money
	 */
	public readonly Money $amount;

	/**
	 * Signed amount in the store's reporting currency.
	 *
	 * @var Money
	 */
	public readonly Money $base_amount;

	/**
	 * Build an event.
	 *
	 * @param EventType $type                Kind of economic fact.
	 * @param Money     $magnitude           Amount, sign supplied by the type.
	 * @param string    $base_currency       Reporting currency.
	 * @param int       $rate_scaled         Exchange rate multiplied by RATE_SCALE.
	 * @param int       $order_id            Owning order.
	 * @param int       $order_item_id       Owning item, 0 for order-level events.
	 * @param int       $product_id          Product, 0 when not applicable.
	 * @param int       $variation_id        Variation, 0 when not applicable.
	 * @param int       $quantity_scaled     Quantity multiplied by 10000.
	 * @param string    $source_type         Where the event came from.
	 * @param string    $source_reference    Disambiguates repeatable facts.
	 * @param string    $event_at            UTC timestamp, "Y-m-d H:i:s".
	 * @param string    $event_date_local    Site-local date, "Y-m-d".
	 * @param int       $calculation_version Engine version that produced it.
	 * @param bool      $is_reversal         Whether this undoes an earlier event of the same type.
	 * @throws InvalidArgumentException When the exchange rate is not positive.
	 */
	public function __construct(
		public readonly EventType $type,
		Money $magnitude,
		public readonly string $base_currency,
		public readonly int $rate_scaled,
		public readonly int $order_id,
		public readonly int $order_item_id,
		public readonly int $product_id,
		public readonly int $variation_id,
		public readonly int $quantity_scaled,
		public readonly string $source_type,
		public readonly string $source_reference,
		public readonly string $event_at,
		public readonly string $event_date_local,
		public readonly int $calculation_version,
		public readonly bool $is_reversal = false
	) {
		if ( $rate_scaled <= 0 ) {
			throw new InvalidArgumentException( 'Exchange rate must be positive.' );
		}

		// A reversal is the same type with the opposite sign, which is how a
		// refunded payment fee lands back in the payment fee column instead of
		// being buried in a generic adjustment. The link to what it undoes is
		// the shared type plus the source reference.
		$this->amount = $is_reversal
			? $type->signed( $magnitude )->negate()
			: $type->signed( $magnitude );

		$this->base_amount = $this->amount->currency() === Currency::normalise( $base_currency )
			? $this->amount
			: $this->amount->convert_to( $base_currency, $rate_scaled );
	}

	/**
	 * Deterministic idempotency key.
	 *
	 * Firing the same WooCommerce hook twice produces the same key, and the
	 * unique index on the ledger rejects the second write. This is what makes
	 * idempotency structural rather than a matter of hook ordering.
	 *
	 * @return string 40 character hex digest.
	 */
	public function key(): string {
		return sha1(
			implode(
				'|',
				array(
					$this->type->value,
					(string) $this->order_id,
					(string) $this->order_item_id,
					$this->source_type,
					$this->source_reference,
					(string) $this->calculation_version,
					$this->is_reversal ? 'reversal' : '',
				)
			)
		);
	}

	/**
	 * Whether this event belongs to a specific order item.
	 *
	 * @return bool
	 */
	public function is_item_level(): bool {
		return 0 !== $this->order_item_id;
	}
}
