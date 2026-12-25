<?php
/**
 * A request for one product's cost on one date.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Engine;

use Oxysoft\OxyProfit\Domain\CostType;

/**
 * Everything a cost source needs in order to answer, and nothing else.
 */
final class CostQuery {

	/**
	 * Describe the cost being looked for.
	 *
	 * @param int      $product_id   Parent product.
	 * @param int      $variation_id Variation, 0 when not a variation.
	 * @param CostType $type         Which cost is wanted.
	 * @param string   $date         Date the cost must be valid on, "Y-m-d".
	 * @param string   $currency     Currency the answer must be in.
	 * @param int      $category_id  Attribution category, 0 when unknown.
	 * @param string   $base_currency Store reporting currency, when costs are stored in it.
	 * @param int      $base_to_order_rate_scaled Rate converting base amounts into $currency, scaled by 10^12.
	 */
	public function __construct(
		public readonly int $product_id,
		public readonly int $variation_id,
		public readonly CostType $type,
		public readonly string $date,
		public readonly string $currency,
		public readonly int $category_id = 0,
		public readonly string $base_currency = '',
		public readonly int $base_to_order_rate_scaled = 1000000000000
	) {
	}

	/**
	 * The same query narrowed to the parent product.
	 *
	 * @return self
	 */
	public function for_parent(): self {
		return new self(
			$this->product_id,
			0,
			$this->type,
			$this->date,
			$this->currency,
			$this->category_id,
			$this->base_currency,
			$this->base_to_order_rate_scaled
		);
	}

	/**
	 * Whether this query is about a variation.
	 *
	 * @return bool
	 */
	public function is_variation(): bool {
		return 0 !== $this->variation_id;
	}
}
