<?php
/**
 * Calculated profit for one order line.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * One line's own events plus its exact share of the order-level costs.
 *
 * The shares always add back up to the order total (invariant C1), so drilling
 * from an order into its lines never loses or invents a cent.
 */
final class ItemProfit {

	/**
	 * Hold one line's calculated profit.
	 *
	 * @param int             $order_item_id       Order item id.
	 * @param int             $product_id          Parent product id.
	 * @param int             $variation_id        Variation id, 0 when not a variation.
	 * @param int             $primary_category_id Attribution category, 0 when unknown.
	 * @param int             $quantity_scaled     Quantity multiplied by 10000.
	 * @param ProfitBreakdown $breakdown           Own events plus allocated shares.
	 * @param list<Flag>      $flags               Quality flags for this line.
	 */
	public function __construct(
		public readonly int $order_item_id,
		public readonly int $product_id,
		public readonly int $variation_id,
		public readonly int $primary_category_id,
		public readonly int $quantity_scaled,
		public readonly ProfitBreakdown $breakdown,
		public readonly array $flags = array()
	) {
	}

	/**
	 * Contribution profit for this line.
	 *
	 * @return Money
	 */
	public function contribution_profit(): Money {
		return $this->breakdown->contribution_profit();
	}

	/**
	 * Margin in basis points, or null when undefined.
	 *
	 * @return int|null
	 */
	public function margin_bp(): ?int {
		return $this->breakdown->margin_bp();
	}

	/**
	 * Profit per unit, or null when the quantity is zero.
	 *
	 * @return Money|null
	 */
	public function profit_per_unit(): ?Money {
		if ( 0 === $this->quantity_scaled ) {
			return null;
		}

		$profit = $this->contribution_profit();

		return Money::from_minor(
			Money::divide_round_half_up( $profit->minor() * 10000, $this->quantity_scaled ),
			$profit->currency()
		);
	}
}
