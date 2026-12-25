<?php
/**
 * Resolves what a product cost on a given date.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Engine;

use Oxysoft\OxyProfit\Domain\CostType;
use Oxysoft\OxyProfit\Domain\Currency;
use Oxysoft\OxyProfit\Domain\Money;

/**
 * Asks each configured source in turn, most authoritative first.
 *
 * Within a single source a variation-specific cost wins over the parent's,
 * because a variation cost is a deliberate statement; across sources the order
 * given at construction decides. The first source that returns anything wins,
 * and a cost of zero counts as an answer.
 *
 * See docs/profit-formulas.md section 5.
 */
final class CostEngine {

	/**
	 * Sources in priority order.
	 *
	 * @var list<CostSource>
	 */
	private readonly array $sources;

	/**
	 * Take the sources this engine will consult.
	 *
	 * @param list<CostSource> $sources Most authoritative first.
	 */
	public function __construct( array $sources ) {
		$this->sources = $sources;
	}

	/**
	 * Resolve one cost, or return null when no source knows.
	 *
	 * Null means unknown. Callers must not turn it into zero: the order is
	 * flagged MISSING_COST instead, and left out of margin averages.
	 *
	 * @param CostQuery $query What is being asked.
	 * @return ResolvedCost|null
	 */
	public function resolve( CostQuery $query ): ?ResolvedCost {
		foreach ( $this->sources as $source ) {
			if ( $query->is_variation() ) {
				$cost = $this->in_order_currency( $source->unit_cost( $query ), $query );

				if ( null !== $cost ) {
					return new ResolvedCost( $cost, $source->name() );
				}
			}

			$parent_query = $query->is_variation() ? $query->for_parent() : $query;
			$cost         = $this->in_order_currency( $source->unit_cost( $parent_query ), $query );

			if ( null !== $cost ) {
				return new ResolvedCost( $cost, $source->name(), $query->is_variation() );
			}
		}

		return null;
	}

	/**
	 * Bring a cost into the currency the order is billed in.
	 *
	 * Costs are normally recorded in the store's base currency. When an order
	 * is billed in something else, the cost is converted with the rate carried
	 * by the query, which the snapshot has already frozen. A cost in a third
	 * currency is treated as unknown rather than guessed at.
	 *
	 * @param Money|null $cost  Cost as the source returned it.
	 * @param CostQuery  $query The query being answered.
	 * @return Money|null
	 */
	private function in_order_currency( ?Money $cost, CostQuery $query ): ?Money {
		if ( null === $cost ) {
			return null;
		}

		$wanted = Currency::normalise( $query->currency );

		if ( $cost->currency() === $wanted ) {
			return $cost;
		}

		if ( '' !== $query->base_currency && $cost->currency() === Currency::normalise( $query->base_currency ) ) {
			return $cost->convert_to( $wanted, $query->base_to_order_rate_scaled );
		}

		return null;
	}

	/**
	 * Resolve every per-unit cost type for one line at once.
	 *
	 * @param int    $product_id   Parent product.
	 * @param int    $variation_id Variation, 0 when not a variation.
	 * @param string $date         Date the costs must be valid on, "Y-m-d".
	 * @param string $currency      Currency the answers must be in.
	 * @param int    $category_id   Attribution category, 0 when unknown.
	 * @param string $base_currency Store reporting currency.
	 * @param int    $base_to_order_rate_scaled Rate converting base amounts into $currency.
	 * @return array<string, ResolvedCost|null> Keyed by CostType value.
	 */
	public function resolve_all(
		int $product_id,
		int $variation_id,
		string $date,
		string $currency,
		int $category_id = 0,
		string $base_currency = '',
		int $base_to_order_rate_scaled = 1000000000000
	): array {
		$resolved = array();

		foreach ( CostType::cases() as $type ) {
			$resolved[ $type->value ] = $this->resolve(
				new CostQuery(
					$product_id,
					$variation_id,
					$type,
					$date,
					$currency,
					$category_id,
					$base_currency,
					$base_to_order_rate_scaled
				)
			);
		}

		return $resolved;
	}
}
