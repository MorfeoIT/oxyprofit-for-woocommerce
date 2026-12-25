<?php
/**
 * A cost source backed by an array, for unit tests.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Support;

use Oxysoft\OxyProfit\Domain\CostHistory;
use Oxysoft\OxyProfit\Domain\CostInterval;
use Oxysoft\OxyProfit\Domain\CostType;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Engine\CostQuery;
use Oxysoft\OxyProfit\Engine\CostSource;

/**
 * Holds a CostHistory per (product, variation, cost type), so the engine can be
 * tested without a database.
 */
final class InMemoryCostSource implements CostSource {

	/**
	 * Histories keyed by "product:variation:type".
	 *
	 * @var array<string, CostHistory>
	 */
	private array $histories = array();

	/**
	 * @param string $name Identifier reported to the engine.
	 */
	public function __construct( private readonly string $name = 'memory' ) {
	}

	/**
	 * Record a cost taking effect on a date.
	 *
	 * @param int      $product_id     Parent product.
	 * @param int      $variation_id   Variation, 0 for the parent.
	 * @param CostType $type           Which cost.
	 * @param string   $amount         Decimal string.
	 * @param string   $effective_from Start date, "Y-m-d".
	 * @param string   $currency       Currency of the amount.
	 * @return self
	 */
	public function set(
		int $product_id,
		int $variation_id,
		CostType $type,
		string $amount,
		string $effective_from = '1970-01-01',
		string $currency = 'EUR'
	): self {
		$key = $this->key( $product_id, $variation_id, $type );

		$history = $this->histories[ $key ] ?? new CostHistory();

		$this->histories[ $key ] = $history->with_cost_from(
			Money::from_decimal_string( $amount, $currency ),
			$effective_from
		);

		return $this;
	}

	/**
	 * Record a closed interval directly.
	 *
	 * @param int      $product_id   Parent product.
	 * @param int      $variation_id Variation, 0 for the parent.
	 * @param CostType $type         Which cost.
	 * @param string   $amount       Decimal string.
	 * @param string   $from         Inclusive start, "Y-m-d".
	 * @param string   $to           Exclusive end, "Y-m-d".
	 * @param string   $currency     Currency of the amount.
	 * @return self
	 */
	public function set_interval(
		int $product_id,
		int $variation_id,
		CostType $type,
		string $amount,
		string $from,
		string $to,
		string $currency = 'EUR'
	): self {
		$key = $this->key( $product_id, $variation_id, $type );

		$existing = isset( $this->histories[ $key ] ) ? $this->histories[ $key ]->intervals() : array();

		$existing[] = new CostInterval(
			Money::from_decimal_string( $amount, $currency ),
			$from,
			$to
		);

		$this->histories[ $key ] = new CostHistory( $existing );

		return $this;
	}

	/**
	 * @inheritDoc
	 *
	 * @param CostQuery $query What is being asked.
	 * @return Money|null
	 */
	public function unit_cost( CostQuery $query ): ?Money {
		$key = $this->key( $query->product_id, $query->variation_id, $query->type );

		return isset( $this->histories[ $key ] )
			? $this->histories[ $key ]->cost_at( $query->date )
			: null;
	}

	/**
	 * @inheritDoc
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Build the lookup key.
	 *
	 * @param int      $product_id   Parent product.
	 * @param int      $variation_id Variation.
	 * @param CostType $type         Cost type.
	 * @return string
	 */
	private function key( int $product_id, int $variation_id, CostType $type ): string {
		return $product_id . ':' . $variation_id . ':' . $type->value;
	}
}
