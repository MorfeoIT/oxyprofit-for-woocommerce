<?php
/**
 * What WooCommerce tells us about one order line.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Revenue figures only. Costs are resolved afterwards by the cost engine, so
 * this object stays a faithful reading of WooCommerce and nothing more.
 */
final class OrderItemInput {

	/**
	 * Read one order line's revenue figures.
	 *
	 * @param int   $order_item_id       Order item id.
	 * @param int   $product_id          Parent product id.
	 * @param int   $variation_id        Variation id, 0 when not a variation.
	 * @param int   $primary_category_id Attribution category, 0 when unknown.
	 * @param int   $quantity_scaled     Quantity multiplied by 10000.
	 * @param Money $line_subtotal       Line revenue before coupons.
	 * @param Money $line_total          Line revenue after coupons.
	 */
	public function __construct(
		public readonly int $order_item_id,
		public readonly int $product_id,
		public readonly int $variation_id,
		public readonly int $primary_category_id,
		public readonly int $quantity_scaled,
		public readonly Money $line_subtotal,
		public readonly Money $line_total
	) {
	}
}
