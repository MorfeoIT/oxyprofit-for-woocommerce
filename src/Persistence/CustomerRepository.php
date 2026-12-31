<?php
/**
 * What each customer has been worth.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Persistence;

/*
 * Table names cannot be bound as SQL placeholders, so the statements below
 * interpolate them. Those values come from the Tables constants and never from
 * a request; every other value is bound through prepare().
 *
 * Several queries take a list of customer keys, so their IN clause is a string of
 * %s placeholders built from the number of keys and handed to prepare() with the
 * keys themselves. The sniff cannot see a placeholder that is not written in the
 * literal, so it is silenced here rather than at ten separate call sites.
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

use Oxysoft\OxyProfit\Domain\CustomerKey;

/**
 * Builds the per-customer roll-up, and erases a person from it.
 *
 * Derived entirely from the order table, and rebuilt rather than incremented:
 * a customer's figures are the sum of their orders, and recomputing that sum
 * from scratch for the handful of customers who bought today is both cheap and
 * impossible to drift. An incremented total that has drifted is worse than no
 * total, because nothing announces it.
 *
 * No screen of this plugin reads the table back. It is kept on every
 * installation all the same, because a history cannot be started in arrears: a
 * shop that adds customer analysis next year finds its customers already there.
 *
 * See docs/profit-formulas.md section 14.
 */
final class CustomerRepository {

	/**
	 * Cost columns that make up what a customer cost to serve.
	 *
	 * The recovery is subtracted rather than added: a cost written back when
	 * goods returned saleable is not a cost.
	 *
	 * @var string
	 */
	private const COST_SUM = 'product_cost_minor + packaging_cost_minor + fulfillment_cost_minor
		+ shipping_cost_minor + gateway_fee_minor + marketplace_fee_minor + affiliate_fee_minor
		+ advertising_cost_minor + other_variable_cost_minor - cogs_recovery_minor';

	/**
	 * Recompute the rows for a set of customers.
	 *
	 * @param list<string> $keys Customer keys.
	 * @return int How many rows were written.
	 */
	public function rebuild( array $keys ): int {
		global $wpdb;

		$keys = array_values( array_unique( array_filter( $keys, static fn ( string $k ): bool => '' !== $k ) ) );

		if ( array() === $keys ) {
			return 0;
		}

		$orders    = Tables::name( Tables::ORDER_PROFIT );
		$customers = Tables::name( Tables::CUSTOMER );
		$in        = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$costs     = self::COST_SUM;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom tables, names from constants, every value bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT customer_key,
					MAX(customer_id) AS customer_id,
					COUNT(*) AS orders,
					MIN(order_date_local) AS first_order_date,
					MAX(order_date_local) AS last_order_date,
					COALESCE(SUM(net_revenue_minor),0) AS revenue,
					COALESCE(SUM({$costs}),0) AS cost,
					COALESCE(SUM(contribution_profit_minor),0) AS profit,
					COALESCE(SUM(refund_total_minor),0) AS refunds
				 FROM {$orders}
				 WHERE customer_key IN ({$in})
				 GROUP BY customer_key",
				$keys
			),
			ARRAY_A
		);

		$acquisition = $this->acquisition_costs( $keys );
		$now         = current_time( 'mysql', true );
		$written     = 0;

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key   = (string) $row['customer_key'];
			$first = (string) $row['first_order_date'];

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
			$wpdb->replace(
				$customers,
				array(
					'customer_key'           => $key,
					'customer_id'            => (int) $row['customer_id'],
					'orders'                 => (int) $row['orders'],
					'first_order_date'       => $first,
					'last_order_date'        => (string) $row['last_order_date'],
					'cohort_month'           => substr( $first, 0, 7 ),
					'lifetime_revenue_minor' => (int) $row['revenue'],
					'lifetime_cost_minor'    => (int) $row['cost'],
					'lifetime_profit_minor'  => (int) $row['profit'],
					'refund_minor'           => (int) $row['refunds'],
					'acquisition_cost_minor' => $acquisition[ $key ] ?? 0,
					'updated_at'             => $now,
				)
			);

			++$written;
		}

		// A customer whose orders have all been deleted must not linger with the
		// figures of orders that no longer exist.
		$this->forget_missing(
			$keys,
			array_values( array_map( static fn ( array $r ): string => (string) $r['customer_key'], is_array( $rows ) ? $rows : array() ) )
		);

		return $written;
	}

	/**
	 * The advertising cost booked on each customer's first order.
	 *
	 * This is the only acquisition cost the plugin can honestly claim to know:
	 * what was recorded against the order that won the customer. It is not a
	 * share of a monthly ad budget, and the screens say so.
	 *
	 * @param list<string> $keys Customer keys.
	 * @return array<string, int>
	 */
	private function acquisition_costs( array $keys ): array {
		global $wpdb;

		$orders = Tables::name( Tables::ORDER_PROFIT );
		$in     = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, every value bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.customer_key, o.advertising_cost_minor, o.order_id, o.order_date_local
				 FROM {$orders} o
				 WHERE o.customer_key IN ({$in})
				 ORDER BY o.order_date_local ASC, o.order_id ASC",
				$keys
			),
			ARRAY_A
		);

		$found = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key = (string) $row['customer_key'];

			// The query is ordered, so the first row seen for a key is the first
			// order that customer ever placed.
			if ( ! isset( $found[ $key ] ) ) {
				$found[ $key ] = (int) $row['advertising_cost_minor'];
			}
		}

		return $found;
	}

	/**
	 * Drop rows for customers who turned out to have no orders left.
	 *
	 * @param list<string> $asked Keys that were rebuilt.
	 * @param list<string> $found Keys that had orders.
	 * @return void
	 */
	private function forget_missing( array $asked, array $found ): void {
		global $wpdb;

		$gone = array_values( array_diff( $asked, $found ) );

		if ( array() === $gone ) {
			return;
		}

		$customers = Tables::name( Tables::CUSTOMER );
		$in        = implode( ',', array_fill( 0, count( $gone ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, every value bound through prepare().
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$customers} WHERE customer_key IN ({$in})", $gone ) );
	}

	/**
	 * The customers who ordered on any of these days.
	 *
	 * @param list<string> $days Dates, "Y-m-d".
	 * @return list<string>
	 */
	public function keys_for_days( array $days ): array {
		global $wpdb;

		$days = array_values( array_unique( array_filter( $days ) ) );

		if ( array() === $days ) {
			return array();
		}

		$orders = Tables::name( Tables::ORDER_PROFIT );
		$in     = implode( ',', array_fill( 0, count( $days ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, every value bound through prepare().
		$keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT customer_key FROM {$orders}
				 WHERE order_date_local IN ({$in}) AND customer_key <> ''",
				$days
			)
		);

		return is_array( $keys ) ? array_values( array_map( 'strval', $keys ) ) : array();
	}

	/**
	 * Every customer key there is, a page at a time.
	 *
	 * @param int $limit  Page size.
	 * @param int $offset Rows to skip.
	 * @return list<string>
	 */
	public function all_keys( int $limit = 500, int $offset = 0 ): array {
		global $wpdb;

		$orders = Tables::name( Tables::ORDER_PROFIT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, values bound through prepare().
		$keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT customer_key FROM {$orders}
				 WHERE customer_key <> ''
				 ORDER BY customer_key ASC
				 LIMIT %d OFFSET %d",
				max( 1, min( 5000, $limit ) ),
				max( 0, $offset )
			)
		);

		return is_array( $keys ) ? array_values( array_map( 'strval', $keys ) ) : array();
	}

	/**
	 * Replace a customer's identity with an anonymous one.
	 *
	 * Used by the personal-data eraser: the figures are financial records and
	 * stay, but they stop pointing at a person.
	 *
	 * @param string $key Key to erase.
	 * @return int How many order rows were re-keyed.
	 */
	public function erase( string $key ): int {
		global $wpdb;

		$parsed = CustomerKey::parse( $key );

		if ( null === $parsed || $parsed->is_erased() ) {
			return 0;
		}

		$orders    = Tables::name( Tables::ORDER_PROFIT );
		$customers = Tables::name( Tables::CUSTOMER );
		$erased    = CustomerKey::erased( $key )->value;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, values bound through prepare().
		$moved = (int) $wpdb->query(
			$wpdb->prepare( "UPDATE {$orders} SET customer_key = %s WHERE customer_key = %s", $erased, $key )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, value bound through prepare().
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$customers} WHERE customer_key = %s", $key ) );

		$this->rebuild( array( $erased ) );

		return $moved;
	}
}
