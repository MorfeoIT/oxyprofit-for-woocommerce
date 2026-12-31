<?php
/**
 * Asking the invariants whether they still hold.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Service;

/*
 * Table names cannot be bound as SQL placeholders, so the statements below
 * interpolate them. Those values come from the Tables constants and never from
 * a request; every other value is bound through prepare().
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

use Oxysoft\OxyProfit\Domain\IntegrityReport;
use Oxysoft\OxyProfit\Engine\ProfitEngine;
use Oxysoft\OxyProfit\Persistence\Tables;

/**
 * The plugin auditing itself.
 *
 * Every figure this plugin shows rests on a handful of invariants: an order's
 * profit is the sum of its events, a day's total is the sum of that day's
 * events, a customer is the sum of their orders. Each is asserted in the tests,
 * but a real shop has power cuts, half-finished imports, plugins that delete
 * rows and databases that get restored from yesterday. So the invariants are
 * checked against the real data as well, and the answer is a list of order
 * numbers rather than a reassurance.
 *
 * Nothing here writes. Repair is a deliberate act, on its own screen, with its
 * own capability.
 *
 * See docs/architecture.md section 6 and docs/profit-formulas.md section 11.
 */
final class IntegrityChecker {

	/**
	 * How many offenders to name per check.
	 */
	private const SAMPLE = 10;

	/**
	 * Run every check.
	 *
	 * @return IntegrityReport
	 */
	public function run(): IntegrityReport {
		return IntegrityReport::start()
			->with( ...$this->orders_against_events() )
			->with( ...$this->items_against_orders() )
			->with( ...$this->days_against_events() )
			->with( ...$this->customers_against_orders() )
			->with( ...$this->sales_never_calculated() )
			->with( ...$this->days_waiting() )
			->with( ...$this->orders_with_a_missing_cost() )
			->with( ...$this->orders_from_an_older_calculation() );
	}

	/**
	 * Invariant B1: an order's profit is the sum of its ledger events.
	 *
	 * @return array{0: string, 1: bool, 2: int, 3: list<string>, 4: string, 5: string}
	 */
	private function orders_against_events(): array {
		global $wpdb;

		$orders = Tables::name( Tables::ORDER_PROFIT );
		$ledger = Tables::name( Tables::LEDGER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom tables, names from constants, no input.
		$rows = $wpdb->get_col(
			"SELECT o.order_id
			 FROM {$orders} o
			 LEFT JOIN (
				SELECT order_id, SUM(base_amount_minor) AS total
				FROM {$ledger}
				GROUP BY order_id
			 ) e ON e.order_id = o.order_id
			 WHERE COALESCE(e.total, 0) <> o.contribution_profit_minor"
		);

		$found = is_array( $rows ) ? $rows : array();

		return array(
			'orders_against_events',
			array() === $found,
			count( $found ),
			$this->sample( $found ),
			IntegrityReport::BROKEN,
			__( 'Every order must equal the sum of the events behind it.', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * Invariant C1: the item rows of an order sum to the order's own revenue.
	 *
	 * Including shipping: the engine allocates shipping revenue across the lines,
	 * so an item's net revenue already carries its share of it. Subtracting the
	 * shipping from the order side would count it twice — which is exactly what
	 * the first version of this check did, and the store told it so.
	 *
	 * Profit is not compared here, because order-level costs are allocated across
	 * items and the allocation has its own invariant. Revenue is the figure that
	 * must reconcile line by line.
	 *
	 * @return array{0: string, 1: bool, 2: int, 3: list<string>, 4: string, 5: string}
	 */
	private function items_against_orders(): array {
		global $wpdb;

		$orders = Tables::name( Tables::ORDER_PROFIT );
		$items  = Tables::name( Tables::ITEM_PROFIT );

		// An order with no item rows at all is left out: a refund-only or
		// shipping-only order is not a broken order.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom tables, names from constants, no input.
		$rows = $wpdb->get_col(
			"SELECT o.order_id
			 FROM {$orders} o
			 INNER JOIN (
				SELECT order_id, COUNT(*) AS lines_count, SUM(net_revenue_minor) AS revenue
				FROM {$items}
				GROUP BY order_id
			 ) i ON i.order_id = o.order_id
			 WHERE i.lines_count > 0
			   AND i.revenue <> o.net_revenue_minor"
		);

		$found = is_array( $rows ) ? $rows : array();

		return array(
			'items_against_orders',
			array() === $found,
			count( $found ),
			$this->sample( $found ),
			IntegrityReport::BROKEN,
			__( 'The lines of an order must add up to the order, shipping aside.', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * Invariant F1: a day's stored total is the sum of that day's events.
	 *
	 * Both directions: a day whose total disagrees, and a day with events and no
	 * total at all.
	 *
	 * @return array{0: string, 1: bool, 2: int, 3: list<string>, 4: string, 5: string}
	 */
	private function days_against_events(): array {
		global $wpdb;

		$totals = Tables::name( Tables::DAILY_TOTALS );
		$ledger = Tables::name( Tables::LEDGER );
		$dirty  = Tables::name( Tables::DIRTY_DAYS );

		// Days already queued for a rebuild are not failures: they are work in
		// progress, and reporting them would cry wolf after every single order.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom tables, names from constants, no input.
		$rows = $wpdb->get_col(
			"SELECT e.event_date_local
			 FROM (
				SELECT event_date_local, SUM(base_amount_minor) AS total
				FROM {$ledger}
				GROUP BY event_date_local
			 ) e
			 LEFT JOIN {$totals} t ON t.date_local = e.event_date_local
			 LEFT JOIN {$dirty} d ON d.date_local = e.event_date_local
			 WHERE d.date_local IS NULL
			   AND COALESCE(t.contribution_profit_minor, 0) <> e.total"
		);

		$found = is_array( $rows ) ? $rows : array();

		return array(
			'days_against_events',
			array() === $found,
			count( $found ),
			$this->sample( $found ),
			IntegrityReport::BROKEN,
			__( 'Every daily total must equal the sum of that day\'s events.', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * Invariant G1: a customer is the sum of their orders.
	 *
	 * @return array{0: string, 1: bool, 2: int, 3: list<string>, 4: string, 5: string}
	 */
	private function customers_against_orders(): array {
		global $wpdb;

		$orders    = Tables::name( Tables::ORDER_PROFIT );
		$customers = Tables::name( Tables::CUSTOMER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom tables, names from constants, no input.
		$rows = $wpdb->get_col(
			"SELECT c.customer_key
			 FROM {$customers} c
			 LEFT JOIN (
				SELECT customer_key, SUM(contribution_profit_minor) AS total, COUNT(*) AS orders
				FROM {$orders}
				GROUP BY customer_key
			 ) o ON o.customer_key = c.customer_key
			 WHERE COALESCE(o.total, 0) <> c.lifetime_profit_minor
				OR COALESCE(o.orders, 0) <> c.orders"
		);

		$found = is_array( $rows ) ? $rows : array();

		return array(
			'customers_against_orders',
			array() === $found,
			count( $found ),
			$this->sample( $found ),
			IntegrityReport::BROKEN,
			__( 'Every customer must equal the sum of their orders.', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * Orders that count as a sale and have never been calculated.
	 *
	 * A caveat rather than a breakage: nothing disagrees, there is simply work
	 * that has not been done — most often orders that predate the plugin.
	 *
	 * @return array{0: string, 1: bool, 2: int, 3: list<string>, 4: string, 5: string}
	 */
	private function sales_never_calculated(): array {
		$ids = $this->uncalculated_order_ids( 500 );

		return array(
			'sales_never_calculated',
			array() === $ids,
			count( $ids ),
			$this->sample( array_map( 'strval', $ids ) ),
			IntegrityReport::CAVEAT,
			__( 'Orders that count as a sale but have never been through the engine.', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * The orders that count as a sale and have no profit row.
	 *
	 * Read through WooCommerce rather than SQL, because with HPOS an order is not
	 * a post and the storage is WooCommerce's business, not this plugin's.
	 *
	 * @param int $limit How many to find.
	 * @return list<int>
	 */
	public function uncalculated_order_ids( int $limit = 50 ): array {
		global $wpdb;

		/**
		 * Filters the statuses that recognise a sale.
		 *
		 * @since 0.1.0
		 *
		 * @param list<string> $statuses Statuses, without the wc- prefix.
		 */
		$statuses = (array) apply_filters( 'oxyprofit_relevant_statuses', array( 'processing', 'completed' ) );

		$orders = wc_get_orders(
			array(
				'limit'  => max( 1, min( 2000, $limit * 4 ) ),
				'status' => array_map( 'strval', $statuses ),
				'return' => 'ids',
				'order'  => 'DESC',
			)
		);

		// wc_get_orders() is documented to return ids here, but its return type is
		// wide enough to include objects, so the cast is explicit.
		$ids = array();

		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			$ids[] = is_scalar( $order ) ? (int) $order : (int) $order->get_id();
		}

		if ( array() === $ids ) {
			return array();
		}

		$table = Tables::name( Tables::ORDER_PROFIT );
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, every id bound through prepare().
		$known = $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM {$table} WHERE order_id IN ({$in})", $ids ) );

		$missing = array_values( array_diff( $ids, array_map( 'intval', is_array( $known ) ? $known : array() ) ) );

		return array_slice( $missing, 0, $limit );
	}

	/**
	 * Days queued for a rebuild.
	 *
	 * @return array{0: string, 1: bool, 2: int, 3: list<string>, 4: string, 5: string}
	 */
	private function days_waiting(): array {
		global $wpdb;

		$dirty = Tables::name( Tables::DIRTY_DAYS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, no input.
		$rows = $wpdb->get_col( "SELECT date_local FROM {$dirty} ORDER BY date_local ASC" );

		$found = is_array( $rows ) ? $rows : array();

		return array(
			'days_waiting_to_be_rebuilt',
			array() === $found,
			count( $found ),
			$this->sample( $found ),
			IntegrityReport::CAVEAT,
			__( 'Days whose totals are queued for recomputation. Normal shortly after an order.', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * Orders whose figures are an upper bound.
	 *
	 * @return array{0: string, 1: bool, 2: int, 3: list<string>, 4: string, 5: string}
	 */
	private function orders_with_a_missing_cost(): array {
		global $wpdb;

		$orders = Tables::name( Tables::ORDER_PROFIT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, no input.
		$rows = $wpdb->get_col( "SELECT order_id FROM {$orders} WHERE flags <> '' ORDER BY order_date_local DESC" );

		$found = is_array( $rows ) ? $rows : array();

		return array(
			'orders_with_a_flag',
			array() === $found,
			count( $found ),
			$this->sample( $found ),
			IntegrityReport::CAVEAT,
			__( 'Orders missing a cost or otherwise incomplete: their profit is an upper bound.', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * Orders produced by an older version of the calculation.
	 *
	 * @return array{0: string, 1: bool, 2: int, 3: list<string>, 4: string, 5: string}
	 */
	private function orders_from_an_older_calculation(): array {
		global $wpdb;

		$orders = Tables::name( Tables::ORDER_PROFIT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, the version bound through prepare().
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT order_id FROM {$orders} WHERE calculation_version < %d",
				ProfitEngine::CALCULATION_VERSION
			)
		);

		$found = is_array( $rows ) ? $rows : array();

		return array(
			'orders_from_an_older_calculation',
			array() === $found,
			count( $found ),
			$this->sample( $found ),
			IntegrityReport::CAVEAT,
			__( 'Orders calculated by an earlier version of the formulas.', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * A readable handful of offenders.
	 *
	 * @param array<int, mixed> $rows Everything that failed.
	 * @return list<string>
	 */
	private function sample( array $rows ): array {
		return array_values( array_map( 'strval', array_slice( array_values( $rows ), 0, self::SAMPLE ) ) );
	}
}
