<?php
/**
 * Measures aggregation and dashboard queries on a synthetic dataset.
 *
 * Run with WP-CLI on the test site:
 *
 *     wp eval-file scripts/benchmark.php
 *     wp eval-file scripts/benchmark.php 100000
 *
 * What it measures, and what it does not: the rows are written straight into
 * this plugin's own tables, not created as WooCommerce orders. Aggregation and
 * the dashboard read those tables, so the figures below are the real cost of the
 * work they do. The collector — reading an order through the CRUD API — is
 * **not** measured here, and a hundred thousand real orders would take hours to
 * create on a shared test store.
 *
 * Everything it writes uses order ids from 900,000,000 up, and it deletes them
 * again, so it cannot collide with real data.
 *
 * @package Oxysoft\OxyProfit
 */

use Oxysoft\OxyProfit\Persistence\AggregateRepository;
use Oxysoft\OxyProfit\Persistence\Tables;
use Oxysoft\OxyProfit\Service\AggregationService;

global $wpdb;

$oxyprofit_base   = 900000000;
$oxyprofit_orders = isset( $args[0] ) ? max( 100, (int) $args[0] ) : 1000;
$oxyprofit_days   = 365;

WP_CLI::log( '' );
WP_CLI::log( sprintf( 'OxyProfit benchmark — %s orders over %d days', number_format_i18n( $oxyprofit_orders ), $oxyprofit_days ) );
WP_CLI::log( str_repeat( '-', 62 ) );

/**
 * Remove everything this script has ever written.
 *
 * @param int $base First synthetic order id.
 * @return void
 */
function oxyprofit_bench_clean( int $base ): void {
	global $wpdb;

	foreach ( array( Tables::LEDGER, Tables::ORDER_PROFIT, Tables::ITEM_PROFIT ) as $table ) {
		// phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Tables::name( $table ) . ' WHERE order_id >= %d', $base ) );
	}

	foreach ( array( Tables::DAILY_TOTALS, Tables::PRODUCT_DAILY, Tables::CATEGORY_DAILY, Tables::DIRTY_DAYS ) as $table ) {
		// phpcs:ignore WordPress.DB
		$wpdb->query( 'TRUNCATE TABLE ' . Tables::name( $table ) );
	}
}

oxyprofit_bench_clean( $oxyprofit_base );

// ------------------------------------------------------------------ generate.

$oxyprofit_start = microtime( true );

$oxyprofit_ledger = Tables::name( Tables::LEDGER );
$oxyprofit_orders_t = Tables::name( Tables::ORDER_PROFIT );
$oxyprofit_items_t  = Tables::name( Tables::ITEM_PROFIT );

$oxyprofit_now = current_time( 'mysql', true );

for ( $oxyprofit_i = 0; $oxyprofit_i < $oxyprofit_orders; $oxyprofit_i += 500 ) {
	$oxyprofit_events = array();
	$oxyprofit_rows   = array();
	$oxyprofit_lines  = array();

	$oxyprofit_upper = min( $oxyprofit_i + 500, $oxyprofit_orders );

	for ( $oxyprofit_n = $oxyprofit_i; $oxyprofit_n < $oxyprofit_upper; $oxyprofit_n++ ) {
		$id      = $oxyprofit_base + $oxyprofit_n;
		$day     = gmdate( 'Y-m-d', strtotime( '-' . ( $oxyprofit_n % $oxyprofit_days ) . ' days' ) );
		$product = 1000 + ( $oxyprofit_n % 200 );
		$cat     = 10 + ( $oxyprofit_n % 12 );

		// A plain order: sale, cost of goods, a payment fee.
		$sale = 2000 + ( $oxyprofit_n % 8000 );
		$cogs = (int) ( $sale * 0.45 );
		$fee  = (int) ( $sale * 0.029 ) + 25;
		$net  = $sale;
		$prof = $sale - $cogs - $fee;

		foreach ( array( array( 'SALE', $sale ), array( 'COGS', -$cogs ), array( 'GATEWAY_FEE', -$fee ) ) as $e ) {
			$oxyprofit_events[] = $wpdb->prepare(
				'(%s,%s,%d,%d,%d,%s,%d,%s,%d,%s,%s,%s,%s,%d,%s,%d)',
				sha1( $e[0] . $id ),
				$e[0],
				$id,
				'SALE' === $e[0] ? $product : 0,
				0,
				'EUR',
				$e[1],
				'EUR',
				$e[1],
				'SALE' === $e[0] ? '1.0000' : '0.0000',
				$day . ' 09:00:00',
				$day,
				'benchmark',
				1,
				$oxyprofit_now,
				0
			);
		}

		$oxyprofit_rows[] = $wpdb->prepare(
			'(%d,%s,%s,%s,%d,%d,%d,%d,%d,%d,%s,%d,%s)',
			$id,
			'completed',
			'EUR',
			'EUR',
			$sale,
			$net,
			$cogs,
			$fee,
			$prof,
			(int) ( $prof * 10000 / max( 1, $net ) ),
			$day,
			0,
			$oxyprofit_now
		);

		$oxyprofit_lines[] = $wpdb->prepare(
			'(%d,%d,%d,%d,%d,%s,%d,%d,%d,%d,%d,%s)',
			$id,
			$id,
			$product,
			0,
			$cat,
			'1.0000',
			$sale,
			$net,
			$cogs,
			$fee,
			$prof,
			$day
		);
	}

	// phpcs:ignore WordPress.DB
	$wpdb->query(
		"INSERT IGNORE INTO {$oxyprofit_ledger}
		 (event_key,event_type,order_id,product_id,variation_id,currency,amount_minor,
		  base_currency,base_amount_minor,quantity,event_at,event_date_local,source_type,
		  calculation_version,created_at,created_by)
		 VALUES " . implode( ',', $oxyprofit_events )
	);

	// phpcs:ignore WordPress.DB
	$wpdb->query(
		"REPLACE INTO {$oxyprofit_orders_t}
		 (order_id,status,currency,base_currency,gross_revenue_minor,net_revenue_minor,
		  product_cost_minor,gateway_fee_minor,contribution_profit_minor,margin_bp,
		  order_date_local,customer_id,calculated_at)
		 VALUES " . implode( ',', $oxyprofit_rows )
	);

	// phpcs:ignore WordPress.DB
	$wpdb->query(
		"REPLACE INTO {$oxyprofit_items_t}
		 (order_item_id,order_id,product_id,variation_id,primary_category_id,quantity,
		  gross_revenue_minor,net_revenue_minor,product_cost_minor,gateway_fee_minor,
		  contribution_profit_minor,order_date_local)
		 VALUES " . implode( ',', $oxyprofit_lines )
	);
}

$oxyprofit_gen = microtime( true ) - $oxyprofit_start;

// phpcs:ignore WordPress.DB
$oxyprofit_events_written = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$oxyprofit_ledger}" );

WP_CLI::log( sprintf( '  dataset      %s events written in %.1f s', number_format_i18n( $oxyprofit_events_written ), $oxyprofit_gen ) );

// --------------------------------------------------------------- aggregation.

$oxyprofit_aggregates = new AggregateRepository();
$oxyprofit_service    = new AggregationService( $oxyprofit_aggregates );

$oxyprofit_queued = $oxyprofit_service->queue_full_rebuild();

$oxyprofit_start = microtime( true );
while ( $oxyprofit_service->pending() > 0 ) {
	$oxyprofit_service->run( 100 );
}
$oxyprofit_agg = microtime( true ) - $oxyprofit_start;

WP_CLI::log(
	sprintf(
		'  aggregation  %d days rebuilt in %.1f s  (%.0f orders/s)',
		$oxyprofit_queued,
		$oxyprofit_agg,
		$oxyprofit_agg > 0 ? $oxyprofit_orders / $oxyprofit_agg : 0
	)
);

// ----------------------------------------------------------------- dashboard.

$oxyprofit_from = gmdate( 'Y-m-d', strtotime( '-90 days' ) );
$oxyprofit_to   = gmdate( 'Y-m-d' );

$oxyprofit_queries = array(
	'KPI, 90 giorni'      => 'SELECT COALESCE(SUM(net_revenue_minor),0), COALESCE(SUM(contribution_profit_minor),0), COALESCE(SUM(orders),0) FROM '
		. Tables::name( Tables::DAILY_TOTALS ) . ' WHERE date_local BETWEEN %s AND %s',
	'grafico giornaliero' => 'SELECT date_local, contribution_profit_minor FROM '
		. Tables::name( Tables::DAILY_TOTALS ) . ' WHERE date_local BETWEEN %s AND %s ORDER BY date_local',
	'top prodotti'        => 'SELECT product_id, SUM(contribution_profit_minor) p FROM '
		. Tables::name( Tables::PRODUCT_DAILY ) . ' WHERE date_local BETWEEN %s AND %s GROUP BY product_id ORDER BY p DESC LIMIT 20',
	'prodotti in perdita' => 'SELECT product_id, SUM(contribution_profit_minor) p FROM '
		. Tables::name( Tables::PRODUCT_DAILY ) . ' WHERE date_local BETWEEN %s AND %s GROUP BY product_id HAVING p < 0 ORDER BY p ASC LIMIT 20',
	'categorie'           => 'SELECT category_id, SUM(contribution_profit_minor) p FROM '
		. Tables::name( Tables::CATEGORY_DAILY ) . ' WHERE date_local BETWEEN %s AND %s GROUP BY category_id ORDER BY p DESC',
);

WP_CLI::log( '  dashboard' );

$oxyprofit_total = 0.0;

foreach ( $oxyprofit_queries as $oxyprofit_label => $oxyprofit_sql ) {
	$oxyprofit_start = microtime( true );

	// phpcs:ignore WordPress.DB
	$wpdb->get_results( $wpdb->prepare( $oxyprofit_sql, $oxyprofit_from, $oxyprofit_to ) );

	$oxyprofit_ms     = ( microtime( true ) - $oxyprofit_start ) * 1000;
	$oxyprofit_total += $oxyprofit_ms;

	WP_CLI::log( sprintf( '    %-22s %6.1f ms', $oxyprofit_label, $oxyprofit_ms ) );
}

WP_CLI::log( sprintf( '    %-22s %6.1f ms', 'TOTALE', $oxyprofit_total ) );

// phpcs:ignore WordPress.DB
$oxyprofit_daily_rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( Tables::DAILY_TOTALS ) );

WP_CLI::log( sprintf( '  righe lette per i KPI: %d (una per giorno)', $oxyprofit_daily_rows ) );
WP_CLI::log( sprintf( '  memoria di picco: %.0f MB', memory_get_peak_usage( true ) / 1048576 ) );

// ------------------------------------------------------------------- cleanup.

oxyprofit_bench_clean( $oxyprofit_base );

WP_CLI::log( str_repeat( '-', 62 ) );
WP_CLI::log( 'Dati sintetici rimossi.' );
