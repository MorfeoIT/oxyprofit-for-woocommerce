<?php
/**
 * Versioned product costs.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Persistence;

/*
 * Table names cannot be bound as SQL placeholders, so every statement below
 * interpolates one. That value always comes from the Tables constants and can
 * never come from a request; every other value is bound through prepare().
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

use Oxysoft\OxyProfit\Domain\CostHistory;
use Oxysoft\OxyProfit\Domain\CostInterval;
use Oxysoft\OxyProfit\Domain\CostType;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Engine\CostQuery;
use Oxysoft\OxyProfit\Engine\CostSource;
use Oxysoft\OxyProfit\Service\AuditLogger;

/**
 * Stores cost intervals and answers "what did this cost on that date".
 *
 * Writing a new cost closes the interval that was open, so the series stays
 * non-overlapping. Nothing here ever rewrites a past interval's value: a
 * correction is a new interval, and the orders already snapshotted are
 * unaffected either way.
 */
final class CostHistoryRepository implements CostSource {

	/**
	 * Take the audit logger, or make one.
	 *
	 * @param AuditLogger|null $audit Records who changed a cost.
	 */
	public function __construct( private ?AuditLogger $audit = null ) {
		$this->audit = $audit ?? new AuditLogger();
	}

	/**
	 * Identify this source on the snapshot.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'history';
	}

	/**
	 * Look up the cost that was in force on the query's date.
	 *
	 * @param CostQuery $query What is being asked.
	 * @return Money|null
	 */
	public function unit_cost( CostQuery $query ): ?Money {
		global $wpdb;

		$table = Tables::name( Tables::COST_HISTORY );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, all values bound through prepare().
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT cost_minor, currency
				 FROM {$table}
				 WHERE product_id = %d
				   AND variation_id = %d
				   AND cost_type = %s
				   AND effective_from <= %s
				   AND (effective_to IS NULL OR effective_to > %s)
				 ORDER BY effective_from DESC
				 LIMIT 1",
				$query->product_id,
				$query->variation_id,
				$query->type->value,
				$query->date,
				$query->date
			),
			ARRAY_A
		);

		if ( null === $row ) {
			return null;
		}

		return Money::from_minor( (int) $row['cost_minor'], (string) $row['currency'] );
	}

	/**
	 * The whole series for one product and cost type.
	 *
	 * @param int      $product_id   Parent product.
	 * @param int      $variation_id Variation, 0 for the parent.
	 * @param CostType $type         Which cost.
	 * @return CostHistory
	 */
	public function history( int $product_id, int $variation_id, CostType $type ): CostHistory {
		global $wpdb;

		$table = Tables::name( Tables::COST_HISTORY );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, all values bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cost_minor, currency, effective_from, effective_to, source
				 FROM {$table}
				 WHERE product_id = %d AND variation_id = %d AND cost_type = %s
				 ORDER BY effective_from ASC",
				$product_id,
				$variation_id,
				$type->value
			),
			ARRAY_A
		);

		$intervals = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$intervals[] = new CostInterval(
				Money::from_minor( (int) $row['cost_minor'], (string) $row['currency'] ),
				(string) $row['effective_from'],
				null === $row['effective_to'] ? null : (string) $row['effective_to'],
				(string) $row['source']
			);
		}

		return new CostHistory( $intervals );
	}

	/**
	 * Record a cost taking effect on a date.
	 *
	 * Closes the interval that was open at that date and supersedes any later
	 * interval, mirroring CostHistory::with_cost_from() so the stored series
	 * and the in-memory one behave identically.
	 *
	 * @param int      $product_id     Parent product.
	 * @param int      $variation_id   Variation, 0 for the parent.
	 * @param CostType $type           Which cost.
	 * @param Money    $cost           Cost per unit.
	 * @param string   $effective_from Start date, "Y-m-d".
	 * @param string   $source         Where the value came from.
	 * @param int      $user_id        Author of the change.
	 * @return bool Whether the write succeeded.
	 */
	public function set_cost(
		int $product_id,
		int $variation_id,
		CostType $type,
		Money $cost,
		string $effective_from,
		string $source = 'manual',
		int $user_id = 0
	): bool {
		global $wpdb;

		$table = Tables::name( Tables::COST_HISTORY );

		// Read what was in force before, so the audit entry can say what
		// changed rather than only what it changed to.
		$previous = $this->history( $product_id, $variation_id, $type )->cost_at( $effective_from );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, table name from a constant, all values bound through prepare().
		$wpdb->query( 'START TRANSACTION' );

		// Anything starting on or after the new date is superseded outright.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, all values bound through prepare().
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table}
				 WHERE product_id = %d AND variation_id = %d AND cost_type = %s AND effective_from >= %s",
				$product_id,
				$variation_id,
				$type->value,
				$effective_from
			)
		);

		// Close whatever was still open before it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, all values bound through prepare().
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET effective_to = %s
				 WHERE product_id = %d AND variation_id = %d AND cost_type = %s
				   AND effective_from < %s
				   AND (effective_to IS NULL OR effective_to > %s)",
				$effective_from,
				$product_id,
				$variation_id,
				$type->value,
				$effective_from,
				$effective_from
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
		$inserted = $wpdb->insert(
			$table,
			array(
				'product_id'     => $product_id,
				'variation_id'   => $variation_id,
				'cost_type'      => $type->value,
				'currency'       => $cost->currency(),
				'cost_minor'     => $cost->minor(),
				'effective_from' => $effective_from,
				'effective_to'   => null,
				'source'         => $source,
				'created_at'     => current_time( 'mysql', true ),
				'created_by'     => $user_id,
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, transaction control.
		$wpdb->query( false === $inserted ? 'ROLLBACK' : 'COMMIT' );

		if ( false === $inserted ) {
			return false;
		}

		$this->audit?->record(
			AuditLogger::PRODUCT_COST,
			$product_id . ':' . $variation_id . ':' . $type->value,
			null === $previous ? 'create' : 'update',
			null === $previous ? null : array(
				'minor'    => $previous->minor(),
				'currency' => $previous->currency(),
			),
			array(
				'minor'          => $cost->minor(),
				'currency'       => $cost->currency(),
				'effective_from' => $effective_from,
				'source'         => $source,
			),
			'',
			$user_id
		);

		return true;
	}
}
