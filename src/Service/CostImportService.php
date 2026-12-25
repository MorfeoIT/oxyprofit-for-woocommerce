<?php
/**
 * Applying a cost file to real products.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Service;

use Oxysoft\OxyProfit\Domain\CostType;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Import\CostImportRow;
use Oxysoft\OxyProfit\Import\ParsedCostFile;
use Oxysoft\OxyProfit\Persistence\CostHistoryRepository;

/**
 * Turns parsed rows into products, then into costs.
 *
 * Two passes, deliberately: {@see self::plan()} says what would happen and
 * writes nothing, {@see self::apply()} does it. A merchant about to change the
 * cost of eight hundred products should be able to read what is about to
 * happen first, and a plan that is not the thing that runs is not a plan — so
 * both go through the same resolution code.
 *
 * Changing a cost never moves a past order: orders carry the cost that was in
 * force when they were recognised, frozen in their snapshot. See invariant D1
 * in docs/profit-formulas.md.
 */
final class CostImportService {

	/**
	 * Outcome names, in the order a summary lists them.
	 */
	public const CREATED   = 'created';
	public const CHANGED   = 'changed';
	public const UNCHANGED = 'unchanged';
	public const SKIPPED   = 'skipped';
	public const FAILED    = 'failed';

	/**
	 * Products already resolved in this request, keyed by lookup string.
	 *
	 * A file of eight hundred rows for four hundred products would otherwise ask
	 * WooCommerce for the same SKU twice.
	 *
	 * @var array<string, array{0: int, 1: int}|null>
	 */
	private array $resolved = array();

	/**
	 * Take the repository costs are written to.
	 *
	 * @param CostHistoryRepository $costs Cost storage.
	 */
	public function __construct( private readonly CostHistoryRepository $costs ) {
	}

	/**
	 * What the file would do, without doing it.
	 *
	 * @param ParsedCostFile $file  Parsed file.
	 * @param int            $limit How many rows to describe individually.
	 * @return array{summary: array<string, int>, rows: list<array<string, mixed>>}
	 */
	public function plan( ParsedCostFile $file, int $limit = 200 ): array {
		return $this->walk( $file, false, $limit );
	}

	/**
	 * Do it.
	 *
	 * @param ParsedCostFile $file    Parsed file.
	 * @param int            $user_id Who asked.
	 * @param int            $limit   How many rows to describe individually.
	 * @return array{summary: array<string, int>, rows: list<array<string, mixed>>}
	 */
	public function apply( ParsedCostFile $file, int $user_id, int $limit = 200 ): array {
		return $this->walk( $file, true, $limit, $user_id );
	}

	/**
	 * Resolve, classify and optionally write every row.
	 *
	 * @param ParsedCostFile $file    Parsed file.
	 * @param bool           $write   Whether to store what is resolved.
	 * @param int            $limit   How many rows to describe individually.
	 * @param int            $user_id Who asked, when writing.
	 * @return array{summary: array<string, int>, rows: list<array<string, mixed>>}
	 */
	private function walk( ParsedCostFile $file, bool $write, int $limit, int $user_id = 0 ): array {
		$summary = array(
			self::CREATED   => 0,
			self::CHANGED   => 0,
			self::UNCHANGED => 0,
			self::SKIPPED   => 0,
			self::FAILED    => 0,
		);

		$described = array();

		foreach ( $file->rows as $row ) {
			$outcome = $this->row( $row, $write, $user_id );

			++$summary[ $outcome['outcome'] ];

			// Everything that failed is worth showing, and so is everything that
			// would change. Rows that say nothing new are left to the summary:
			// an exported template is mostly blank lines, and listing them all
			// would bury the handful of lines that matter.
			$interesting = in_array( $outcome['outcome'], array( self::FAILED, self::CREATED, self::CHANGED ), true );

			if ( $interesting && ( self::FAILED === $outcome['outcome'] || count( $described ) < $limit ) ) {
				$described[] = $outcome;
			}
		}

		return array(
			'summary' => $summary,
			'rows'    => $described,
		);
	}

	/**
	 * One row.
	 *
	 * @param CostImportRow $row     Parsed row.
	 * @param bool          $write   Whether to store it.
	 * @param int           $user_id Who asked.
	 * @return array<string, mixed>
	 */
	private function row( CostImportRow $row, bool $write, int $user_id ): array {
		if ( ! $row->is_valid() ) {
			return $this->outcome( $row, self::FAILED, implode( '; ', $row->errors ) );
		}

		// No cost written on the row: the file has nothing to say about this
		// product, which is what the blank lines of an exported template mean.
		if ( '' === $row->amount ) {
			return $this->outcome( $row, self::SKIPPED );
		}

		$target = $this->resolve( $row );

		if ( null === $target ) {
			return $this->outcome(
				$row,
				self::FAILED,
				sprintf( 'no product matches %s', $row->identifier() )
			);
		}

		[ $product_id, $variation_id ] = $target;

		$type = CostType::tryFrom( $row->cost_type );

		if ( null === $type ) {
			return $this->outcome( $row, self::FAILED, sprintf( 'unknown cost type %s', $row->cost_type ) );
		}

		try {
			$cost = Money::from_decimal_string( $row->amount, $row->currency );
		} catch ( \InvalidArgumentException $e ) {
			return $this->outcome( $row, self::FAILED, $e->getMessage() );
		}

		$current = $this->costs->history( $product_id, $variation_id, $type )->cost_at( $row->effective_from );

		if ( null !== $current && $current->equals( $cost ) ) {
			return $this->outcome( $row, self::UNCHANGED, '', $product_id, $variation_id, $current, $cost );
		}

		$outcome = null === $current ? self::CREATED : self::CHANGED;

		if ( $write ) {
			$stored = $this->costs->set_cost(
				$product_id,
				$variation_id,
				$type,
				$cost,
				$row->effective_from,
				'import',
				$user_id
			);

			if ( ! $stored ) {
				return $this->outcome( $row, self::FAILED, 'the cost could not be written', $product_id, $variation_id );
			}
		}

		return $this->outcome( $row, $outcome, '', $product_id, $variation_id, $current, $cost );
	}

	/**
	 * Describe what happened to a row.
	 *
	 * @param CostImportRow $row          The row.
	 * @param string        $outcome      One of the outcome constants.
	 * @param string        $message      Why, when it failed.
	 * @param int           $product_id   Resolved product, 0 when unresolved.
	 * @param int           $variation_id Resolved variation.
	 * @param Money|null    $before       Cost in force before.
	 * @param Money|null    $after        Cost the row asks for.
	 * @return array<string, mixed>
	 */
	private function outcome(
		CostImportRow $row,
		string $outcome,
		string $message = '',
		int $product_id = 0,
		int $variation_id = 0,
		?Money $before = null,
		?Money $after = null
	): array {
		return array(
			'line'           => $row->line,
			'identifier'     => $row->identifier(),
			'product_id'     => $product_id,
			'variation_id'   => $variation_id,
			'cost_type'      => $row->cost_type,
			'effective_from' => $row->effective_from,
			'outcome'        => $outcome,
			'message'        => $message,
			'before'         => $before?->to_decimal_string() ?? '',
			'after'          => $after?->to_decimal_string() ?? '',
			'currency'       => $row->currency,
		);
	}

	/**
	 * Find the product a row is talking about.
	 *
	 * @param CostImportRow $row Parsed row.
	 * @return array{0: int, 1: int}|null Product and variation ids, or null.
	 */
	private function resolve( CostImportRow $row ): ?array {
		$key = $row->sku . '|' . $row->product_id . '|' . $row->variation_id;

		if ( array_key_exists( $key, $this->resolved ) ) {
			return $this->resolved[ $key ];
		}

		$this->resolved[ $key ] = $this->look_up( $row );

		return $this->resolved[ $key ];
	}

	/**
	 * Resolve without the cache.
	 *
	 * A SKU wins over an id when a row carries both: it is the field a human
	 * edited, and the id column of an exported template is the one they left
	 * alone.
	 *
	 * @param CostImportRow $row Parsed row.
	 * @return array{0: int, 1: int}|null
	 */
	private function look_up( CostImportRow $row ): ?array {
		if ( '' !== $row->sku ) {
			$found = (int) wc_get_product_id_by_sku( $row->sku );

			return 0 === $found ? null : $this->split( $found );
		}

		if ( $row->variation_id > 0 ) {
			return $this->split( $row->variation_id );
		}

		return $row->product_id > 0 ? $this->split( $row->product_id ) : null;
	}

	/**
	 * Turn one post id into the product/variation pair the cost table keys on.
	 *
	 * @param int $id Product or variation id.
	 * @return array{0: int, 1: int}|null
	 */
	private function split( int $id ): ?array {
		$product = wc_get_product( $id );

		if ( ! $product instanceof \WC_Product ) {
			return null;
		}

		$parent = (int) $product->get_parent_id();

		return $parent > 0
			? array( $parent, (int) $product->get_id() )
			: array( (int) $product->get_id(), 0 );
	}
}
