<?php
/**
 * What the dashboard asks the database.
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

use Oxysoft\OxyProfit\Domain\Period;

/**
 * Every query here reads an aggregate table and none reads the ledger.
 *
 * That is the whole design: a KPI over ninety days touches ninety rows,
 * whatever the store's order count. See docs/performance.md for the measured
 * result.
 */
final class ReportRepository {

	/**
	 * The columns a report can total.
	 *
	 * A fixed list, not something a caller names: these strings go into SQL as
	 * identifiers, which cannot be bound as placeholders.
	 *
	 * @return list<string>
	 */
	public static function columns(): array {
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
	 * Store-wide totals for a period.
	 *
	 * @param Period $period Range to total.
	 * @return array<string, float|int>
	 */
	public function totals( Period $period ): array {
		global $wpdb;

		$table = Tables::name( Tables::DAILY_TOTALS );
		$sums  = array();

		foreach ( self::columns() as $column ) {
			$sums[] = "COALESCE(SUM({$column}),0) AS {$column}";
		}

		$sums[] = 'COALESCE(SUM(orders),0) AS orders';
		$sums[] = 'COALESCE(SUM(units),0) AS units';

		$select = implode( ', ', $sums );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name and columns from constants, dates bound through prepare().
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT {$select} FROM {$table} WHERE date_local BETWEEN %s AND %s",
				$period->from,
				$period->to
			),
			ARRAY_A
		);

		$totals = array();

		foreach ( self::columns() as $column ) {
			$totals[ $column ] = is_array( $row ) ? (int) $row[ $column ] : 0;
		}

		$totals['orders'] = is_array( $row ) ? (int) $row['orders'] : 0;
		$totals['units']  = is_array( $row ) ? (float) $row['units'] : 0.0;

		return $totals;
	}

	/**
	 * Profit per day, with the empty days filled in.
	 *
	 * A day with no orders has no row. Left out, a chart would draw a shorter
	 * month and a quiet week would look like a busy one.
	 *
	 * @param Period $period Range to chart.
	 * @return array<string, int> Profit in minor units, keyed by date.
	 */
	public function daily_profit( Period $period ): array {
		global $wpdb;

		$table = Tables::name( Tables::DAILY_TOTALS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, dates bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT date_local, contribution_profit_minor
				 FROM {$table}
				 WHERE date_local BETWEEN %s AND %s",
				$period->from,
				$period->to
			),
			ARRAY_A
		);

		$found = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[ (string) $row['date_local'] ] = (int) $row['contribution_profit_minor'];
		}

		$series = array();

		foreach ( $period->days() as $day ) {
			$series[ $day ] = $found[ $day ] ?? 0;
		}

		return $series;
	}

	/**
	 * Products ranked by profit.
	 *
	 * @param Period $period Range to rank over.
	 * @param int    $limit  How many.
	 * @param bool   $worst  Worst first instead of best first.
	 * @return list<array<string, mixed>>
	 */
	public function products( Period $period, int $limit = 10, bool $worst = false ): array {
		global $wpdb;

		$table = Tables::name( Tables::PRODUCT_DAILY );
		$order = $worst ? 'ASC' : 'DESC';

		// A loss-making list is only interesting where there is a loss, so the
		// worst-first query says so rather than padding the table with
		// profitable products nobody asked about.
		$having = $worst ? 'HAVING profit < 0' : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name and sort direction from constants, values bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id, variation_id,
					SUM(contribution_profit_minor) AS profit,
					SUM(net_revenue_minor) AS revenue,
					SUM(product_cost_minor) AS cost,
					SUM(units) AS units
				 FROM {$table}
				 WHERE date_local BETWEEN %s AND %s
				 GROUP BY product_id, variation_id
				 {$having}
				 ORDER BY profit {$order}
				 LIMIT %d",
				$period->from,
				$period->to,
				max( 1, min( 100, $limit ) )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Orders in a range, newest first.
	 *
	 * @param Period $period Range to list.
	 * @param int    $limit  Page size.
	 * @param int    $offset Rows to skip.
	 * @return list<array<string, mixed>>
	 */
	public function orders( Period $period, int $limit = 50, int $offset = 0 ): array {
		global $wpdb;

		$table = Tables::name( Tables::ORDER_PROFIT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, every value bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT order_id, order_date_local, status, net_revenue_minor, product_cost_minor,
					shipping_cost_minor, gateway_fee_minor, refund_total_minor,
					contribution_profit_minor, margin_bp, flags, payment_method, country
				 FROM {$table}
				 WHERE order_date_local BETWEEN %s AND %s
				 ORDER BY order_date_local DESC, order_id DESC
				 LIMIT %d OFFSET %d",
				$period->from,
				$period->to,
				max( 1, min( 5000, $limit ) ),
				max( 0, $offset )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * How many orders a range holds.
	 *
	 * @param Period $period Range to count.
	 * @return int
	 */
	public function orders_count( Period $period ): int {
		global $wpdb;

		$table = Tables::name( Tables::ORDER_PROFIT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, dates bound through prepare().
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE order_date_local BETWEEN %s AND %s",
				$period->from,
				$period->to
			)
		);
	}

	/**
	 * Categories in a range.
	 *
	 * @param Period $period Range to group over.
	 * @return list<array<string, mixed>>
	 */
	public function categories( Period $period ): array {
		global $wpdb;

		$table = Tables::name( Tables::CATEGORY_DAILY );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, dates bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT category_id,
					SUM(orders) AS orders,
					SUM(units) AS units,
					SUM(net_revenue_minor) AS revenue,
					SUM(product_cost_minor) AS cost,
					SUM(contribution_profit_minor) AS profit
				 FROM {$table}
				 WHERE date_local BETWEEN %s AND %s
				 GROUP BY category_id
				 ORDER BY profit DESC",
				$period->from,
				$period->to
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Orders that were refunded, whole or in part.
	 *
	 * @param Period $period Range to list.
	 * @param int    $limit  Page size.
	 * @return list<array<string, mixed>>
	 */
	public function refunded_orders( Period $period, int $limit = 200 ): array {
		global $wpdb;

		$table = Tables::name( Tables::ORDER_PROFIT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, every value bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT order_id, order_date_local, gross_revenue_minor, refund_total_minor,
					cogs_recovery_minor, contribution_profit_minor, margin_bp
				 FROM {$table}
				 WHERE order_date_local BETWEEN %s AND %s AND refund_total_minor > 0
				 ORDER BY refund_total_minor DESC
				 LIMIT %d",
				$period->from,
				$period->to,
				max( 1, min( 5000, $limit ) )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Whether any figures exist at all.
	 *
	 * Used to tell "nothing sold in this range" apart from "the plugin has
	 * never calculated anything", which need different screens.
	 *
	 * @return bool
	 */
	public function has_any_data(): bool {
		global $wpdb;

		$table = Tables::name( Tables::DAILY_TOTALS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table with no core API, no input.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) > 0;
	}

	/**
	 * How many orders carry a flag that makes their figures unreliable.
	 *
	 * @param Period $period Range to check.
	 * @return int
	 */
	public function flagged_orders( Period $period ): int {
		global $wpdb;

		$table = Tables::name( Tables::ORDER_PROFIT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, dates bound through prepare().
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table}
				 WHERE order_date_local BETWEEN %s AND %s AND flags <> ''",
				$period->from,
				$period->to
			)
		);
	}
}
