<?php
/**
 * Pre-computed daily figures.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Persistence;

/*
 * Table names cannot be bound as SQL placeholders, so the statements below
 * interpolate one. That value always comes from the Tables constants and can
 * never come from a request; every other value is bound through prepare().
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

use Oxysoft\OxyProfit\Domain\EventType;

/**
 * The tables the dashboard reads instead of the ledger.
 *
 * A year of history is 365 rows here and hundreds of thousands of events
 * there. Everything in this class exists so that opening a dashboard never
 * touches the ledger.
 *
 * See docs/performance.md.
 */
final class AggregateRepository {

	/**
	 * Which column each event type accumulates into.
	 *
	 * Costruita quando serve, e non una costante.
	 *
	 * Non e' una costante perche' non puo' esserlo prima di PHP 8.2: leggere
	 * `->value` di un caso di enum dentro un'espressione costante e' un errore
	 * fatale su 8.1, e 8.1 e' quello che questo plugin dichiara di sostenere.
	 *
	 * @return array<string, string>
	 */
	private static function columns(): array {
		return array(
			EventType::SALE->value             => 'gross_revenue_minor',
			EventType::DISCOUNT->value         => 'discount_total_minor',
			EventType::REFUND->value           => 'refund_total_minor',
			EventType::COGS->value             => 'product_cost_minor',
			EventType::PACKAGING->value        => 'packaging_cost_minor',
			EventType::FULFILLMENT->value      => 'fulfillment_cost_minor',
			EventType::SHIPPING_REVENUE->value => 'shipping_revenue_minor',
			EventType::SHIPPING_COST->value    => 'shipping_cost_minor',
			EventType::GATEWAY_FEE->value      => 'gateway_fee_minor',
			EventType::MARKETPLACE_FEE->value  => 'marketplace_fee_minor',
			EventType::AFFILIATE_FEE->value    => 'affiliate_fee_minor',
			EventType::ADVERTISING_COST->value => 'advertising_cost_minor',
			EventType::COGS_RECOVERY->value    => 'cogs_recovery_minor',
		);
	}

	/**
	 * Note that a day's figures have moved.
	 *
	 * INSERT IGNORE on the primary key, so two orders saved in the same instant
	 * cannot lose one another's mark.
	 *
	 * @param list<string> $dates Site-local dates, "Y-m-d".
	 * @return void
	 */
	public function mark_dirty( array $dates ): void {
		$dates = array_values( array_unique( array_filter( $dates ) ) );

		if ( array() === $dates ) {
			return;
		}

		global $wpdb;

		$table = Tables::name( Tables::DIRTY_DAYS );
		$now   = current_time( 'mysql', true );

		$rows   = implode( ',', array_fill( 0, count( $dates ), '(%s,%s)' ) );
		$values = array();

		foreach ( $dates as $date ) {
			$values[] = $date;
			$values[] = $now;
		}

		// The placeholders are real: $rows is built from array_fill with a
		// literal '(%s,%s)' per date, so there are exactly two per value. The
		// sniff cannot see them because they arrive inside a variable.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See above.
		$sql = $wpdb->prepare( "INSERT IGNORE INTO {$table} (date_local, marked_at) VALUES {$rows}", $values );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table with no core API; the statement above is prepared.
		$wpdb->query( $sql );
	}

	/**
	 * The days waiting to be recomputed, oldest first.
	 *
	 * @param int $limit How many to take.
	 * @return list<string>
	 */
	public function dirty_days( int $limit = 50 ): array {
		global $wpdb;

		$table = Tables::name( Tables::DIRTY_DAYS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, limit bound through prepare().
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT date_local FROM {$table} ORDER BY date_local ASC LIMIT %d",
				max( 1, min( 500, $limit ) )
			)
		);

		return is_array( $rows ) ? array_values( array_map( 'strval', $rows ) ) : array();
	}

	/**
	 * Forget days that have been recomputed.
	 *
	 * @param list<string> $dates Dates to clear.
	 * @return void
	 */
	public function clear_dirty( array $dates ): void {
		if ( array() === $dates ) {
			return;
		}

		global $wpdb;

		$table        = Tables::name( Tables::DIRTY_DAYS );
		$placeholders = implode( ',', array_fill( 0, count( $dates ), '%s' ) );

		// As above: one literal '%s' per date, built by array_fill.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- See above.
		$sql = $wpdb->prepare( "DELETE FROM {$table} WHERE date_local IN ({$placeholders})", $dates );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table with no core API; the statement above is prepared.
		$wpdb->query( $sql );
	}

	/**
	 * How many days are waiting.
	 *
	 * @return int
	 */
	public function dirty_count(): int {
		global $wpdb;

		$table = Tables::name( Tables::DIRTY_DAYS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table with no core API, no input.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * Recompute one day's store-wide totals, straight from the ledger.
	 *
	 * From the ledger and not from the order rows, for one reason that matters:
	 * a refund carries its own date. Summing order rows by order date would put
	 * a June refund back into March and quietly reopen a closed month.
	 *
	 * @param string $date Site-local date, "Y-m-d".
	 * @return void
	 */
	public function rebuild_daily_totals( string $date ): void {
		global $wpdb;

		$ledger = Tables::name( Tables::LEDGER );

		// One row per event type present that day: eighteen at the very most.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, date bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT event_type, SUM(base_amount_minor) AS total
				 FROM {$ledger}
				 WHERE event_date_local = %s
				 GROUP BY event_type",
				$date
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || array() === $rows ) {
			$this->delete_daily_totals( $date );

			return;
		}

		$rows   = array_values( $rows );
		$totals = $this->empty_columns();
		$profit = 0;

		foreach ( $rows as $row ) {
			$amount  = (int) $row['total'];
			$profit += $amount;

			$column = self::columns()[ (string) $row['event_type'] ] ?? 'other_variable_cost_minor';

			$totals[ $column ] += abs( $amount );
		}

		// Orders and units are counted from the sale events alone: a refund is
		// not a second order, and counting one would inflate the order count of
		// any day that saw returns.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, date bound through prepare().
		$counts = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT order_id) AS orders, COALESCE(SUM(quantity),0) AS units
				 FROM {$ledger}
				 WHERE event_date_local = %s AND event_type = %s",
				$date,
				EventType::SALE->value
			),
			ARRAY_A
		);

		$totals['net_revenue_minor']         = $this->net_revenue( $rows );
		$totals['contribution_profit_minor'] = $profit;
		$totals['date_local']                = $date;
		$totals['orders']                    = is_array( $counts ) ? (int) $counts['orders'] : 0;
		$totals['units']                     = is_array( $counts ) ? (string) $counts['units'] : '0';
		$totals['updated_at']                = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
		$wpdb->replace( Tables::name( Tables::DAILY_TOTALS ), $totals );
	}

	/**
	 * Recompute one day's product and category figures.
	 *
	 * These come from the materialised line rows rather than from the ledger,
	 * because a line's share of the order-level costs is worked out when the
	 * order is calculated and is not something the ledger carries. The
	 * consequence is stated plainly in docs/profit-formulas.md section 10: the
	 * product view is dated by the sale, the daily totals by the event.
	 *
	 * @param string $date Site-local date, "Y-m-d".
	 * @return void
	 */
	public function rebuild_product_daily( string $date ): void {
		global $wpdb;

		$items = Tables::name( Tables::ITEM_PROFIT );

		$sums = $this->column_sums();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, date bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id, variation_id, COUNT(DISTINCT order_id) AS orders,
					COALESCE(SUM(quantity),0) AS units,
					COALESCE(SUM(refunded_quantity),0) AS refunded_units,
					{$sums}
				 FROM {$items}
				 WHERE order_date_local = %s
				 GROUP BY product_id, variation_id",
				$date
			),
			ARRAY_A
		);

		$this->delete_for_date( Tables::PRODUCT_DAILY, $date );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row['date_local'] = $date;
			$row['updated_at'] = current_time( 'mysql', true );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
			$wpdb->replace( Tables::name( Tables::PRODUCT_DAILY ), $row );
		}
	}

	/**
	 * Recompute one day's category figures.
	 *
	 * @param string $date Site-local date, "Y-m-d".
	 * @return void
	 */
	public function rebuild_category_daily( string $date ): void {
		global $wpdb;

		$items = Tables::name( Tables::ITEM_PROFIT );
		$sums  = $this->column_sums();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, date bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT primary_category_id AS category_id, COUNT(DISTINCT order_id) AS orders,
					COALESCE(SUM(quantity),0) AS units, {$sums}
				 FROM {$items}
				 WHERE order_date_local = %s
				 GROUP BY primary_category_id",
				$date
			),
			ARRAY_A
		);

		$this->delete_for_date( Tables::CATEGORY_DAILY, $date );

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row['date_local'] = $date;
			$row['updated_at'] = current_time( 'mysql', true );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
			$wpdb->replace( Tables::name( Tables::CATEGORY_DAILY ), $row );
		}
	}

	/**
	 * Every date that has events, oldest first. Used by a full rebuild.
	 *
	 * @return list<string>
	 */
	public function dates_with_events(): array {
		global $wpdb;

		$ledger = Tables::name( Tables::LEDGER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table with no core API, no input.
		$rows = $wpdb->get_col( "SELECT DISTINCT event_date_local FROM {$ledger} ORDER BY event_date_local ASC" );

		return is_array( $rows ) ? array_values( array_map( 'strval', $rows ) ) : array();
	}

	/**
	 * The stored totals for one day, or null.
	 *
	 * @param string $date Site-local date.
	 * @return array<string, mixed>|null
	 */
	public function daily_totals( string $date ): ?array {
		global $wpdb;

		$table = Tables::name( Tables::DAILY_TOTALS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, date bound through prepare().
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE date_local = %s", $date ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Sum of the revenue-side events for a day.
	 *
	 * @param list<array<string, mixed>> $rows Totals per event type.
	 * @return int
	 */
	private function net_revenue( array $rows ): int {
		$total = 0;

		foreach ( $rows as $row ) {
			$type = EventType::tryFrom( (string) $row['event_type'] );

			if ( null !== $type && $type->is_revenue() ) {
				$total += (int) $row['total'];
			}
		}

		return $total;
	}

	/**
	 * The money columns, all zero.
	 *
	 * @return array<string, int|string>
	 */
	private function empty_columns(): array {
		$columns = array();

		foreach ( $this->money_columns() as $column ) {
			$columns[ $column ] = 0;
		}

		return $columns;
	}

	/**
	 * `SUM(col) AS col` for every money column, for the group-by queries.
	 *
	 * @return string
	 */
	private function column_sums(): string {
		$parts = array();

		foreach ( $this->money_columns() as $column ) {
			$parts[] = "COALESCE(SUM({$column}),0) AS {$column}";
		}

		return implode( ', ', $parts );
	}

	/**
	 * The money columns shared by the aggregate tables.
	 *
	 * @return list<string>
	 */
	private function money_columns(): array {
		return array(
			'gross_revenue_minor',
			'discount_total_minor',
			'refund_total_minor',
			'net_revenue_minor',
			'product_cost_minor',
			'packaging_cost_minor',
			'fulfillment_cost_minor',
			'shipping_revenue_minor',
			'shipping_cost_minor',
			'gateway_fee_minor',
			'marketplace_fee_minor',
			'affiliate_fee_minor',
			'advertising_cost_minor',
			'other_variable_cost_minor',
			'cogs_recovery_minor',
			'contribution_profit_minor',
		);
	}

	/**
	 * Remove a day's totals when nothing is left to report.
	 *
	 * @param string $date Site-local date.
	 * @return void
	 */
	private function delete_daily_totals( string $date ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
		$wpdb->delete( Tables::name( Tables::DAILY_TOTALS ), array( 'date_local' => $date ), array( '%s' ) );
	}

	/**
	 * Clear one day from an aggregate table before rewriting it.
	 *
	 * Rows are deleted rather than updated because a product that stopped
	 * selling that day must disappear, not linger with yesterday's figures.
	 *
	 * @param string $table One of the Tables constants.
	 * @param string $date  Site-local date.
	 * @return void
	 */
	private function delete_for_date( string $table, string $date ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
		$wpdb->delete( Tables::name( $table ), array( 'date_local' => $date ), array( '%s' ) );
	}
}
