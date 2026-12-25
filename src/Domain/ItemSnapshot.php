<?php
/**
 * Frozen economic inputs for one order line.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * What the engine was told about one order item, at the moment the sale was
 * recognised.
 *
 * Costs are held **per unit**, exactly as the cost history stores them, so the
 * snapshot survives a later change to quantity or to the product's current
 * cost. A null cost means "not resolvable", which is not the same as zero and
 * is never treated as such.
 */
final class ItemSnapshot {

	/**
	 * Freeze one order line's economic inputs.
	 *
	 * @param int        $order_item_id       WooCommerce order item id.
	 * @param int        $product_id          Parent product id.
	 * @param int        $variation_id        Variation id, 0 when not a variation.
	 * @param int        $primary_category_id Attribution category, 0 when unknown.
	 * @param int        $quantity_scaled     Quantity multiplied by 10000.
	 * @param Money      $line_subtotal       Line revenue before coupons.
	 * @param Money      $line_total          Line revenue after coupons.
	 * @param Money|null $unit_cogs           Cost of goods per unit.
	 * @param Money|null $unit_packaging      Packaging cost per unit.
	 * @param Money|null $unit_fulfillment    Fulfillment cost per unit.
	 * @param Money|null $unit_other_cost     Any other per-unit variable cost.
	 */
	public function __construct(
		public readonly int $order_item_id,
		public readonly int $product_id,
		public readonly int $variation_id,
		public readonly int $primary_category_id,
		public readonly int $quantity_scaled,
		public readonly Money $line_subtotal,
		public readonly Money $line_total,
		public readonly ?Money $unit_cogs = null,
		public readonly ?Money $unit_packaging = null,
		public readonly ?Money $unit_fulfillment = null,
		public readonly ?Money $unit_other_cost = null
	) {
	}

	/**
	 * The reduction between list price and what was actually charged.
	 *
	 * Never negative: a line total above its subtotal is a data problem, not a
	 * negative discount, and is reported as no discount rather than as extra
	 * revenue.
	 *
	 * @return Money
	 */
	public function discount(): Money {
		$discount = $this->line_subtotal->subtract( $this->line_total );

		return $discount->is_negative()
			? Money::zero( $discount->currency() )
			: $discount;
	}

	/**
	 * Whether a cost of goods could be resolved for this line.
	 *
	 * @return bool
	 */
	public function has_cost(): bool {
		return null !== $this->unit_cogs;
	}

	/**
	 * A per-unit cost multiplied out over the line quantity.
	 *
	 * @param Money|null $unit_cost Cost per unit.
	 * @return Money|null
	 */
	public function line_cost( ?Money $unit_cost ): ?Money {
		if ( null === $unit_cost ) {
			return null;
		}

		return $unit_cost->multiply_by_scaled_quantity( $this->quantity_scaled );
	}
}
