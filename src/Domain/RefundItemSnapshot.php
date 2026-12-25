<?php
/**
 * One line of a refund, frozen.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * What came back on one order line, and what it was worth.
 *
 * The unit cost is copied from the original sale's snapshot, not looked up
 * again: goods refunded in June are worth what they cost in March.
 */
final class RefundItemSnapshot {

	/**
	 * Freeze one refunded line.
	 *
	 * @param int             $order_item_id   Line being refunded.
	 * @param int             $product_id      Parent product.
	 * @param int             $variation_id    Variation, 0 when not a variation.
	 * @param int             $quantity_scaled Units returned, multiplied by 10000.
	 * @param Money           $amount          Revenue returned, positive.
	 * @param ReturnCondition $condition       What happened to the goods.
	 * @param Money|null      $unit_cogs       Unit cost from the original sale.
	 */
	public function __construct(
		public readonly int $order_item_id,
		public readonly int $product_id,
		public readonly int $variation_id,
		public readonly int $quantity_scaled,
		public readonly Money $amount,
		public readonly ReturnCondition $condition = ReturnCondition::UNKNOWN,
		public readonly ?Money $unit_cogs = null
	) {
	}

	/**
	 * The cost of goods written back, or null when none is.
	 *
	 * Null covers both "the goods are gone" and "we never knew what they cost":
	 * neither produces an event, and the second is already flagged on the order.
	 *
	 * @param bool $recover_when_unknown Store policy for unrecorded returns.
	 * @return Money|null
	 */
	public function cost_recovery( bool $recover_when_unknown = false ): ?Money {
		if ( null === $this->unit_cogs || 0 === $this->quantity_scaled ) {
			return null;
		}

		if ( ! $this->condition->recovers_cost( $recover_when_unknown ) ) {
			return null;
		}

		return $this->unit_cogs->multiply_by_scaled_quantity( $this->quantity_scaled );
	}
}
