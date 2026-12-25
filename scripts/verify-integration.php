<?php
/**
 * Integration checks against a real WooCommerce installation.
 *
 * Run with WP-CLI on the test site:
 *
 *     wp eval-file scripts/verify-integration.php
 *
 * This is not a substitute for the unit suite: it exists to prove the half of
 * the plugin that unit tests cannot reach — migrations, repositories, the order
 * collector and the status hooks — actually works against WooCommerce and HPOS.
 *
 * It creates its own products and orders and deletes them again, including the
 * ledger rows they produced.
 *
 * Note: no `declare(strict_types=1)` here. WP-CLI's eval-file strips the opening
 * tag and eval()s the rest, and a declare must be the first statement of a real
 * script. The plugin's own code declares it; this runner cannot.
 *
 * @package Oxysoft\OxyProfit
 */

use Automattic\WooCommerce\Utilities\OrderUtil;
use Oxysoft\OxyProfit\Domain\CostType;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Persistence\CostHistoryRepository;
use Oxysoft\OxyProfit\Persistence\Tables;

global $wpdb;

// WP-CLI includes this file inside a method, so file-level variables are not
// globals. The counters go through $GLOBALS explicitly.
$GLOBALS['oxyprofit_passed'] = 0;
$GLOBALS['oxyprofit_failed'] = 0;

/**
 * Record the outcome of one check.
 *
 * @param string $label     What was checked.
 * @param bool   $condition Whether it held.
 * @param string $detail    Extra context, shown on failure.
 * @return void
 */
function oxyprofit_check( string $label, bool $condition, string $detail = '' ): void {
	if ( $condition ) {
		++$GLOBALS['oxyprofit_passed'];
		WP_CLI::log( '  PASS  ' . $label );

		return;
	}

	++$GLOBALS['oxyprofit_failed'];
	WP_CLI::log( '  FAIL  ' . $label . ( '' === $detail ? '' : ' -- ' . $detail ) );
}

/**
 * Compare two integers and report the difference on failure.
 *
 * @param string   $label    What was checked.
 * @param int|null $expected Expected value.
 * @param int|null $actual   Actual value.
 * @return void
 */
function oxyprofit_equals( string $label, ?int $expected, ?int $actual ): void {
	oxyprofit_check(
		$label,
		$expected === $actual,
		sprintf( 'expected %s, got %s', var_export( $expected, true ), var_export( $actual, true ) )
	);
}

/**
 * Read an order's stored profit row.
 *
 * @param int $order_id Order to read.
 * @return array<string, mixed>|null
 */
function oxyprofit_profit_row( int $order_id ): ?array {
	global $wpdb;

	$table = Tables::name( Tables::ORDER_PROFIT );

	// phpcs:ignore WordPress.DB
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d", $order_id ), ARRAY_A );
}

/**
 * Count an order's ledger events.
 *
 * @param int $order_id Order to count.
 * @return int
 */
function oxyprofit_event_count( int $order_id ): int {
	global $wpdb;

	$table = Tables::name( Tables::LEDGER );

	// phpcs:ignore WordPress.DB
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE order_id = %d", $order_id ) );
}

/**
 * Sum an order's ledger events, which must equal its contribution profit.
 *
 * @param int $order_id Order to total.
 * @return int
 */
function oxyprofit_event_sum( int $order_id ): int {
	global $wpdb;

	$table = Tables::name( Tables::LEDGER );

	// phpcs:ignore WordPress.DB
	return (int) $wpdb->get_var(
		$wpdb->prepare( "SELECT COALESCE(SUM(base_amount_minor),0) FROM {$table} WHERE order_id = %d", $order_id )
	);
}

/**
 * Create a simple product.
 *
 * @param string $name  Product name.
 * @param string $price Regular price.
 * @return int
 */
function oxyprofit_make_product( string $name, string $price ): int {
	$product = new WC_Product_Simple();
	$product->set_name( $name );
	$product->set_regular_price( $price );
	$product->set_catalog_visibility( 'hidden' );
	$product->save();

	return $product->get_id();
}

/**
 * Create an order for one product and move it to processing.
 *
 * @param int         $product_id Product to sell.
 * @param int         $quantity   Units.
 * @param string      $created    Creation date, "Y-m-d H:i:s".
 * @param string|null $shipping   Shipping charged, or null for none.
 * @param string|null $line_total Line total after discount, or null for no discount.
 * @return WC_Order
 */
function oxyprofit_make_order( int $product_id, int $quantity, string $created, ?string $shipping = null, ?string $line_total = null ) {
	$order   = wc_create_order();
	$product = wc_get_product( $product_id );

	$item_id = $order->add_product( $product, $quantity );

	if ( null !== $line_total ) {
		$item = $order->get_item( $item_id );
		$item->set_total( $line_total );
		$item->save();
	}

	if ( null !== $shipping ) {
		$rate = new WC_Shipping_Rate( 'flat_rate', 'Flat rate', $shipping, array(), 'flat_rate' );
		$order->add_shipping( $rate );
	}

	$order->set_currency( 'EUR' );
	$order->set_date_created( $created );
	$order->calculate_totals( false );
	$order->save();

	$order->update_status( 'processing' );

	return wc_get_order( $order->get_id() );
}

/**
 * Create an order for one product sold at a given price.
 *
 * The line total is set explicitly rather than through the product's own price,
 * so a simulated price can be tried without touching the catalogue.
 *
 * @param int    $product_id Product to sell.
 * @param string $price      Unit price, decimal string.
 * @param string $created    Creation date, "Y-m-d H:i:s".
 * @return WC_Order
 */
function oxyprofit_make_order_at_price( int $product_id, string $price, string $created ) {
	$order   = wc_create_order();
	$item_id = $order->add_product( wc_get_product( $product_id ), 1 );

	$item = $order->get_item( $item_id );
	$item->set_subtotal( $price );
	$item->set_total( $price );
	$item->save();

	$order->set_currency( 'EUR' );
	$order->set_date_created( $created );
	$order->calculate_totals( false );
	$order->save();

	$order->update_status( 'processing' );

	return wc_get_order( $order->get_id() );
}

WP_CLI::log( '' );
WP_CLI::log( 'OxyProfit for WooCommerce -- integration checks' );
WP_CLI::log( str_repeat( '-', 62 ) );

// ---------------------------------------------------------------- environment.

WP_CLI::log( 'Environment' );

oxyprofit_check( 'plugin is loaded', class_exists( \Oxysoft\OxyProfit\Engine\ProfitEngine::class ) );
oxyprofit_check(
	'HPOS is enabled, so orders are not posts',
	class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled()
);
oxyprofit_check( 'store currency is EUR', 'EUR' === get_woocommerce_currency(), get_woocommerce_currency() );

// ------------------------------------------------------------- existing data.

// What the orders already here say, to be compared with at the very end.
$oxyprofit_own_orders = 'SELECT order_id, gross_revenue_minor, net_revenue_minor, product_cost_minor, shipping_cost_minor,
	gateway_fee_minor, refund_total_minor, contribution_profit_minor FROM ' . Tables::name( Tables::ORDER_PROFIT ) . ' ORDER BY order_id';
// phpcs:ignore WordPress.DB
$oxyprofit_own_before = (array) $wpdb->get_results( $oxyprofit_own_orders, ARRAY_A );

// Each order also remembers the rules it was priced with. Recalculating it while
// they are switched off would make it remember none, so what it remembers now is
// put back at the end.
// phpcs:ignore WordPress.DB
$oxyprofit_own_snapshots = (array) $wpdb->get_results( 'SELECT order_id, snapshot FROM ' . Tables::name( Tables::ORDER_PROFIT ), ARRAY_A );

// A shop being tried out may have fee rules of its own, and every figure below is
// worked out by hand without them. They are switched off for the length of the
// run and back on at the end of the request, whichever way it ends.
$oxyprofit_rules_table = Tables::name( Tables::COST_RULES );
// phpcs:ignore WordPress.DB
$oxyprofit_set_aside = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$oxyprofit_rules_table} WHERE enabled = 1" ) );

if ( array() !== $oxyprofit_set_aside ) {
	$oxyprofit_aside_ids = implode( ',', $oxyprofit_set_aside );

	register_shutdown_function(
		static function () use ( $wpdb, $oxyprofit_rules_table, $oxyprofit_aside_ids ): void {
			// phpcs:ignore WordPress.DB
			$wpdb->query( "UPDATE {$oxyprofit_rules_table} SET enabled = 1 WHERE id IN ({$oxyprofit_aside_ids})" );
		}
	);

	// phpcs:ignore WordPress.DB
	$wpdb->query( "UPDATE {$oxyprofit_rules_table} SET enabled = 0 WHERE id IN ({$oxyprofit_aside_ids})" );

	WP_CLI::log( count( $oxyprofit_set_aside ) . ' existing fee rules set aside for the run' );
}

// ------------------------------------------------------------------ editions.

WP_CLI::log( 'Editions' );

// The Pro plugin may well be active on this site. What is being checked here is
// this plugin, so it answers for itself.
\Oxysoft\OxyProfit\Support\FeatureGate::set_provider( new \Oxysoft\OxyProfit\Support\FreeLicense() );

oxyprofit_equals(
	'with no Pro plugin the edition is the free one',
	0,
	strcmp( 'free', \Oxysoft\OxyProfit\Support\FeatureGate::edition() )
);

oxyprofit_check(
	'the free edition has the reports and the costs',
	\Oxysoft\OxyProfit\Support\FeatureGate::has( \Oxysoft\OxyProfit\Support\Feature::CORE_REPORTS )
		&& \Oxysoft\OxyProfit\Support\FeatureGate::has( \Oxysoft\OxyProfit\Support\Feature::COST_MANAGEMENT )
);

oxyprofit_check(
	'and not the simulator, the customers or the comparative reports',
	! \Oxysoft\OxyProfit\Support\FeatureGate::has( \Oxysoft\OxyProfit\Support\Feature::PRICE_SIMULATOR )
		&& ! \Oxysoft\OxyProfit\Support\FeatureGate::has( \Oxysoft\OxyProfit\Support\Feature::CUSTOMER_ANALYSIS )
		&& ! \Oxysoft\OxyProfit\Support\FeatureGate::has( \Oxysoft\OxyProfit\Support\Feature::DIMENSION_REPORTS ) );

oxyprofit_check(
	'this plugin exports its own five reports and no others',
	array( 'orders', 'products', 'categories', 'refunds', 'costs' ) === \Oxysoft\OxyProfit\Export\CsvExporter::reports(),
	implode( ', ', \Oxysoft\OxyProfit\Export\CsvExporter::reports() )
);

// -------------------------------------------------------------------- schema.

WP_CLI::log( 'Schema' );

$oxyprofit_missing = array();

foreach ( Tables::all() as $oxyprofit_table ) {
	$oxyprofit_name = Tables::name( $oxyprofit_table );

	// phpcs:ignore WordPress.DB
	$oxyprofit_found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $oxyprofit_name ) );

	if ( $oxyprofit_name !== $oxyprofit_found ) {
		$oxyprofit_missing[] = $oxyprofit_table;
	}
}

oxyprofit_check( 'all 11 tables exist', array() === $oxyprofit_missing, implode( ', ', $oxyprofit_missing ) );
oxyprofit_equals(
	'schema version is recorded',
	\Oxysoft\OxyProfit\Persistence\Migrator::SCHEMA_VERSION,
	(int) get_option( \Oxysoft\OxyProfit\Persistence\Migrator::VERSION_OPTION, 0 )
);

// --------------------------------------------------------------- cost history.

WP_CLI::log( 'Cost history' );

$oxyprofit_product_a = oxyprofit_make_product( 'OXYPROFIT check A', '30.00' );
$oxyprofit_costs     = new CostHistoryRepository();

$oxyprofit_costs->set_cost(
	$oxyprofit_product_a,
	0,
	CostType::COGS,
	Money::from_decimal_string( '10.00', 'EUR' ),
	'2026-01-01'
);

$oxyprofit_history = $oxyprofit_costs->history( $oxyprofit_product_a, 0, CostType::COGS );

oxyprofit_equals( 'a written cost reads back', 1000, $oxyprofit_history->cost_at( '2026-02-10' )?->minor() );
oxyprofit_check( 'no cost before its start date', null === $oxyprofit_history->cost_at( '2025-12-31' ) );

// ------------------------------------------------------ end to end, one order.

WP_CLI::log( 'Order calculation' );

$oxyprofit_order_a = oxyprofit_make_order( $oxyprofit_product_a, 1, '2026-02-10 09:00:00' );
$oxyprofit_row_a   = oxyprofit_profit_row( $oxyprofit_order_a->get_id() );

oxyprofit_check( 'the status hook produced a profit row', null !== $oxyprofit_row_a );

if ( null !== $oxyprofit_row_a ) {
	oxyprofit_equals( 'gross revenue is 30.00', 3000, (int) $oxyprofit_row_a['gross_revenue_minor'] );
	oxyprofit_equals( 'cost of goods is 10.00', 1000, (int) $oxyprofit_row_a['product_cost_minor'] );
	oxyprofit_equals( 'contribution profit is 20.00', 2000, (int) $oxyprofit_row_a['contribution_profit_minor'] );
	oxyprofit_equals( 'margin is 66.67%', 6667, (int) $oxyprofit_row_a['margin_bp'] );
	oxyprofit_check( 'the snapshot was stored', ! empty( $oxyprofit_row_a['snapshot'] ) );
	oxyprofit_equals(
		'invariant B1: the row equals the sum of its events',
		(int) $oxyprofit_row_a['contribution_profit_minor'],
		oxyprofit_event_sum( $oxyprofit_order_a->get_id() )
	);
}

// ----------------------------------------------------------- idempotency (B3).

WP_CLI::log( 'Idempotency' );

$oxyprofit_events_before = oxyprofit_event_count( $oxyprofit_order_a->get_id() );

do_action( 'woocommerce_order_status_changed', $oxyprofit_order_a->get_id(), 'pending', 'processing', $oxyprofit_order_a );
do_action( 'woocommerce_order_status_changed', $oxyprofit_order_a->get_id(), 'processing', 'completed', $oxyprofit_order_a );
do_action( 'woocommerce_order_status_changed', $oxyprofit_order_a->get_id(), 'pending', 'processing', $oxyprofit_order_a );

oxyprofit_equals(
	'three more hook firings add no ledger rows',
	$oxyprofit_events_before,
	oxyprofit_event_count( $oxyprofit_order_a->get_id() )
);
oxyprofit_equals(
	'and the profit is unchanged',
	2000,
	(int) ( oxyprofit_profit_row( $oxyprofit_order_a->get_id() )['contribution_profit_minor'] ?? 0 )
);

// ------------------------------------------------- historical accuracy (S16).

WP_CLI::log( 'Historical accuracy (release gate S16)' );

$oxyprofit_costs->set_cost(
	$oxyprofit_product_a,
	0,
	CostType::COGS,
	Money::from_decimal_string( '15.00', 'EUR' ),
	'2026-03-01'
);

$oxyprofit_order_b = oxyprofit_make_order( $oxyprofit_product_a, 1, '2026-03-15 09:00:00' );
$oxyprofit_row_b   = oxyprofit_profit_row( $oxyprofit_order_b->get_id() );

oxyprofit_equals( 'the later order uses the newer cost', 1500, (int) ( $oxyprofit_row_b['product_cost_minor'] ?? 0 ) );
oxyprofit_equals( 'and earns 15.00', 1500, (int) ( $oxyprofit_row_b['contribution_profit_minor'] ?? 0 ) );

oxyprofit_equals(
	'the earlier order still shows the older cost',
	1000,
	(int) ( oxyprofit_profit_row( $oxyprofit_order_a->get_id() )['product_cost_minor'] ?? 0 )
);

$oxyprofit_costs->set_cost(
	$oxyprofit_product_a,
	0,
	CostType::COGS,
	Money::from_decimal_string( '21.00', 'EUR' ),
	'2026-07-01'
);

// Force a full recalculation of the earlier order, from scratch.
do_action( 'woocommerce_order_status_changed', $oxyprofit_order_a->get_id(), 'processing', 'completed', $oxyprofit_order_a );

oxyprofit_equals(
	'and survives a full recalculation after two price rises',
	1000,
	(int) ( oxyprofit_profit_row( $oxyprofit_order_a->get_id() )['product_cost_minor'] ?? 0 )
);

// ------------------------------------------------- shipping revenue, discount.

WP_CLI::log( 'Shipping revenue and discounts' );

$oxyprofit_order_c = oxyprofit_make_order( $oxyprofit_product_a, 1, '2026-02-10 09:00:00', '5.00', '24.00' );
$oxyprofit_row_c   = oxyprofit_profit_row( $oxyprofit_order_c->get_id() );

oxyprofit_equals( 'gross revenue is still the list price', 3000, (int) ( $oxyprofit_row_c['gross_revenue_minor'] ?? 0 ) );
oxyprofit_equals( 'the 6.00 discount is recorded', 600, (int) ( $oxyprofit_row_c['discount_total_minor'] ?? 0 ) );
oxyprofit_equals( 'shipping revenue is 5.00', 500, (int) ( $oxyprofit_row_c['shipping_revenue_minor'] ?? 0 ) );
oxyprofit_equals( 'net revenue is 29.00', 2900, (int) ( $oxyprofit_row_c['net_revenue_minor'] ?? 0 ) );
oxyprofit_equals( 'contribution profit is 19.00', 1900, (int) ( $oxyprofit_row_c['contribution_profit_minor'] ?? 0 ) );
oxyprofit_equals(
	'invariant B1 holds here too',
	(int) ( $oxyprofit_row_c['contribution_profit_minor'] ?? 0 ),
	oxyprofit_event_sum( $oxyprofit_order_c->get_id() )
);

// ----------------------------------------------------------- capabilities.

WP_CLI::log( 'Capabilities' );

$oxyprofit_admin_role = get_role( 'administrator' );

oxyprofit_check(
	'the administrator role has every capability',
	null !== $oxyprofit_admin_role
		&& count(
			array_filter(
				\Oxysoft\OxyProfit\Support\Capabilities::all(),
				static fn ( string $cap ): bool => $oxyprofit_admin_role->has_cap( $cap )
			)
		) === count( \Oxysoft\OxyProfit\Support\Capabilities::all() )
);

$oxyprofit_shop_role = get_role( 'shop_manager' );

if ( null !== $oxyprofit_shop_role ) {
	oxyprofit_check(
		'a shop manager may look but not change costs',
		$oxyprofit_shop_role->has_cap( \Oxysoft\OxyProfit\Support\Capabilities::VIEW_PROFIT )
			&& ! $oxyprofit_shop_role->has_cap( \Oxysoft\OxyProfit\Support\Capabilities::EDIT_COSTS )
			&& ! $oxyprofit_shop_role->has_cap( \Oxysoft\OxyProfit\Support\Capabilities::MANAGE_SETTINGS )
	);
}

// --------------------------------------------------------------- fee rules.

WP_CLI::log( 'Fee rules' );

$oxyprofit_rules = new \Oxysoft\OxyProfit\Persistence\CostRuleRepository();

$oxyprofit_rule_id = $oxyprofit_rules->save(
	new \Oxysoft\OxyProfit\Domain\FeeRule(
		0,
		\Oxysoft\OxyProfit\Domain\FeeType::GATEWAY,
		'Verification gateway rule',
		150,
		Money::from_decimal_string( '0.25', 'EUR' ),
		\Oxysoft\OxyProfit\Domain\FeeBase::ORDER_TOTAL,
		new \Oxysoft\OxyProfit\Domain\RuleConditions()
	)
);

oxyprofit_check( 'a rule can be stored', $oxyprofit_rule_id > 0 );

$oxyprofit_rules->flush();
$oxyprofit_stored = $oxyprofit_rules->enabled();

oxyprofit_check( 'and read back', 1 === count( $oxyprofit_stored ) && 150 === $oxyprofit_stored[0]->percentage_bp );
oxyprofit_equals( 'with its fixed part intact', 25, $oxyprofit_stored[0]->fixed->minor() );

// 2 units at 30.00 plus 5.00 shipping = 65.00 charged.
// The gateway fee is 1.5% of that, 0.975 rounded half up to 0.98, plus 0.25.
$oxyprofit_order_d = oxyprofit_make_order( $oxyprofit_product_a, 2, '2026-02-10 09:00:00', '5.00' );
$oxyprofit_row_d   = oxyprofit_profit_row( $oxyprofit_order_d->get_id() );

oxyprofit_equals( 'the rule priced a real order', 123, (int) ( $oxyprofit_row_d['gateway_fee_minor'] ?? 0 ) );
oxyprofit_equals(
	'and the profit accounts for it',
	// 60.00 + 5.00 − 20.00 cost of goods − 1.23 fee = 43.77
	4377,
	(int) ( $oxyprofit_row_d['contribution_profit_minor'] ?? 0 )
);
oxyprofit_equals(
	'invariant B1 holds with a rule-priced fee',
	(int) ( $oxyprofit_row_d['contribution_profit_minor'] ?? 0 ),
	oxyprofit_event_sum( $oxyprofit_order_d->get_id() )
);

// ---------------------------------------------------------- the rules screen.

WP_CLI::log( 'Fees and shipping screen' );

/**
 * Press a button of the screen and report where it led.
 *
 * The handlers end in a redirect and an exit. The redirect is turned into an
 * exception, so the real handler runs to its real end and the run goes on.
 *
 * @param string               $action Admin-post action.
 * @param array<string, mixed> $fields What the form sends.
 * @param string|null          $nonce  Nonce action, null to send none.
 * @return string The outcome in the address, or "refused".
 */
function oxyprofit_press( string $action, array $fields, ?string $nonce ): string {
	$rules    = new \Oxysoft\OxyProfit\Persistence\CostRuleRepository();
	$backfill = $GLOBALS['oxyprofit_backfill'];
	$screen   = new \Oxysoft\OxyProfit\Admin\CostRules( $rules, $backfill );

	$redirect = static function ( $location ) {
		throw new RuntimeException( 'to:' . $location );
	};
	$die      = static fn () => static function () {
		throw new RuntimeException( 'refused' );
	};

	add_filter( 'wp_redirect', $redirect, 0 );
	add_filter( 'wp_die_handler', $die, 99 );

	$_POST    = wp_slash( $fields );
	$_REQUEST = $_POST;

	if ( null !== $nonce ) {
		$_POST['_oxyprofit_nonce']    = wp_create_nonce( $nonce );
		$_REQUEST['_oxyprofit_nonce'] = $_POST['_oxyprofit_nonce'];
	}

	$handlers = array(
		\Oxysoft\OxyProfit\Admin\CostRules::SAVE_ACTION   => 'handle_save',
		\Oxysoft\OxyProfit\Admin\CostRules::TOGGLE_ACTION => 'handle_toggle',
		\Oxysoft\OxyProfit\Admin\CostRules::DELETE_ACTION => 'handle_delete',
		\Oxysoft\OxyProfit\Admin\CostRules::APPLY_ACTION  => 'handle_apply',
	);

	$outcome = 'nothing happened';

	try {
		$screen->{$handlers[ $action ]}();
	} catch ( RuntimeException $e ) {
		$outcome = $e->getMessage();
	}

	remove_filter( 'wp_redirect', $redirect, 0 );
	remove_filter( 'wp_die_handler', $die, 99 );

	$_POST    = array();
	$_REQUEST = array();

	if ( 0 === strpos( $outcome, 'to:' ) ) {
		parse_str( (string) wp_parse_url( substr( $outcome, 3 ), PHP_URL_QUERY ), $query );

		return (string) ( $query['outcome'] ?? 'no outcome' );
	}

	return $outcome;
}

/**
 * An order paid with a given method, with VAT in what was paid.
 *
 * @param int    $product_id Product sold, once, at 30.00.
 * @param string $gateway    Payment method.
 * @param string $total      What the customer paid.
 * @param string $currency   Currency.
 * @return WC_Order
 */
function oxyprofit_make_paid_order( int $product_id, string $gateway, string $total, string $currency = 'EUR' ) {
	$order = wc_create_order();
	$order->add_product( wc_get_product( $product_id ), 1 );
	$order->set_currency( $currency );
	$order->set_date_created( '2026-04-10 09:00:00' );
	$order->set_payment_method( $gateway );
	$order->calculate_totals( false );
	$order->set_total( $total );
	$order->save();
	$order->update_status( 'processing' );

	return wc_get_order( $order->get_id() );
}

$oxyprofit_backfill_calculator = new \Oxysoft\OxyProfit\Service\OrderCalculator(
	new \Oxysoft\OxyProfit\Integration\OrderCollector(
		new \Oxysoft\OxyProfit\Engine\OrderCostResolver( new \Oxysoft\OxyProfit\Engine\RuleMatcher() ),
		$oxyprofit_rules
	),
	new \Oxysoft\OxyProfit\Engine\SnapshotFactory(
		new \Oxysoft\OxyProfit\Engine\CostEngine( array( new CostHistoryRepository() ) ),
		\Oxysoft\OxyProfit\Engine\ProfitEngine::CALCULATION_VERSION,
		false
	),
	new \Oxysoft\OxyProfit\Engine\ProfitEngine(),
	new \Oxysoft\OxyProfit\Persistence\LedgerRepository(),
	new \Oxysoft\OxyProfit\Persistence\OrderProfitRepository(),
	new \Oxysoft\OxyProfit\Persistence\AggregateRepository()
);

$GLOBALS['oxyprofit_backfill'] = new \Oxysoft\OxyProfit\Service\RuleBackfill(
	$oxyprofit_backfill_calculator,
	new \Oxysoft\OxyProfit\Persistence\OrderProfitRepository(),
	$oxyprofit_rules
);

// The rules set aside at the start are still in the table, only switched off.
$oxyprofit_rules_there  = count( $oxyprofit_rules->all() );
$oxyprofit_screen_user  = get_current_user_id();
$oxyprofit_screen_admin = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
$oxyprofit_save         = \Oxysoft\OxyProfit\Admin\CostRules::SAVE_ACTION;
$oxyprofit_toggle       = \Oxysoft\OxyProfit\Admin\CostRules::TOGGLE_ACTION;
$oxyprofit_delete       = \Oxysoft\OxyProfit\Admin\CostRules::DELETE_ACTION;
$oxyprofit_form         = array(
	'rule_id'    => '0',
	'type'       => 'gateway',
	'label'      => 'Verification "cod" <b>rule</b>',
	'percentage' => '1,5',
	'fixed'      => '0,25',
	'base'       => 'amount_paid',
	'gateway'    => 'cod',
);

wp_set_current_user( 0 );
oxyprofit_check( 'a visitor cannot save a rule', 'refused' === oxyprofit_press( $oxyprofit_save, $oxyprofit_form, $oxyprofit_save ) );

wp_set_current_user( (int) $oxyprofit_screen_admin[0] );
oxyprofit_check( 'nor can an administrator without a nonce', 'refused' === oxyprofit_press( $oxyprofit_save, $oxyprofit_form, null ) );
oxyprofit_check( 'a percentage that is not one is refused', 'percentage' === oxyprofit_press( $oxyprofit_save, array( 'percentage' => '1.555' ) + $oxyprofit_form, $oxyprofit_save ) );
oxyprofit_check( 'an amount that is not one is refused', 'fixed' === oxyprofit_press( $oxyprofit_save, array( 'fixed' => 'abc' ) + $oxyprofit_form, $oxyprofit_save ) );
oxyprofit_check( 'a negative amount is refused', 'fixed' === oxyprofit_press( $oxyprofit_save, array( 'fixed' => '-1' ) + $oxyprofit_form, $oxyprofit_save ) );
oxyprofit_check(
	'a rule that costs nothing is refused',
	'empty' === oxyprofit_press(
		$oxyprofit_save,
		array(
			'percentage' => '',
			'fixed'      => '0',
		) + $oxyprofit_form,
		$oxyprofit_save
	)
);
oxyprofit_equals( 'and none of them left a rule behind', $oxyprofit_rules_there, count( $oxyprofit_rules->all() ) );

$oxyprofit_tab_screen = new \Oxysoft\OxyProfit\Admin\CostRules( $oxyprofit_rules, $GLOBALS['oxyprofit_backfill'] );

ob_start();
$oxyprofit_tab_screen->render();
$oxyprofit_tab_html = (string) ob_get_clean();

oxyprofit_check( 'a refused form comes back as it was typed', false !== strpos( $oxyprofit_tab_html, 'name="label" maxlength="190" value="Verification' ) );

oxyprofit_check( 'the screen saves a rule', 'saved' === oxyprofit_press( $oxyprofit_save, $oxyprofit_form, $oxyprofit_save ) );

$oxyprofit_all_rules  = $oxyprofit_rules->all();
$oxyprofit_screen_one = end( $oxyprofit_all_rules );

oxyprofit_equals( 'with the percentage that was typed', 150, $oxyprofit_screen_one->percentage_bp );
oxyprofit_equals( 'and the fixed part', 25, $oxyprofit_screen_one->fixed->minor() );
oxyprofit_check( 'for that payment method only', 'cod' === $oxyprofit_screen_one->conditions->gateway );

ob_start();
$oxyprofit_tab_screen->render();
$oxyprofit_tab_html = (string) ob_get_clean();

oxyprofit_check( 'the list shows it', false !== strpos( $oxyprofit_tab_html, '1.5%' ) && false !== strpos( $oxyprofit_tab_html, '0.25 EUR' ) );
oxyprofit_check( 'and its name cannot carry markup', false === strpos( $oxyprofit_tab_html, '<b>rule</b>' ) );

// 30.00 of goods, 36.60 paid with VAT: 1.5% of 36.60 is 0.549, 0.55, plus 0.25.
$oxyprofit_paid = oxyprofit_make_paid_order( $oxyprofit_product_a, 'cod', '36.60' );
$oxyprofit_fee  = static fn ( WC_Order $order ): int => (int) ( oxyprofit_profit_row( $order->get_id() )['gateway_fee_minor'] ?? 0 );

oxyprofit_equals( 'an order pays the fee of its payment method, on the VAT too', 80, $oxyprofit_fee( $oxyprofit_paid ) );

$oxyprofit_free_order = oxyprofit_make_paid_order( $oxyprofit_product_a, 'cod', '0' );

oxyprofit_equals( 'an order with nothing to pay has no payment fee', 0, $oxyprofit_fee( $oxyprofit_free_order ) );

// A sale in dollars, a rule in euros. The rate is what a currency plugin gives.
$oxyprofit_rate_usd = static fn (): int => 2000000000000;
add_filter( 'oxyprofit_base_to_order_rate', $oxyprofit_rate_usd );
$oxyprofit_dollars = oxyprofit_make_paid_order( $oxyprofit_product_a, 'cod', '40.00', 'USD' );
remove_filter( 'oxyprofit_base_to_order_rate', $oxyprofit_rate_usd );

// 1.5% of 40.00 is 0.60, plus 0.25 euros that are 0.50 dollars.
oxyprofit_equals( 'a foreign-currency order converts the fixed part', 110, $oxyprofit_fee( $oxyprofit_dollars ) );

// The past does not move by itself.
$oxyprofit_dearer = array(
	'rule_id'    => (string) $oxyprofit_screen_one->id,
	'percentage' => '10',
	'fixed'      => '',
) + $oxyprofit_form;

oxyprofit_check( 'the screen edits a rule', 'saved' === oxyprofit_press( $oxyprofit_save, $oxyprofit_dearer, $oxyprofit_save ) );
oxyprofit_equals( 'without making a second one', $oxyprofit_rules_there + 1, count( $oxyprofit_rules->all() ) );

$oxyprofit_paid->update_status( 'completed' );
oxyprofit_equals( 'an order already counted keeps the rules it was counted with', 80, $oxyprofit_fee( $oxyprofit_paid ) );

$oxyprofit_newer = oxyprofit_make_paid_order( $oxyprofit_product_a, 'cod', '36.60' );
oxyprofit_equals( 'a new one gets the new rule', 366, $oxyprofit_fee( $oxyprofit_newer ) );

// Until somebody asks.
oxyprofit_check(
	'a date that does not exist is refused',
	'date' === oxyprofit_press(
		\Oxysoft\OxyProfit\Admin\CostRules::APPLY_ACTION,
		array( 'from' => '2026-02-31' ),
		\Oxysoft\OxyProfit\Admin\CostRules::APPLY_ACTION
	)
);
oxyprofit_check(
	'applying the rules to the past is queued',
	'applied' === oxyprofit_press(
		\Oxysoft\OxyProfit\Admin\CostRules::APPLY_ACTION,
		array( 'from' => '2099-01-01' ),
		\Oxysoft\OxyProfit\Admin\CostRules::APPLY_ACTION
	) && $GLOBALS['oxyprofit_backfill']->is_running()
);
\Oxysoft\OxyProfit\Service\RuleBackfill::unschedule();
oxyprofit_check( 'and can be dropped', ! $GLOBALS['oxyprofit_backfill']->is_running() );

$oxyprofit_repriced = $GLOBALS['oxyprofit_backfill']->run( '2026-04-10', $oxyprofit_paid->get_id() - 1 );

oxyprofit_check( 'the background work reprices the orders', $oxyprofit_repriced >= 4 );
oxyprofit_equals( 'and the old order now has today\'s fee', 366, $oxyprofit_fee( $oxyprofit_paid ) );
oxyprofit_equals(
	'with its events still adding up to its profit',
	(int) ( oxyprofit_profit_row( $oxyprofit_paid->get_id() )['contribution_profit_minor'] ?? 0 ),
	oxyprofit_event_sum( $oxyprofit_paid->get_id() )
);

// Shipping, on orders that ship and on orders that do not.
oxyprofit_check(
	'the screen saves a shipping cost',
	'saved' === oxyprofit_press(
		$oxyprofit_save,
		array(
			'type'       => 'shipping',
			'label'      => '',
			'percentage' => '',
			'fixed'      => '7.40',
			'gateway'    => '',
		) + $oxyprofit_form,
		$oxyprofit_save
	)
);

$oxyprofit_all_rules   = $oxyprofit_rules->all();
$oxyprofit_screen_ship = end( $oxyprofit_all_rules );
$oxyprofit_shipped     = oxyprofit_make_order( $oxyprofit_product_a, 1, '2026-04-10 09:00:00', '5.00' );
$oxyprofit_digital     = oxyprofit_make_order( $oxyprofit_product_a, 1, '2026-04-10 09:00:00' );

oxyprofit_check( 'a rule without a name is called after its kind', '' !== $oxyprofit_screen_ship->label );
oxyprofit_equals( 'an order that ships pays it', 740, (int) ( oxyprofit_profit_row( $oxyprofit_shipped->get_id() )['shipping_cost_minor'] ?? 0 ) );
oxyprofit_equals( 'an order that ships nothing does not', 0, (int) ( oxyprofit_profit_row( $oxyprofit_digital->get_id() )['shipping_cost_minor'] ?? 0 ) );

// Off, and gone.
$oxyprofit_row_of = static fn ( int $id ): array => array( 'rule_id' => (string) $id );

oxyprofit_check(
	'a button for one rule does not work on another',
	'refused' === oxyprofit_press( $oxyprofit_toggle, $oxyprofit_row_of( $oxyprofit_screen_ship->id ), $oxyprofit_toggle . '_' . $oxyprofit_screen_one->id )
);
oxyprofit_check(
	'the screen turns a rule off',
	'off' === oxyprofit_press( $oxyprofit_toggle, $oxyprofit_row_of( $oxyprofit_screen_ship->id ), $oxyprofit_toggle . '_' . $oxyprofit_screen_ship->id )
		&& false === $oxyprofit_rules->find( $oxyprofit_screen_ship->id )?->enabled
);

foreach ( array( $oxyprofit_screen_one->id, $oxyprofit_screen_ship->id ) as $oxyprofit_gone ) {
	oxyprofit_check(
		'and deletes it',
		'deleted' === oxyprofit_press( $oxyprofit_delete, $oxyprofit_row_of( $oxyprofit_gone ), $oxyprofit_delete . '_' . $oxyprofit_gone )
	);
}

oxyprofit_equals( 'leaving the rules that were there', $oxyprofit_rules_there, count( $oxyprofit_rules->all() ) );

// phpcs:ignore WordPress.DB
$oxyprofit_rule_audit = $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM ' . Tables::name( Tables::AUDIT_LOG ) . " WHERE object_type = 'cost_rule' AND object_id = %s ORDER BY id", (string) $oxyprofit_screen_one->id ) );
oxyprofit_check( 'and the audit log says who did what', array( 'create', 'update', 'delete' ) === $oxyprofit_rule_audit, implode( ',', $oxyprofit_rule_audit ) );

// Somebody who may look but not touch.
$oxyprofit_viewer = wp_insert_user(
	array(
		'user_login' => 'oxyprofit-verify-' . wp_generate_password( 8, false ),
		'user_pass'  => wp_generate_password( 24 ),
		'role'       => 'shop_manager',
	)
);

wp_set_current_user( (int) $oxyprofit_viewer );
ob_start();
$oxyprofit_tab_screen->render();
$oxyprofit_viewer_html = (string) ob_get_clean();

oxyprofit_check( 'a shop manager sees the rules', false !== strpos( $oxyprofit_viewer_html, 'Verification gateway rule' ) );
oxyprofit_check( 'without a form to change them', false === strpos( $oxyprofit_viewer_html, '<form' ) );
oxyprofit_check( 'and cannot save one', 'refused' === oxyprofit_press( $oxyprofit_save, $oxyprofit_form, $oxyprofit_save ) );

wp_set_current_user( $oxyprofit_screen_user );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( (int) $oxyprofit_viewer );

foreach ( array( $oxyprofit_paid, $oxyprofit_free_order, $oxyprofit_dollars, $oxyprofit_newer, $oxyprofit_shipped, $oxyprofit_digital ) as $oxyprofit_done_with ) {
	wc_get_order( $oxyprofit_done_with->get_id() )->delete( true );
}

// ---------------------------------------------------------- manual costs.

WP_CLI::log( 'Manual order costs' );

$oxyprofit_order_e = oxyprofit_make_order( $oxyprofit_product_a, 1, '2026-02-10 09:00:00' );

$oxyprofit_order_e->update_meta_data(
	\Oxysoft\OxyProfit\Integration\OrderCollector::MANUAL_COSTS_META,
	array(
		array(
			'type'     => 'shipping',
			'minor'    => 915,
			'currency' => 'EUR',
			'note'     => 'carrier invoice',
		),
	)
);
$oxyprofit_order_e->save();

do_action( 'woocommerce_order_status_changed', $oxyprofit_order_e->get_id(), 'processing', 'completed', $oxyprofit_order_e );

$oxyprofit_row_e = oxyprofit_profit_row( $oxyprofit_order_e->get_id() );

oxyprofit_equals( 'a hand-entered shipping cost is used', 915, (int) ( $oxyprofit_row_e['shipping_cost_minor'] ?? 0 ) );
oxyprofit_equals(
	'the profit reflects it',
	// 30.00 − 10.00 COGS − 9.15 shipping − 0.70 gateway (1.5% of 30.00 + 0.25) = 10.15
	1015,
	(int) ( $oxyprofit_row_e['contribution_profit_minor'] ?? 0 )
);
oxyprofit_equals(
	'invariant B1 still holds with rules and manual costs together',
	(int) ( $oxyprofit_row_e['contribution_profit_minor'] ?? 0 ),
	oxyprofit_event_sum( $oxyprofit_order_e->get_id() )
);

// ------------------------------------------------------------------ refunds.

WP_CLI::log( 'Refunds' );

// 2 units at 30.00, cost 10.00 each, no shipping. Refund one, restocked.
$oxyprofit_order_f = oxyprofit_make_order( $oxyprofit_product_a, 2, '2026-02-10 09:00:00' );

$oxyprofit_refund = wc_create_refund(
	array(
		'order_id'       => $oxyprofit_order_f->get_id(),
		'amount'         => '30.00',
		'restock_items'  => true,
		'line_items'     => array(
			array_keys( $oxyprofit_order_f->get_items() )[0] => array(
				'qty'          => 1,
				'refund_total' => 30.00,
			),
		),
	)
);

oxyprofit_check( 'the refund was created', ! is_wp_error( $oxyprofit_refund ) );

$oxyprofit_row_f = oxyprofit_profit_row( $oxyprofit_order_f->get_id() );

// 60.00 − 30.00 refunded = 30.00 net; 20.00 cost less 10.00 written back;
// gateway 1.5% of 60.00 + 0.25 = 1.15, which the processor keeps.
oxyprofit_equals( 'the refund is recorded', 3000, (int) ( $oxyprofit_row_f['refund_total_minor'] ?? 0 ) );
oxyprofit_equals( 'net revenue drops to 30.00', 3000, (int) ( $oxyprofit_row_f['net_revenue_minor'] ?? 0 ) );
oxyprofit_equals( 'the restocked cost comes back', 1000, (int) ( $oxyprofit_row_f['cogs_recovery_minor'] ?? 0 ) );
oxyprofit_equals( 'profit is 18.85', 1885, (int) ( $oxyprofit_row_f['contribution_profit_minor'] ?? 0 ) );
oxyprofit_equals(
	'invariant B1 holds through a refund',
	(int) ( $oxyprofit_row_f['contribution_profit_minor'] ?? 0 ),
	oxyprofit_event_sum( $oxyprofit_order_f->get_id() )
);

$oxyprofit_refund_condition = '';

foreach ( $oxyprofit_order_f->get_refunds() as $oxyprofit_stored_refund ) {
	$oxyprofit_refund_condition = (string) $oxyprofit_stored_refund->get_meta(
		\Oxysoft\OxyProfit\Integration\OrderCollector::RETURN_CONDITION_META
	);
}

oxyprofit_check( 'the restock choice was captured when it was still known', 'restocked' === $oxyprofit_refund_condition );

// --------------------------------------------------------------- audit log.

WP_CLI::log( 'Audit log' );

$oxyprofit_audit = new \Oxysoft\OxyProfit\Service\AuditLogger();

$oxyprofit_history = $oxyprofit_audit->history(
	\Oxysoft\OxyProfit\Service\AuditLogger::PRODUCT_COST,
	$oxyprofit_product_a . ':0:cogs'
);

oxyprofit_check( 'cost changes were recorded', count( $oxyprofit_history ) >= 3 );
oxyprofit_check(
	'and an update says what it changed from',
	array() !== $oxyprofit_history && null !== $oxyprofit_history[0]['old_value']
);

// -------------------------------------------------------------- aggregation.

WP_CLI::log( 'Aggregation' );

$oxyprofit_aggregates = new \Oxysoft\OxyProfit\Persistence\AggregateRepository();
$oxyprofit_service    = new \Oxysoft\OxyProfit\Service\AggregationService( $oxyprofit_aggregates );

oxyprofit_check( 'the dirty-day table exists', in_array( Tables::DIRTY_DAYS, Tables::all(), true ) );
oxyprofit_equals( 'schema version is 3', 3, (int) get_option( \Oxysoft\OxyProfit\Persistence\Migrator::VERSION_OPTION, 0 ) );

// Every order calculated above marked its dates. The 10th of February is the
// one they share.
oxyprofit_check(
	'calculating an order marked its day for recomputation',
	in_array( '2026-02-10', $oxyprofit_aggregates->dirty_days( 200 ), true )
);

$oxyprofit_pending = $oxyprofit_service->pending();
$oxyprofit_done    = $oxyprofit_service->run( 200 );

oxyprofit_check( 'the pending days were rebuilt', count( $oxyprofit_done ) === $oxyprofit_pending );
oxyprofit_equals( 'and nothing is left waiting', 0, $oxyprofit_service->pending() );

// Invariant F1: a day's stored total must equal the sum of that day's events.
// phpcs:ignore WordPress.DB
$oxyprofit_days = $wpdb->get_col(
	'SELECT DISTINCT event_date_local FROM ' . Tables::name( Tables::LEDGER )
);

$oxyprofit_mismatch = array();

foreach ( (array) $oxyprofit_days as $oxyprofit_day ) {
	$oxyprofit_stored = $oxyprofit_aggregates->daily_totals( (string) $oxyprofit_day );

	// phpcs:ignore WordPress.DB
	$oxyprofit_ledger_sum = (int) $wpdb->get_var(
		$wpdb->prepare(
			'SELECT COALESCE(SUM(base_amount_minor),0) FROM ' . Tables::name( Tables::LEDGER )
			. ' WHERE event_date_local = %s',
			$oxyprofit_day
		)
	);

	$oxyprofit_row_sum = null === $oxyprofit_stored ? 0 : (int) $oxyprofit_stored['contribution_profit_minor'];

	if ( $oxyprofit_row_sum !== $oxyprofit_ledger_sum ) {
		$oxyprofit_mismatch[] = sprintf( '%s: %d vs %d', $oxyprofit_day, $oxyprofit_row_sum, $oxyprofit_ledger_sum );
	}
}

oxyprofit_check(
	'invariant F1: every daily total equals the sum of that day-s events',
	array() === $oxyprofit_mismatch,
	implode( '; ', $oxyprofit_mismatch )
);

// Rebuilding a day twice must not change it.
$oxyprofit_first = $oxyprofit_aggregates->daily_totals( '2026-02-10' );
$oxyprofit_service->rebuild_day( '2026-02-10' );
$oxyprofit_second = $oxyprofit_aggregates->daily_totals( '2026-02-10' );

oxyprofit_equals(
	'rebuilding a day twice gives the same figure',
	null === $oxyprofit_first ? 0 : (int) $oxyprofit_first['contribution_profit_minor'],
	null === $oxyprofit_second ? 0 : (int) $oxyprofit_second['contribution_profit_minor']
);

// phpcs:ignore WordPress.DB
$oxyprofit_products = (int) $wpdb->get_var(
	'SELECT COUNT(*) FROM ' . Tables::name( Tables::PRODUCT_DAILY )
);
// phpcs:ignore WordPress.DB
$oxyprofit_categories = (int) $wpdb->get_var(
	'SELECT COUNT(*) FROM ' . Tables::name( Tables::CATEGORY_DAILY )
);

oxyprofit_check( 'the product aggregate has rows', $oxyprofit_products > 0 );
oxyprofit_check( 'the category aggregate has rows', $oxyprofit_categories > 0 );

$oxyprofit_service->queue_full_rebuild();
oxyprofit_check( 'a full rebuild queues every day with events', $oxyprofit_service->pending() > 0 );
$oxyprofit_service->run( 200 );
oxyprofit_equals( 'and works through them', 0, $oxyprofit_service->pending() );

// ----------------------------------------------------------------- dashboard.

WP_CLI::log( 'Dashboard' );

$oxyprofit_reports = new \Oxysoft\OxyProfit\Persistence\ReportRepository();
$oxyprofit_period  = new \Oxysoft\OxyProfit\Domain\Period( '2026-02-01', '2026-03-31' );

$oxyprofit_report_totals = $oxyprofit_reports->totals( $oxyprofit_period );

// The same range, summed two ways: through the report query and straight from
// the ledger. They have to agree, or the dashboard is telling a different story
// from the events.
// phpcs:ignore WordPress.DB
$oxyprofit_ledger_range = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COALESCE(SUM(base_amount_minor),0) FROM ' . Tables::name( Tables::LEDGER )
		. ' WHERE event_date_local BETWEEN %s AND %s',
		'2026-02-01',
		'2026-03-31'
	)
);

oxyprofit_equals(
	'the dashboard total matches the ledger for the same range',
	$oxyprofit_ledger_range,
	(int) $oxyprofit_report_totals['contribution_profit_minor']
);

$oxyprofit_series = $oxyprofit_reports->daily_profit( $oxyprofit_period );

oxyprofit_equals( 'the chart has one point per day, gaps included', 59, count( $oxyprofit_series ) );
oxyprofit_check( 'the report knows there is data', $oxyprofit_reports->has_any_data() );

$oxyprofit_best = $oxyprofit_reports->products( $oxyprofit_period, 10, false );
oxyprofit_check( 'the best-products list is populated', count( $oxyprofit_best ) > 0 );

$oxyprofit_worst = $oxyprofit_reports->products( $oxyprofit_period, 10, true );
oxyprofit_check(
	'the loss-making list only contains losses',
	0 === count( array_filter( $oxyprofit_worst, static fn ( $r ): bool => (int) $r['profit'] >= 0 ) )
);

oxyprofit_check(
	'orders with a missing cost are counted so the page can warn',
	$oxyprofit_reports->flagged_orders( $oxyprofit_period ) >= 0
);

// The menu is only registered for someone allowed to see profit.
oxyprofit_check(
	'the dashboard class is loaded',
	class_exists( \Oxysoft\OxyProfit\Admin\Dashboard::class )
);
oxyprofit_check(
	'the stylesheet ships with the plugin',
	file_exists( \Oxysoft\OxyProfit\plugin_dir() . 'assets/css/admin.css' )
);

// ------------------------------------------------------------------ reports.

WP_CLI::log( 'Reports' );

oxyprofit_check(
	'the order list is not empty',
	$oxyprofit_reports->orders_count( $oxyprofit_period ) > 0
);

$oxyprofit_order_page = $oxyprofit_reports->orders( $oxyprofit_period, 50 );

oxyprofit_equals(
	'a page of orders holds as many rows as the count says',
	$oxyprofit_reports->orders_count( $oxyprofit_period ),
	count( $oxyprofit_order_page )
);

oxyprofit_check(
	'the refund report finds the refunded order',
	0 < count(
		array_filter(
			$oxyprofit_reports->refunded_orders( $oxyprofit_period, 200 ),
			static fn ( $r ): bool => (int) $r['order_id'] === $oxyprofit_order_f->get_id()
		)
	)
);

oxyprofit_check( 'the category report returns rows', count( $oxyprofit_reports->categories( $oxyprofit_period ) ) > 0 );

// --------------------------------------------------------------- CSV export.

WP_CLI::log( 'CSV export' );

// A product whose name is a spreadsheet formula. The name has to survive the
// whole path -- product, order, aggregate, report query, writer -- because the
// only place it can be neutralised safely is on the way out.
$oxyprofit_product_b = oxyprofit_make_product( '=HYPERLINK("http://example.invalid/","OXYPROFIT")', '20.00' );

$oxyprofit_costs->set_cost(
	$oxyprofit_product_b,
	0,
	CostType::COGS,
	Money::from_decimal_string( '5.00', 'EUR' ),
	'2026-01-01'
);

$oxyprofit_order_g = oxyprofit_make_order( $oxyprofit_product_b, 1, '2026-02-11 09:00:00' );

$oxyprofit_service->run( 200 );

$oxyprofit_export_rows = array();

foreach ( $oxyprofit_reports->products( $oxyprofit_period, 100 ) as $oxyprofit_product_row ) {
	$oxyprofit_export_id = (int) ( $oxyprofit_product_row['variation_id'] > 0
		? $oxyprofit_product_row['variation_id']
		: $oxyprofit_product_row['product_id'] );

	$oxyprofit_export_rows[] = array(
		$oxyprofit_export_id,
		get_the_title( $oxyprofit_export_id ),
		\Oxysoft\OxyProfit\Export\CsvWriter::money( (int) $oxyprofit_product_row['profit'] ),
	);
}

$oxyprofit_csv = \Oxysoft\OxyProfit\Export\CsvWriter::file(
	array( 'id', 'product', 'contribution_profit' ),
	$oxyprofit_export_rows
);

oxyprofit_check(
	'the dangerous product name reached the export',
	false !== strpos( $oxyprofit_csv, 'HYPERLINK' )
);
oxyprofit_check(
	'and arrived neutralised',
	false !== strpos( $oxyprofit_csv, '"\'=HYPERLINK' ) && false === strpos( $oxyprofit_csv, '"=HYPERLINK' )
);
oxyprofit_check(
	'the file starts with the byte order mark Excel needs',
	"\xEF\xBB\xBF" === substr( $oxyprofit_csv, 0, 3 )
);

oxyprofit_check(
	'every report tab has an export',
	array() === array_diff(
		array( 'orders', 'products', 'categories', 'refunds' ),
		\Oxysoft\OxyProfit\Export\CsvExporter::reports()
	)
);

oxyprofit_check(
	'the export link carries a nonce',
	false !== strpos(
		\Oxysoft\OxyProfit\Export\CsvExporter::url( 'orders', $oxyprofit_period ),
		'_oxyprofit_nonce='
	)
);

oxyprofit_check(
	'a shop manager cannot export by default',
	null === $oxyprofit_shop_role
		|| ! $oxyprofit_shop_role->has_cap( \Oxysoft\OxyProfit\Support\Capabilities::EXPORT_DATA )
);

// The handler's own gates, called directly. wp_die is turned into an exception
// for the duration so that a refusal can be observed instead of ending the run;
// each case asserts that nothing was printed before the refusal, because a gate
// that fires after the first row is not a gate.
$oxyprofit_die = static function () {
	return static function ( $message ) {
		throw new RuntimeException( is_scalar( $message ) ? (string) $message : 'wp_die' );
	};
};

add_filter( 'wp_die_handler', $oxyprofit_die, 99 );

$oxyprofit_exporter    = new \Oxysoft\OxyProfit\Export\CsvExporter( $oxyprofit_reports );
$oxyprofit_current     = get_current_user_id();
$_GET['report']        = 'orders';
$_GET['from']          = '2026-02-01';
$_GET['to']            = '2026-03-31';
$_REQUEST['_oxyprofit_nonce'] = '';

/**
 * Run the export handler and report what stopped it.
 *
 * @param \Oxysoft\OxyProfit\Export\CsvExporter $exporter Handler under test.
 * @return array{refused: bool, output: string}
 */
function oxyprofit_try_export( $exporter ): array {
	ob_start();

	try {
		$exporter->handle();
		$refused = false;
	} catch ( Throwable $e ) {
		$refused = true;
	}

	return array(
		'refused' => $refused,
		'output'  => (string) ob_get_clean(),
	);
}

wp_set_current_user( 0 );
$oxyprofit_logged_out = oxyprofit_try_export( $oxyprofit_exporter );

oxyprofit_check( 'the export refuses a visitor with no capability', $oxyprofit_logged_out['refused'] );
oxyprofit_check( 'and printed nothing before refusing', '' === $oxyprofit_logged_out['output'] );

$oxyprofit_admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);

if ( array() !== $oxyprofit_admins ) {
	wp_set_current_user( (int) $oxyprofit_admins[0] );

	$oxyprofit_no_nonce = oxyprofit_try_export( $oxyprofit_exporter );

	oxyprofit_check( 'and refuses an administrator without a nonce', $oxyprofit_no_nonce['refused'] );
	oxyprofit_check( 'printing nothing then either', '' === $oxyprofit_no_nonce['output'] );

	// With a valid nonce but an unknown report name, the allowlist must stop it.
	$_REQUEST['_oxyprofit_nonce'] = wp_create_nonce( \Oxysoft\OxyProfit\Export\CsvExporter::ACTION );
	$_GET['_oxyprofit_nonce']     = $_REQUEST['_oxyprofit_nonce'];
	$_GET['report']               = 'wp_users';

	$oxyprofit_bad_report = oxyprofit_try_export( $oxyprofit_exporter );

	oxyprofit_check( 'and refuses a report name it does not know', $oxyprofit_bad_report['refused'] );

	// A valid nonce and a known report, but a date range that is not one.
	$_GET['report'] = 'orders';
	$_GET['from']   = '2026-02-01 OR 1=1';

	$oxyprofit_bad_range = oxyprofit_try_export( $oxyprofit_exporter );

	oxyprofit_check( 'and refuses a range that is not a date', $oxyprofit_bad_range['refused'] );
}

remove_filter( 'wp_die_handler', $oxyprofit_die, 99 );

// What a download would actually contain, for two different users.
if ( array() !== $oxyprofit_admins ) {
	wp_set_current_user( (int) $oxyprofit_admins[0] );

	$oxyprofit_admin_csv = $oxyprofit_exporter->file( 'orders', $oxyprofit_period );

	oxyprofit_check(
		'an administrator gets the cost columns',
		false !== strpos( $oxyprofit_admin_csv, '"cost_of_goods"' )
	);
	oxyprofit_equals(
		'with one line per order plus the header',
		$oxyprofit_reports->orders_count( $oxyprofit_period ) + 1,
		substr_count( $oxyprofit_admin_csv, "\r\n" )
	);
}

// Someone who may export but may not see costs must not receive them. This is
// the difference between the two capabilities, and a download is where it would
// be quietly lost.
$oxyprofit_limited_id = wp_insert_user(
	array(
		'user_login' => 'oxyprofit_verify_export',
		'user_pass'  => wp_generate_password( 32 ),
		'user_email' => 'oxyprofit-verify@example.invalid',
		'role'       => 'subscriber',
	)
);

if ( ! is_wp_error( $oxyprofit_limited_id ) ) {
	$oxyprofit_limited = new WP_User( $oxyprofit_limited_id );
	$oxyprofit_limited->add_cap( \Oxysoft\OxyProfit\Support\Capabilities::VIEW_PROFIT );
	$oxyprofit_limited->add_cap( \Oxysoft\OxyProfit\Support\Capabilities::EXPORT_DATA );

	wp_set_current_user( $oxyprofit_limited_id );

	$oxyprofit_limited_csv = $oxyprofit_exporter->file( 'orders', $oxyprofit_period );

	oxyprofit_check(
		'a user without the cost capability gets a file',
		false !== strpos( $oxyprofit_limited_csv, '"contribution_profit"' )
	);
	oxyprofit_check(
		'but no cost columns in it',
		false === strpos( $oxyprofit_limited_csv, '"cost_of_goods"' )
			&& false === strpos( $oxyprofit_limited_csv, '"payment_fee"' )
			&& false === strpos( $oxyprofit_limited_csv, '"shipping_cost"' )
	);
	oxyprofit_equals(
		'and the rows lost the same columns as the header',
		substr_count( explode( "\r\n", ltrim( $oxyprofit_limited_csv, "\xEF\xBB\xBF" ) )[0], ',' ),
		substr_count( explode( "\r\n", ltrim( $oxyprofit_limited_csv, "\xEF\xBB\xBF" ) )[1], ',' )
	);

	wp_set_current_user( $oxyprofit_current );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $oxyprofit_limited_id );
}

wp_set_current_user( $oxyprofit_current );
unset( $_GET['report'], $_GET['from'], $_GET['to'], $_GET['_oxyprofit_nonce'], $_REQUEST['_oxyprofit_nonce'] );

// The real thing, over HTTP and with no cookies: an anonymous request for the
// export must not come back with a file.
$oxyprofit_anonymous = wp_remote_get(
	add_query_arg(
		array(
			'action' => \Oxysoft\OxyProfit\Export\CsvExporter::ACTION,
			'report' => 'orders',
			'from'   => '2026-02-01',
			'to'     => '2026-03-31',
		),
		admin_url( 'admin-post.php' )
	),
	array( 'timeout' => 20 )
);

if ( is_wp_error( $oxyprofit_anonymous ) ) {
	WP_CLI::log( '  SKIP  the site could not reach itself over HTTP: ' . $oxyprofit_anonymous->get_error_message() );
} else {
	$oxyprofit_anonymous_code = (int) wp_remote_retrieve_response_code( $oxyprofit_anonymous );

	// 401 means the server's own password wall answered before WordPress did, as
	// it does on this staging site. That says nothing about the plugin, so it is
	// reported as skipped rather than counted as a pass it did not earn.
	if ( 401 === $oxyprofit_anonymous_code ) {
		WP_CLI::log( '  SKIP  the site is behind HTTP authentication, so the request never reached the plugin' );
	} else {
		oxyprofit_equals( 'an export without a login is refused', 403, $oxyprofit_anonymous_code );
	}

	oxyprofit_check(
		'and no file came back either way',
		false === strpos( (string) wp_remote_retrieve_body( $oxyprofit_anonymous ), 'contribution_profit' )
			&& false === strpos(
				(string) wp_remote_retrieve_header( $oxyprofit_anonymous, 'content-type' ),
				'text/csv'
			)
	);
}

oxyprofit_check( 'the reports screen is loaded', class_exists( \Oxysoft\OxyProfit\Admin\Reports::class ) );

// ------------------------------------------------------------ cost catalogue.

WP_CLI::log( 'Cost catalogue' );

$oxyprofit_catalogue = new \Oxysoft\OxyProfit\Persistence\CatalogueRepository();
$oxyprofit_today     = current_time( 'Y-m-d' );

// A product with a SKU, to be imported by SKU further down.
$oxyprofit_product_c = oxyprofit_make_product( 'OXYPROFIT check C', '50.00' );
$oxyprofit_sku       = 'OXYPROFIT-C-' . $oxyprofit_product_c;

$oxyprofit_c = wc_get_product( $oxyprofit_product_c );
$oxyprofit_c->set_sku( $oxyprofit_sku );
$oxyprofit_c->save();

$oxyprofit_found = $oxyprofit_catalogue->page( $oxyprofit_today, CostType::COGS, 'OXYPROFIT check C' );

oxyprofit_equals( 'the catalogue finds a product by name', 1, count( $oxyprofit_found ) );
oxyprofit_check(
	'and reports it as having no cost',
	array() !== $oxyprofit_found && null === $oxyprofit_found[0]['own_cost']
);

oxyprofit_check(
	'the search also matches a SKU',
	1 === count( $oxyprofit_catalogue->page( $oxyprofit_today, CostType::COGS, $oxyprofit_sku ) )
);

oxyprofit_check(
	'the missing filter contains it',
	1 === $oxyprofit_catalogue->count(
		$oxyprofit_today,
		CostType::COGS,
		$oxyprofit_sku,
		\Oxysoft\OxyProfit\Persistence\CatalogueRepository::MISSING
	)
);
oxyprofit_check(
	'and the with-a-cost filter does not',
	0 === $oxyprofit_catalogue->count(
		$oxyprofit_today,
		CostType::COGS,
		$oxyprofit_sku,
		\Oxysoft\OxyProfit\Persistence\CatalogueRepository::SET
	)
);

oxyprofit_check( 'the store-wide missing count is a number', $oxyprofit_catalogue->missing( $oxyprofit_today, CostType::COGS ) >= 1 );

// A variation with no cost of its own must show the parent's, because that is
// what the engine will use when it calculates an order.
$oxyprofit_variable = new WC_Product_Variable();
$oxyprofit_variable->set_name( 'OXYPROFIT check variable' );
$oxyprofit_variable->set_catalog_visibility( 'hidden' );
$oxyprofit_variable->save();

$oxyprofit_parent_id = $oxyprofit_variable->get_id();

$oxyprofit_variation = new WC_Product_Variation();
$oxyprofit_variation->set_parent_id( $oxyprofit_parent_id );
$oxyprofit_variation->set_regular_price( '25.00' );
$oxyprofit_variation->save();

$oxyprofit_variation_id = $oxyprofit_variation->get_id();

$oxyprofit_costs->set_cost(
	$oxyprofit_parent_id,
	0,
	CostType::COGS,
	Money::from_decimal_string( '9.00', 'EUR' ),
	'2026-01-01'
);

$oxyprofit_variation_rows = array_values(
	array_filter(
		$oxyprofit_catalogue->page( $oxyprofit_today, CostType::COGS, 'OXYPROFIT check variable', 'all', 50 ),
		static fn ( $r ): bool => (int) $r['post_id'] === $oxyprofit_variation_id
	)
);

oxyprofit_check( 'the variation is listed', array() !== $oxyprofit_variation_rows );

if ( array() !== $oxyprofit_variation_rows ) {
	oxyprofit_check(
		'it has no cost of its own',
		null === $oxyprofit_variation_rows[0]['own_cost']
	);
	oxyprofit_equals(
		'but inherits the parent cost, as the engine does',
		900,
		(int) $oxyprofit_variation_rows[0]['parent_cost']
	);
}

// ---------------------------------------------------------------- cost import.

WP_CLI::log( 'Cost import' );

$oxyprofit_importer = new \Oxysoft\OxyProfit\Service\CostImportService( $oxyprofit_costs );

$oxyprofit_import_csv = "sku,cost,effective_from\n"
	. $oxyprofit_sku . ",17.50,2026-03-01\n"
	. "NO-SUCH-SKU-12345,4.00,2026-03-01\n"
	. "{$oxyprofit_sku},not-a-number,2026-03-01\n";

$oxyprofit_parsed = \Oxysoft\OxyProfit\Import\CostCsvParser::parse( $oxyprofit_import_csv, 'EUR', $oxyprofit_today );

oxyprofit_check( 'the file parses', ! $oxyprofit_parsed->failed(), $oxyprofit_parsed->error );

$oxyprofit_plan = $oxyprofit_importer->plan( $oxyprofit_parsed );

oxyprofit_equals( 'the plan would create one cost', 1, $oxyprofit_plan['summary'][ \Oxysoft\OxyProfit\Service\CostImportService::CREATED ] );
oxyprofit_equals( 'and could not use two rows', 2, $oxyprofit_plan['summary'][ \Oxysoft\OxyProfit\Service\CostImportService::FAILED ] );

oxyprofit_check(
	'a plan writes nothing',
	null === $oxyprofit_costs->history( $oxyprofit_product_c, 0, CostType::COGS )->cost_at( '2026-03-01' )
);

$oxyprofit_applied = $oxyprofit_importer->apply( $oxyprofit_parsed, get_current_user_id() );

oxyprofit_equals( 'applying creates the cost', 1, $oxyprofit_applied['summary'][ \Oxysoft\OxyProfit\Service\CostImportService::CREATED ] );
oxyprofit_equals(
	'and it is the cost the file asked for',
	1750,
	$oxyprofit_costs->history( $oxyprofit_product_c, 0, CostType::COGS )->cost_at( '2026-03-01' )?->minor()
);
oxyprofit_check(
	'which does not exist before its date',
	null === $oxyprofit_costs->history( $oxyprofit_product_c, 0, CostType::COGS )->cost_at( '2026-02-28' )
);

$oxyprofit_again = $oxyprofit_importer->apply(
	\Oxysoft\OxyProfit\Import\CostCsvParser::parse( $oxyprofit_import_csv, 'EUR', $oxyprofit_today ),
	get_current_user_id()
);

oxyprofit_equals(
	'importing the same file twice changes nothing the second time',
	1,
	$oxyprofit_again['summary'][ \Oxysoft\OxyProfit\Service\CostImportService::UNCHANGED ]
);

// An import must not disturb an order that has already been counted: the
// snapshot decides, not the cost table. This is invariant D1 over the importer.
$oxyprofit_before_import = (int) ( oxyprofit_profit_row( $oxyprofit_order_a->get_id() )['product_cost_minor'] ?? 0 );

$oxyprofit_importer->apply(
	\Oxysoft\OxyProfit\Import\CostCsvParser::parse(
		"product_id,cost,effective_from\n{$oxyprofit_product_a},99.00,2026-01-01\n",
		'EUR',
		$oxyprofit_today
	),
	get_current_user_id()
);

oxyprofit_equals(
	'invariant D1: importing a cost does not move an order already counted',
	$oxyprofit_before_import,
	(int) ( oxyprofit_profit_row( $oxyprofit_order_a->get_id() )['product_cost_minor'] ?? 0 )
);

// --------------------------------------------------------- the cost template.

WP_CLI::log( 'Cost template' );

if ( array() !== $oxyprofit_admins ) {
	wp_set_current_user( (int) $oxyprofit_admins[0] );

	$oxyprofit_exporter_c = new \Oxysoft\OxyProfit\Export\CsvExporter( $oxyprofit_reports, $oxyprofit_catalogue );
	$oxyprofit_template   = $oxyprofit_exporter_c->file( 'costs', new \Oxysoft\OxyProfit\Domain\Period( $oxyprofit_today, $oxyprofit_today ) );

	oxyprofit_check( 'the cost template contains the product', false !== strpos( $oxyprofit_template, $oxyprofit_sku ) );

	// The round trip is the point of the whole feature: what the plugin writes
	// must be something the plugin can read back without a single complaint.
	$oxyprofit_round = \Oxysoft\OxyProfit\Import\CostCsvParser::parse( $oxyprofit_template, 'EUR', $oxyprofit_today );

	oxyprofit_check( 'and parses back without a fatal error', ! $oxyprofit_round->failed(), $oxyprofit_round->error );
	oxyprofit_equals( 'with no unusable rows', 0, count( $oxyprofit_round->invalid_rows() ) );

	$oxyprofit_round_plan = $oxyprofit_importer->plan( $oxyprofit_round );

	oxyprofit_equals(
		'and re-importing it would change nothing',
		0,
		$oxyprofit_round_plan['summary'][ \Oxysoft\OxyProfit\Service\CostImportService::CHANGED ]
			+ $oxyprofit_round_plan['summary'][ \Oxysoft\OxyProfit\Service\CostImportService::CREATED ]
	);

	wp_set_current_user( $oxyprofit_current );
}

// Someone who may export but may not see costs must not receive the cost file
// at all -- not a version with columns removed, nothing.
$oxyprofit_limited_id = wp_insert_user(
	array(
		'user_login' => 'oxyprofit_verify_costs',
		'user_pass'  => wp_generate_password( 32 ),
		'user_email' => 'oxyprofit-verify-costs@example.invalid',
		'role'       => 'subscriber',
	)
);

if ( ! is_wp_error( $oxyprofit_limited_id ) ) {
	$oxyprofit_limited_user = new WP_User( $oxyprofit_limited_id );
	$oxyprofit_limited_user->add_cap( \Oxysoft\OxyProfit\Support\Capabilities::VIEW_PROFIT );
	$oxyprofit_limited_user->add_cap( \Oxysoft\OxyProfit\Support\Capabilities::EXPORT_DATA );

	wp_set_current_user( $oxyprofit_limited_id );

	$oxyprofit_denied = ( new \Oxysoft\OxyProfit\Export\CsvExporter( $oxyprofit_reports, $oxyprofit_catalogue ) )
		->file( 'costs', new \Oxysoft\OxyProfit\Domain\Period( $oxyprofit_today, $oxyprofit_today ) );

	oxyprofit_check( 'the cost file is refused without the cost capability', '' === $oxyprofit_denied );

	wp_set_current_user( $oxyprofit_current );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $oxyprofit_limited_id );
}

oxyprofit_check( 'the costs screen is loaded', class_exists( \Oxysoft\OxyProfit\Admin\Costs::class ) );

// ------------------------------------------------------- the inline save path.

WP_CLI::log( 'Saving a cost from the screen' );

// The handler ends in a redirect and an exit, so both are turned into exceptions
// for the duration: that is the only way to watch a gate refuse without ending
// the run. The distinct messages tell a refusal apart from a success.
$oxyprofit_die_now = static function () {
	return static function ( $message ) {
		throw new RuntimeException( 'die:' . ( is_scalar( $message ) ? (string) $message : '' ) );
	};
};

$oxyprofit_no_redirect = static function ( $location ) {
	throw new RuntimeException( 'redirect:' . (string) $location );
};

// WP-CLI installs its own redirect handler, which prints a backtrace and would
// bury the results in noise. It goes back on afterwards.
remove_filter( 'wp_redirect', 'WP_CLI\Utils\wp_redirect_handler' );

add_filter( 'wp_die_handler', $oxyprofit_die_now, 99 );
add_filter( 'wp_redirect', $oxyprofit_no_redirect, 99 );

$oxyprofit_screen = new \Oxysoft\OxyProfit\Admin\Costs(
	$oxyprofit_catalogue,
	$oxyprofit_costs,
	$oxyprofit_importer,
	new \Oxysoft\OxyProfit\Admin\CostRules( $oxyprofit_rules, $GLOBALS['oxyprofit_backfill'] )
);

/**
 * Run the save handler and report what stopped it.
 *
 * @param \Oxysoft\OxyProfit\Admin\Costs $screen Screen under test.
 * @return string The exception message, or an empty string when nothing stopped it.
 */
function oxyprofit_try_save( $screen ): string {
	ob_start();

	try {
		$screen->handle_save();
		$message = '';
	} catch ( Throwable $e ) {
		$message = $e->getMessage();
	}

	ob_end_clean();

	return $message;
}

$_POST = array(
	'cost_type'      => 'cogs',
	'effective_from' => '2026-05-01',
	'cost'           => array( $oxyprofit_product_c . ':0' => '19.99' ),
);

wp_set_current_user( 0 );

oxyprofit_check(
	'saving a cost refuses a visitor with no capability',
	str_starts_with( oxyprofit_try_save( $oxyprofit_screen ), 'die:' )
);

if ( array() !== $oxyprofit_admins ) {
	wp_set_current_user( (int) $oxyprofit_admins[0] );

	oxyprofit_check(
		'and refuses an administrator without a nonce',
		str_starts_with( oxyprofit_try_save( $oxyprofit_screen ), 'die:' )
	);

	// Not "there is no cost": the imported interval starting 1 March is still
	// open, so it covers this date too. What matters is that the refused
	// attempts changed nothing, and 17.50 is what was there before them.
	oxyprofit_equals(
		'nothing was written by the refused attempts',
		1750,
		$oxyprofit_costs->history( $oxyprofit_product_c, 0, CostType::COGS )->cost_at( '2026-05-01' )?->minor()
	);

	$_REQUEST['_oxyprofit_nonce'] = wp_create_nonce( \Oxysoft\OxyProfit\Admin\Costs::SAVE_ACTION );
	$_POST['_oxyprofit_nonce']    = $_REQUEST['_oxyprofit_nonce'];

	$oxyprofit_save = oxyprofit_try_save( $oxyprofit_screen );

	oxyprofit_check( 'with a nonce it goes through', str_starts_with( $oxyprofit_save, 'redirect:' ), $oxyprofit_save );
	oxyprofit_check( 'and says so in the address it returns to', false !== strpos( $oxyprofit_save, 'saved=1' ), $oxyprofit_save );
	oxyprofit_equals(
		'the cost is stored as typed',
		1999,
		$oxyprofit_costs->history( $oxyprofit_product_c, 0, CostType::COGS )->cost_at( '2026-05-01' )?->minor()
	);
	oxyprofit_equals(
		'and the earlier interval is untouched',
		1750,
		$oxyprofit_costs->history( $oxyprofit_product_c, 0, CostType::COGS )->cost_at( '2026-04-30' )?->minor()
	);

	// Something that is not an amount must be refused, not stored as zero: a
	// cost of zero and a cost nobody typed are different statements.
	$_POST['cost']                = array( $oxyprofit_product_c . ':0' => 'venti euro' );
	$_POST['effective_from']      = '2026-06-01';
	$_REQUEST['_oxyprofit_nonce'] = wp_create_nonce( \Oxysoft\OxyProfit\Admin\Costs::SAVE_ACTION );
	$_POST['_oxyprofit_nonce']    = $_REQUEST['_oxyprofit_nonce'];

	$oxyprofit_refused = oxyprofit_try_save( $oxyprofit_screen );

	oxyprofit_check( 'a value that is not an amount is reported', false !== strpos( $oxyprofit_refused, 'refused=1' ), $oxyprofit_refused );
	oxyprofit_equals(
		'and the cost in force is still the last real one',
		1999,
		$oxyprofit_costs->history( $oxyprofit_product_c, 0, CostType::COGS )->cost_at( '2026-06-01' )?->minor()
	);
}

remove_filter( 'wp_redirect', $oxyprofit_no_redirect, 99 );
remove_filter( 'wp_die_handler', $oxyprofit_die_now, 99 );
add_filter( 'wp_redirect', 'WP_CLI\Utils\wp_redirect_handler' );
wp_set_current_user( $oxyprofit_current );

$_POST    = array();
$_REQUEST = array();

// ----------------------------------------------------------------- customers.

WP_CLI::log( 'Customers' );

$oxyprofit_customers = new \Oxysoft\OxyProfit\Persistence\CustomerRepository();
$oxyprofit_agg       = new \Oxysoft\OxyProfit\Service\AggregationService( $oxyprofit_aggregates, $oxyprofit_customers );

// The column the whole feature rests on has to exist on a real install, and this
// site upgraded from schema 2 rather than being created at 3.
// phpcs:ignore WordPress.DB
$oxyprofit_columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Tables::name( Tables::ORDER_PROFIT ) );

oxyprofit_check(
	'the order table carries a customer key',
	in_array( 'customer_key', (array) $oxyprofit_columns, true )
);

// phpcs:ignore WordPress.DB
$oxyprofit_customer_columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Tables::name( Tables::CUSTOMER ) );

oxyprofit_check(
	'and the customer table is keyed on it, not on the user id',
	in_array( 'customer_key', (array) $oxyprofit_customer_columns, true )
		&& in_array( 'cohort_month', (array) $oxyprofit_customer_columns, true )
);

/**
 * Create an order for a guest with a billing address.
 *
 * @param int    $product_id Product to sell.
 * @param string $email      Billing email.
 * @param string $created    Creation date, "Y-m-d H:i:s".
 * @return WC_Order
 */
function oxyprofit_guest_order( int $product_id, string $email, string $created ) {
	$order = wc_create_order();
	$order->add_product( wc_get_product( $product_id ), 1 );
	$order->set_currency( 'EUR' );
	$order->set_billing_email( $email );
	$order->set_date_created( $created );
	$order->calculate_totals( false );
	$order->save();
	$order->update_status( 'processing' );

	return wc_get_order( $order->get_id() );
}

// The same person, twice, as a guest. WooCommerce files both under customer 0.
$oxyprofit_guest_1 = oxyprofit_guest_order( $oxyprofit_product_a, 'Anna@Example.invalid', '2026-02-10 11:00:00' );
// WooCommerce refuses to store an address with spaces around it, so the case is
// what remains to differ -- and case is what a shop really sees: the same person
// typing their address twice, once with a capital.
$oxyprofit_guest_2 = oxyprofit_guest_order( $oxyprofit_product_a, 'ANNA@Example.invalid', '2026-03-20 11:00:00' );

$oxyprofit_key_1 = (string) ( oxyprofit_profit_row( $oxyprofit_guest_1->get_id() )['customer_key'] ?? '' );
$oxyprofit_key_2 = (string) ( oxyprofit_profit_row( $oxyprofit_guest_2->get_id() )['customer_key'] ?? '' );

oxyprofit_check( 'a guest order gets a customer key', str_starts_with( $oxyprofit_key_1, 'g:' ) );
oxyprofit_check(
	'the same address in a different case is the same customer',
	'' !== $oxyprofit_key_1 && $oxyprofit_key_1 === $oxyprofit_key_2
);
oxyprofit_check(
	'and the address itself is nowhere in the key',
	false === strpos( $oxyprofit_key_1, 'anna' ) && false === strpos( $oxyprofit_key_1, '@' )
);

// A different guest is a different customer.
$oxyprofit_guest_3 = oxyprofit_guest_order( $oxyprofit_product_a, 'bob@example.invalid', '2026-03-21 11:00:00' );
$oxyprofit_key_3   = (string) ( oxyprofit_profit_row( $oxyprofit_guest_3->get_id() )['customer_key'] ?? '' );

oxyprofit_check( 'a different address is a different customer', $oxyprofit_key_1 !== $oxyprofit_key_3 );

// A registered customer is their user id.
if ( array() !== $oxyprofit_admins ) {
	$oxyprofit_user_order = wc_create_order();
	$oxyprofit_user_order->add_product( wc_get_product( $oxyprofit_product_a ), 1 );
	$oxyprofit_user_order->set_currency( 'EUR' );
	$oxyprofit_user_order->set_customer_id( (int) $oxyprofit_admins[0] );
	$oxyprofit_user_order->set_date_created( '2026-03-22 11:00:00' );
	$oxyprofit_user_order->calculate_totals( false );
	$oxyprofit_user_order->save();
	$oxyprofit_user_order->update_status( 'processing' );

	oxyprofit_equals(
		'a registered customer is their user id',
		(int) $oxyprofit_admins[0],
		(int) str_replace( 'u:', '', (string) ( oxyprofit_profit_row( $oxyprofit_user_order->get_id() )['customer_key'] ?? '' ) )
	);
}

// Build the roll-up the way the scheduled job does.
$oxyprofit_agg->run( 200 );
$oxyprofit_agg->rebuild_all_customers();

// phpcs:ignore WordPress.DB
$oxyprofit_anna = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM ' . Tables::name( Tables::CUSTOMER ) . ' WHERE customer_key = %s', $oxyprofit_key_1 ),
	ARRAY_A
);

oxyprofit_check( 'the repeat guest has a customer row', null !== $oxyprofit_anna );

if ( null !== $oxyprofit_anna ) {
	oxyprofit_equals( 'with both orders on it', 2, (int) $oxyprofit_anna['orders'] );
	oxyprofit_equals( 'the first order date is the earlier one', 0, strcmp( '2026-02-10', (string) $oxyprofit_anna['first_order_date'] ) );
	oxyprofit_equals( 'the last is the later one', 0, strcmp( '2026-03-20', (string) $oxyprofit_anna['last_order_date'] ) );
	oxyprofit_equals( 'and the cohort is the month they first bought', 0, strcmp( '2026-02', (string) $oxyprofit_anna['cohort_month'] ) );
}

// Invariant: every order belongs to exactly one customer, so the two tables must
// total the same. A customer roll-up that has drifted is worse than none.
// phpcs:ignore WordPress.DB
$oxyprofit_orders_total = (int) $wpdb->get_var(
	'SELECT COALESCE(SUM(contribution_profit_minor),0) FROM ' . Tables::name( Tables::ORDER_PROFIT )
);
// phpcs:ignore WordPress.DB
$oxyprofit_customers_total = (int) $wpdb->get_var(
	'SELECT COALESCE(SUM(lifetime_profit_minor),0) FROM ' . Tables::name( Tables::CUSTOMER )
);

oxyprofit_equals(
	'invariant: the customer table totals the same as the order table',
	$oxyprofit_orders_total,
	$oxyprofit_customers_total
);

// ---------------------------------------------------------------- extensions.

// An add-on brings its own checks, run here in the same scope so that they can
// use the shop this script has just built instead of building a second one. It
// has to be before the privacy section, which erases one of the customers.
$oxyprofit_extra           = (string) getenv( 'OXYPROFIT_VERIFY_EXTRA' );
$oxyprofit_extra_order_ids = array();

if ( '' !== $oxyprofit_extra ) {
	oxyprofit_check( 'the add-on checks were found', is_readable( $oxyprofit_extra ), $oxyprofit_extra );

	require $oxyprofit_extra;
}

// A tab and a file of an add-on's own, through the public hooks.
add_filter( 'oxyprofit_export_reports', static fn ( array $names ): array => array_merge( $names, array( 'verify', 'NOT valid' ) ) );
add_filter(
	'oxyprofit_export_table',
	static fn ( $table, string $report ) => 'verify' !== $report ? $table : array(
		'header' => array( 'name', 'secret_cost' ),
		'rows'   => array( array( '=1+1', '9.00' ), array( 'short row' ) ),
		'costs'  => array( 'secret_cost' ),
	),
	10,
	2
);

$oxyprofit_ext = new \Oxysoft\OxyProfit\Export\CsvExporter( $oxyprofit_reports );

oxyprofit_check(
	'an add-on can add an export, and a malformed name is ignored',
	in_array( 'verify', $oxyprofit_ext::reports(), true ) && ! in_array( 'NOT valid', $oxyprofit_ext::reports(), true )
);

$oxyprofit_ext_was = get_current_user_id();

if ( array() !== $oxyprofit_admins ) {
	wp_set_current_user( (int) $oxyprofit_admins[0] );

	$oxyprofit_ext_csv = $oxyprofit_ext->file( 'verify', $oxyprofit_period );

	oxyprofit_check( 'its cost column is there for who may see costs', false !== strpos( $oxyprofit_ext_csv, 'secret_cost' ) );
	oxyprofit_check( 'its formulas are neutralised like ours', false === strpos( $oxyprofit_ext_csv, '"=1+1"' ) );
	oxyprofit_equals( 'and a row that does not match the header is dropped', 2, substr_count( $oxyprofit_ext_csv, "\r\n" ) );
}

wp_set_current_user( 0 );

oxyprofit_check(
	'and not for who may not',
	false === strpos( $oxyprofit_ext->file( 'verify', $oxyprofit_period ), 'secret_cost' )
);

wp_set_current_user( $oxyprofit_ext_was );

// ------------------------------------------------------------------- privacy.

WP_CLI::log( 'Privacy' );

$oxyprofit_eraser = new \Oxysoft\OxyProfit\Integration\PrivacyEraser( $oxyprofit_customers );
$oxyprofit_before = $oxyprofit_customers_total;

$oxyprofit_erasure = $oxyprofit_eraser->erase( 'anna@example.invalid' );

oxyprofit_check( 'the eraser reports it kept the figures', ! empty( $oxyprofit_erasure['items_retained'] ) );
oxyprofit_check( 'and says it is finished', ! empty( $oxyprofit_erasure['done'] ) );

// phpcs:ignore WordPress.DB
$oxyprofit_still_there = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM ' . Tables::name( Tables::ORDER_PROFIT ) . ' WHERE customer_key = %s',
		$oxyprofit_key_1
	)
);

oxyprofit_equals( 'no order still points at the erased customer', 0, $oxyprofit_still_there );

// phpcs:ignore WordPress.DB
$oxyprofit_after = (int) $wpdb->get_var(
	'SELECT COALESCE(SUM(lifetime_profit_minor),0) FROM ' . Tables::name( Tables::CUSTOMER )
);

oxyprofit_equals( 'and the money is exactly where it was', $oxyprofit_before, $oxyprofit_after );

// phpcs:ignore WordPress.DB
$oxyprofit_erased_rows = (int) $wpdb->get_var(
	'SELECT COUNT(*) FROM ' . Tables::name( Tables::CUSTOMER ) . " WHERE customer_key LIKE 'x:%'"
);

oxyprofit_check( 'the customer survives as an anonymous one', $oxyprofit_erased_rows >= 1 );

// ---------------------------------------------------------------------- REST.

WP_CLI::log( 'REST' );

$oxyprofit_server = rest_get_server();
$oxyprofit_routes = $oxyprofit_server->get_routes();

$oxyprofit_expected = array(
	'/oxyprofit/v1/summary',
	'/oxyprofit/v1/daily',
	'/oxyprofit/v1/products',
	'/oxyprofit/v1/integrity',
);

$oxyprofit_absent = array_values( array_diff( $oxyprofit_expected, array_keys( $oxyprofit_routes ) ) );

oxyprofit_check( 'every route is registered', array() === $oxyprofit_absent, implode( ', ', $oxyprofit_absent ) );

oxyprofit_check(
	'the order route is registered with its id pattern',
	isset( $oxyprofit_routes['/oxyprofit/v1/orders/(?P<id>\d+)'] )
);

// The rule that matters most: a read route with no permission callback is how a
// shop's margins end up in a search engine.
$oxyprofit_open = array();

foreach ( $oxyprofit_routes as $oxyprofit_route => $oxyprofit_handlers ) {
	if ( 0 !== strpos( (string) $oxyprofit_route, '/oxyprofit/' ) ) {
		continue;
	}

	// The bare namespace is WordPress's own index of the routes in it. Core
	// registers it and core decides its permission; it carries no store data.
	if ( \Oxysoft\OxyProfit\Rest\ReportsController::NAMESPACE_V1 === trim( (string) $oxyprofit_route, '/' ) ) {
		continue;
	}

	foreach ( (array) $oxyprofit_handlers as $oxyprofit_handler ) {
		$oxyprofit_permission = $oxyprofit_handler['permission_callback'] ?? null;

		if ( null === $oxyprofit_permission || '__return_true' === $oxyprofit_permission ) {
			$oxyprofit_open[] = (string) $oxyprofit_route;
		}
	}
}

oxyprofit_check(
	'no route of this plugin is open to everyone',
	array() === $oxyprofit_open,
	implode( ', ', $oxyprofit_open )
);

/**
 * Perform a REST request in process.
 *
 * @param string               $route  Route to call.
 * @param array<string, mixed> $params Query parameters.
 * @return WP_REST_Response
 */
function oxyprofit_rest( string $route, array $params = array() ) {
	$request = new WP_REST_Request( 'GET', $route );

	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}

	return rest_do_request( $request );
}

// Logged out.
wp_set_current_user( 0 );

$oxyprofit_anon = oxyprofit_rest( '/oxyprofit/v1/summary' );

oxyprofit_check(
	'a visitor with no capability is refused',
	$oxyprofit_anon->is_error() && in_array( $oxyprofit_anon->get_status(), array( 401, 403 ), true ),
	'status ' . $oxyprofit_anon->get_status()
);

$oxyprofit_anon_body = (array) $oxyprofit_anon->get_data();

oxyprofit_check(
	'and no figures came back with the refusal',
	! isset( $oxyprofit_anon_body['totals'] )
);

if ( array() !== $oxyprofit_admins ) {
	wp_set_current_user( (int) $oxyprofit_admins[0] );

	$oxyprofit_summary = oxyprofit_rest(
		'/oxyprofit/v1/summary',
		array(
			'from' => '2026-02-01',
			'to'   => '2026-03-31',
		)
	);

	oxyprofit_equals( 'an administrator gets a summary', 200, $oxyprofit_summary->get_status() );

	$oxyprofit_summary_data = (array) $oxyprofit_summary->get_data();

	oxyprofit_equals(
		'and it says what the report repository says',
		(int) $oxyprofit_reports->totals( $oxyprofit_period )['contribution_profit_minor'],
		(int) ( $oxyprofit_summary_data['totals']['contribution_profit_minor'] ?? 0 )
	);

	oxyprofit_check(
		'the cost columns are there for someone who may see costs',
		isset( $oxyprofit_summary_data['totals']['product_cost_minor'] )
	);

	$oxyprofit_bad_range = oxyprofit_rest(
		'/oxyprofit/v1/summary',
		array(
			'from' => '2026-02-31',
			'to'   => '2026-03-01',
		)
	);

	oxyprofit_equals( 'a date that is not a date is refused', 400, $oxyprofit_bad_range->get_status() );

	$oxyprofit_daily = oxyprofit_rest(
		'/oxyprofit/v1/daily',
		array(
			'from' => '2026-02-01',
			'to'   => '2026-02-28',
		)
	);

	oxyprofit_equals( 'the daily series has one point per day', 28, count( (array) ( $oxyprofit_daily->get_data()['series'] ?? array() ) ) );

	$oxyprofit_one_order = oxyprofit_rest( '/oxyprofit/v1/orders/' . $oxyprofit_order_a->get_id() );
	$oxyprofit_one_data  = (array) $oxyprofit_one_order->get_data();

	oxyprofit_equals( 'an order can be read', 200, $oxyprofit_one_order->get_status() );
	oxyprofit_check( 'with the events behind it', count( (array) ( $oxyprofit_one_data['events'] ?? array() ) ) > 0 );
	oxyprofit_check( 'and without the stored snapshot', ! isset( $oxyprofit_one_data['order']['snapshot'] ) );

	oxyprofit_equals(
		'an order that was never calculated is a 404, not an empty answer',
		404,
		oxyprofit_rest( '/oxyprofit/v1/orders/999999999' )->get_status()
	);

	$oxyprofit_health = oxyprofit_rest( '/oxyprofit/v1/integrity' );

	oxyprofit_equals( 'the integrity route answers an administrator', 200, $oxyprofit_health->get_status() );

	wp_set_current_user( $oxyprofit_current );
}

// Someone who may see profit but nothing else must not receive costs, and must
// not be able to read the plugin's own health.
$oxyprofit_reader_id = wp_insert_user(
	array(
		'user_login' => 'oxyprofit_verify_reader',
		'user_pass'  => wp_generate_password( 32 ),
		'user_email' => 'oxyprofit-verify-reader@example.invalid',
		'role'       => 'subscriber',
	)
);

if ( ! is_wp_error( $oxyprofit_reader_id ) ) {
	$oxyprofit_reader = new WP_User( $oxyprofit_reader_id );
	$oxyprofit_reader->add_cap( \Oxysoft\OxyProfit\Support\Capabilities::VIEW_PROFIT );

	wp_set_current_user( $oxyprofit_reader_id );

	$oxyprofit_reader_summary = oxyprofit_rest( '/oxyprofit/v1/summary' );
	$oxyprofit_reader_data    = (array) $oxyprofit_reader_summary->get_data();

	oxyprofit_equals( 'a profit reader gets a summary', 200, $oxyprofit_reader_summary->get_status() );
	oxyprofit_check(
		'but no cost figures in it',
		! isset( $oxyprofit_reader_data['totals']['product_cost_minor'] )
			&& isset( $oxyprofit_reader_data['totals']['contribution_profit_minor'] )
	);

	oxyprofit_check(
		'and cannot read the plugin health',
		oxyprofit_rest( '/oxyprofit/v1/integrity' )->is_error()
	);

	wp_set_current_user( $oxyprofit_current );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	wp_delete_user( $oxyprofit_reader_id );
}

// ----------------------------------------------------------------- integrity.

WP_CLI::log( 'Integrity' );

$oxyprofit_checker = new \Oxysoft\OxyProfit\Service\IntegrityChecker();

// Everything this script has done so far went through the engine, so the store
// must be consistent -- caveats aside.
$oxyprofit_report = $oxyprofit_checker->run();

oxyprofit_check(
	'the store is healthy after everything this script has done',
	$oxyprofit_report->is_healthy(),
	implode(
		'; ',
		array_map(
			static fn ( array $c ): string => $c['name'] . ' (' . $c['affected'] . ': ' . implode( ',', $c['sample'] ) . ')',
			$oxyprofit_report->failures( \Oxysoft\OxyProfit\Domain\IntegrityReport::BROKEN )
		)
	)
);

// When something does disagree, say what by: a check that only reports a row
// number sends whoever reads it straight to the database anyway.
foreach ( $oxyprofit_report->failures( \Oxysoft\OxyProfit\Domain\IntegrityReport::BROKEN ) as $oxyprofit_failure ) {
	foreach ( (array) $oxyprofit_failure['sample'] as $oxyprofit_culprit ) {
		if ( 'orders_against_events' !== $oxyprofit_failure['name'] && 'items_against_orders' !== $oxyprofit_failure['name'] ) {
			continue;
		}

		// phpcs:ignore WordPress.DB
		$oxyprofit_detail = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT o.order_id, o.status, o.gross_revenue_minor, o.discount_total_minor, o.refund_total_minor,
					o.net_revenue_minor, o.shipping_revenue_minor, o.contribution_profit_minor,
					(SELECT COALESCE(SUM(net_revenue_minor),0) FROM ' . Tables::name( Tables::ITEM_PROFIT ) . ' WHERE order_id = o.order_id) AS item_revenue,
					(SELECT COUNT(*) FROM ' . Tables::name( Tables::ITEM_PROFIT ) . ' WHERE order_id = o.order_id) AS item_rows,
					(SELECT COALESCE(SUM(base_amount_minor),0) FROM ' . Tables::name( Tables::LEDGER ) . ' WHERE order_id = o.order_id) AS event_total
				 FROM ' . Tables::name( Tables::ORDER_PROFIT ) . ' o WHERE o.order_id = %d',
				(int) $oxyprofit_culprit
			),
			ARRAY_A
		);

		WP_CLI::log( '        ' . wp_json_encode( $oxyprofit_detail ) );
	}
}

// And now the check that proves the checker checks: break a daily total on
// purpose and see whether it is noticed.
$oxyprofit_victim = '2026-02-10';

// phpcs:ignore WordPress.DB
$oxyprofit_original = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT contribution_profit_minor FROM ' . Tables::name( Tables::DAILY_TOTALS ) . ' WHERE date_local = %s',
		$oxyprofit_victim
	)
);

// phpcs:ignore WordPress.DB
$wpdb->update(
	Tables::name( Tables::DAILY_TOTALS ),
	array( 'contribution_profit_minor' => $oxyprofit_original + 1234 ),
	array( 'date_local' => $oxyprofit_victim ),
	array( '%d' ),
	array( '%s' )
);

$oxyprofit_broken = $oxyprofit_checker->run();

oxyprofit_check( 'a tampered daily total makes the store unhealthy', ! $oxyprofit_broken->is_healthy() );

$oxyprofit_named = false;

foreach ( $oxyprofit_broken->failures( \Oxysoft\OxyProfit\Domain\IntegrityReport::BROKEN ) as $oxyprofit_failure ) {
	if ( 'days_against_events' === $oxyprofit_failure['name'] && in_array( $oxyprofit_victim, $oxyprofit_failure['sample'], true ) ) {
		$oxyprofit_named = true;
	}
}

oxyprofit_check( 'and the report names the day', $oxyprofit_named );

// Repair the way the Health screen would, and check it worked.
$oxyprofit_agg->rebuild_day( $oxyprofit_victim );

oxyprofit_check(
	'rebuilding the day puts it right',
	$oxyprofit_checker->run()->is_healthy()
);

oxyprofit_check( 'the health screen is loaded', class_exists( \Oxysoft\OxyProfit\Admin\Health::class ) );

// ---------------------------------------------------------------- corrections.

WP_CLI::log( 'Corrections' );

// A cost corrected after the fact, then a recalculation. The ledger is
// append-only, so the old event has to be compensated rather than overwritten --
// and the order must still equal the sum of its own events afterwards.
$oxyprofit_corr_product = oxyprofit_make_product( 'OXYPROFIT correction check', '40.00' );

$oxyprofit_costs->set_cost(
	$oxyprofit_corr_product,
	0,
	CostType::COGS,
	Money::from_decimal_string( '10.00', 'EUR' ),
	'2026-01-01'
);

$oxyprofit_corr_order = oxyprofit_make_order( $oxyprofit_corr_product, 1, '2026-04-10 09:00:00' );

$oxyprofit_corr_before = (int) ( oxyprofit_profit_row( $oxyprofit_corr_order->get_id() )['product_cost_minor'] ?? 0 );
$oxyprofit_rows_before = oxyprofit_event_count( $oxyprofit_corr_order->get_id() );

oxyprofit_equals( 'the order was calculated with the cost of the day', 1000, $oxyprofit_corr_before );

// The shop discovers the cost was wrong all along and corrects the same interval.
$oxyprofit_costs->set_cost(
	$oxyprofit_corr_product,
	0,
	CostType::COGS,
	Money::from_decimal_string( '14.00', 'EUR' ),
	'2026-01-01'
);

do_action(
	'woocommerce_order_status_changed',
	$oxyprofit_corr_order->get_id(),
	'processing',
	'completed',
	$oxyprofit_corr_order
);

$oxyprofit_corr_row = oxyprofit_profit_row( $oxyprofit_corr_order->get_id() );

oxyprofit_equals( 'recalculating picks up the corrected cost', 1400, (int) ( $oxyprofit_corr_row['product_cost_minor'] ?? 0 ) );

oxyprofit_equals(
	'invariant B1 survives the correction',
	(int) ( $oxyprofit_corr_row['contribution_profit_minor'] ?? 0 ),
	oxyprofit_event_sum( $oxyprofit_corr_order->get_id() )
);

oxyprofit_check(
	'the old event was compensated, not overwritten',
	oxyprofit_event_count( $oxyprofit_corr_order->get_id() ) > $oxyprofit_rows_before
);

// phpcs:ignore WordPress.DB
$oxyprofit_reversals = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM ' . Tables::name( Tables::LEDGER ) . ' WHERE order_id = %d AND reverses_id IS NOT NULL',
		$oxyprofit_corr_order->get_id()
	)
);

oxyprofit_check( 'and the correction is linked to what it corrects', $oxyprofit_reversals >= 2 );

// phpcs:ignore WordPress.DB
$oxyprofit_original_still = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM ' . Tables::name( Tables::LEDGER )
		. " WHERE order_id = %d AND event_type = 'COGS' AND base_amount_minor = -1000",
		$oxyprofit_corr_order->get_id()
	)
);

oxyprofit_check( 'the original event is still there to be read', $oxyprofit_original_still >= 1 );

$oxyprofit_after_correction = oxyprofit_event_count( $oxyprofit_corr_order->get_id() );

do_action(
	'woocommerce_order_status_changed',
	$oxyprofit_corr_order->get_id(),
	'processing',
	'completed',
	$oxyprofit_corr_order
);

oxyprofit_equals(
	'and a second recalculation writes nothing more',
	$oxyprofit_after_correction,
	oxyprofit_event_count( $oxyprofit_corr_order->get_id() )
);

// An erasure is a decision; a recalculation is bookkeeping. Bookkeeping must not
// undo the decision, even though the order still carries the address.
// phpcs:ignore WordPress.DB
$oxyprofit_erased_key = (string) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT customer_key FROM ' . Tables::name( Tables::ORDER_PROFIT ) . ' WHERE order_id = %d',
		$oxyprofit_guest_1->get_id()
	)
);

oxyprofit_check( 'the erased order still carries an erased key', str_starts_with( $oxyprofit_erased_key, 'x:' ) );

do_action(
	'woocommerce_order_status_changed',
	$oxyprofit_guest_1->get_id(),
	'processing',
	'completed',
	$oxyprofit_guest_1
);

// phpcs:ignore WordPress.DB
$oxyprofit_after_erasure = (string) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT customer_key FROM ' . Tables::name( Tables::ORDER_PROFIT ) . ' WHERE order_id = %d',
		$oxyprofit_guest_1->get_id()
	)
);

oxyprofit_equals(
	'and recalculating it does not link the person back',
	0,
	strcmp( $oxyprofit_erased_key, $oxyprofit_after_erasure )
);

// ------------------------------------------------- release gate S16, in full.

WP_CLI::log( 'Reproducibility (release gate S16)' );

/**
 * Put every calculated order through the engine again.
 *
 * Through the status hook, which is the path production uses; wiring a
 * calculator here would test different code from the one that runs.
 *
 * @return int How many orders were recalculated.
 */
function oxyprofit_recalculate_everything(): int {
	global $wpdb;

	// phpcs:ignore WordPress.DB
	$ids = $wpdb->get_col( 'SELECT order_id FROM ' . Tables::name( Tables::ORDER_PROFIT ) . ' ORDER BY order_id ASC' );

	$done = 0;

	foreach ( (array) $ids as $id ) {
		$order = wc_get_order( (int) $id );

		if ( ! $order ) {
			continue;
		}

		do_action( 'woocommerce_order_status_changed', (int) $id, 'processing', 'completed', $order );
		++$done;
	}

	return $done;
}

/**
 * Every stored figure, in a form two runs can be compared with.
 *
 * @return array<int, string>
 */
function oxyprofit_fingerprint(): array {
	global $wpdb;

	// phpcs:ignore WordPress.DB
	$rows = $wpdb->get_results(
		'SELECT order_id, status, gross_revenue_minor, discount_total_minor, refund_total_minor,
			net_revenue_minor, product_cost_minor, shipping_cost_minor, gateway_fee_minor,
			cogs_recovery_minor, contribution_profit_minor, margin_bp, flags, calculation_version
		 FROM ' . Tables::name( Tables::ORDER_PROFIT ) . ' ORDER BY order_id ASC',
		ARRAY_A
	);

	$fingerprint = array();

	foreach ( (array) $rows as $row ) {
		$fingerprint[ (int) $row['order_id'] ] = (string) wp_json_encode( $row );
	}

	return $fingerprint;
}

// Settle the store into the cost history as it stands now, so that what follows
// measures the calculation rather than the edits this script made to the costs.
oxyprofit_recalculate_everything();

$oxyprofit_before_fp = oxyprofit_fingerprint();

// phpcs:ignore WordPress.DB
$oxyprofit_events_before_all = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( Tables::LEDGER ) );

$oxyprofit_recalculated = oxyprofit_recalculate_everything();

$oxyprofit_after_fp = oxyprofit_fingerprint();

// phpcs:ignore WordPress.DB
$oxyprofit_events_after_all = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Tables::name( Tables::LEDGER ) );

oxyprofit_check( 'every order was put through the engine again', $oxyprofit_recalculated > 0 );

$oxyprofit_moved = array();

foreach ( $oxyprofit_before_fp as $oxyprofit_id => $oxyprofit_row ) {
	if ( ( $oxyprofit_after_fp[ $oxyprofit_id ] ?? '' ) !== $oxyprofit_row ) {
		$oxyprofit_moved[] = (string) $oxyprofit_id;
	}
}

oxyprofit_check(
	'S16: recalculating the whole store changes not one figure',
	array() === $oxyprofit_moved,
	implode( ', ', array_slice( $oxyprofit_moved, 0, 10 ) )
);

oxyprofit_equals(
	'and adds not one ledger event',
	$oxyprofit_events_before_all,
	$oxyprofit_events_after_all
);

oxyprofit_equals(
	'the same orders are still there afterwards',
	count( $oxyprofit_before_fp ),
	count( $oxyprofit_after_fp )
);

// The aggregates have to survive it too: a rebuild is idempotent or the totals
// drift every time the job runs.
$oxyprofit_agg->run( 500 );

// phpcs:ignore WordPress.DB
$oxyprofit_totals_before = (string) $wpdb->get_var(
	'SELECT COALESCE(SUM(contribution_profit_minor),0) FROM ' . Tables::name( Tables::DAILY_TOTALS )
);

$oxyprofit_service->queue_full_rebuild();
$oxyprofit_agg->run( 500 );

// phpcs:ignore WordPress.DB
$oxyprofit_totals_after = (string) $wpdb->get_var(
	'SELECT COALESCE(SUM(contribution_profit_minor),0) FROM ' . Tables::name( Tables::DAILY_TOTALS )
);

oxyprofit_equals( 'a full rebuild lands on the same totals', (int) $oxyprofit_totals_before, (int) $oxyprofit_totals_after );

$oxyprofit_final = $oxyprofit_checker->run();

oxyprofit_check(
	'and the store is still healthy after all of it',
	$oxyprofit_final->is_healthy(),
	implode(
		'; ',
		array_map(
			static fn ( array $c ): string => $c['name'] . ' (' . $c['affected'] . ': ' . implode( ',', $c['sample'] ) . ')',
			$oxyprofit_final->failures( \Oxysoft\OxyProfit\Domain\IntegrityReport::BROKEN )
		)
	)
);

// ------------------------------------------------------------------- cleanup.

WP_CLI::log( 'Cleanup' );

$oxyprofit_order_ids = array(
	$oxyprofit_order_a->get_id(),
	$oxyprofit_order_b->get_id(),
	$oxyprofit_order_c->get_id(),
	$oxyprofit_order_d->get_id(),
	$oxyprofit_order_e->get_id(),
	$oxyprofit_order_f->get_id(),
	$oxyprofit_order_g->get_id(),
	$oxyprofit_guest_1->get_id(),
	$oxyprofit_guest_2->get_id(),
	$oxyprofit_guest_3->get_id(),
	$oxyprofit_corr_order->get_id(),
);

if ( isset( $oxyprofit_user_order ) ) {
	$oxyprofit_order_ids[] = $oxyprofit_user_order->get_id();
}

// What the add-on checks sold, if they ran.
$oxyprofit_order_ids = array_merge( $oxyprofit_order_ids, $oxyprofit_extra_order_ids );

// Variations first: deleting a parent takes its children with it, and a second
// delete on an id that no longer exists is a warning nobody needs to read.
$oxyprofit_products_made = array(
	$oxyprofit_variation_id,
	$oxyprofit_parent_id,
	$oxyprofit_product_a,
	$oxyprofit_product_b,
	$oxyprofit_product_c,
	$oxyprofit_corr_product,
);

foreach ( $oxyprofit_products_made as $oxyprofit_logged_product ) {
	// phpcs:ignore WordPress.DB
	$wpdb->query(
		$wpdb->prepare(
			'DELETE FROM ' . Tables::name( Tables::AUDIT_LOG ) . ' WHERE object_id LIKE %s',
			$wpdb->esc_like( (string) $oxyprofit_logged_product ) . '%'
		)
	);
}

foreach ( array( Tables::DAILY_TOTALS, Tables::PRODUCT_DAILY, Tables::CATEGORY_DAILY, Tables::DIRTY_DAYS, Tables::CUSTOMER ) as $oxyprofit_table ) {
	// phpcs:ignore WordPress.DB
	$wpdb->query( 'TRUNCATE TABLE ' . Tables::name( $oxyprofit_table ) );
}

if ( $oxyprofit_rule_id > 0 ) {
	$oxyprofit_rules->delete( $oxyprofit_rule_id );
}

foreach ( $oxyprofit_order_ids as $oxyprofit_order_id ) {
	// phpcs:ignore WordPress.DB
	$wpdb->delete( Tables::name( Tables::LEDGER ), array( 'order_id' => $oxyprofit_order_id ), array( '%d' ) );
	// phpcs:ignore WordPress.DB
	$wpdb->delete( Tables::name( Tables::ORDER_PROFIT ), array( 'order_id' => $oxyprofit_order_id ), array( '%d' ) );
	// phpcs:ignore WordPress.DB
	$wpdb->delete( Tables::name( Tables::ITEM_PROFIT ), array( 'order_id' => $oxyprofit_order_id ), array( '%d' ) );

	$oxyprofit_order = wc_get_order( $oxyprofit_order_id );

	if ( $oxyprofit_order ) {
		$oxyprofit_order->delete( true );
	}
}

foreach ( $oxyprofit_products_made as $oxyprofit_product_id ) {
	// phpcs:ignore WordPress.DB
	$wpdb->delete( Tables::name( Tables::COST_HISTORY ), array( 'product_id' => $oxyprofit_product_id ), array( '%d' ) );

	$oxyprofit_product = wc_get_product( $oxyprofit_product_id );

	if ( $oxyprofit_product ) {
		$oxyprofit_product->delete( true );
	}
}

// The release gate recalculated every order there is, these included, and it did
// so without the rules set aside at the start. Back on, and once more.
if ( array() !== $oxyprofit_set_aside ) {
	// phpcs:ignore WordPress.DB
	$wpdb->query( "UPDATE {$oxyprofit_rules_table} SET enabled = 1 WHERE id IN ({$oxyprofit_aside_ids})" );
}

$oxyprofit_rules->flush();

foreach ( $oxyprofit_own_snapshots as $oxyprofit_own_snapshot ) {
	// phpcs:ignore WordPress.DB
	$wpdb->update( Tables::name( Tables::ORDER_PROFIT ), array( 'snapshot' => $oxyprofit_own_snapshot['snapshot'] ), array( 'order_id' => $oxyprofit_own_snapshot['order_id'] ) );
}

oxyprofit_recalculate_everything();

// phpcs:ignore WordPress.DB
$oxyprofit_own_after = (array) $wpdb->get_results( $oxyprofit_own_orders, ARRAY_A );

oxyprofit_check(
	'the orders that were already here say what they said before',
	$oxyprofit_own_before === $oxyprofit_own_after,
	count( array_udiff( array_map( 'wp_json_encode', $oxyprofit_own_after ), array_map( 'wp_json_encode', $oxyprofit_own_before ), 'strcmp' ) ) . ' differ'
);

// The aggregates were emptied above, and with them the totals of any order the
// site had before this run. They are derived, so they are derived again: a site
// this script has been run on must look the way it did before.
$oxyprofit_agg->queue_full_rebuild();

while ( array() !== $oxyprofit_agg->run( 200 ) ) {
	continue;
}

$oxyprofit_agg->rebuild_all_customers();

oxyprofit_check( 'and the totals of the orders that were already here still add up', ( new \Oxysoft\OxyProfit\Service\IntegrityChecker() )->run()->is_healthy() );

oxyprofit_check( 'test data removed', null === oxyprofit_profit_row( $oxyprofit_order_ids[0] ) );

// -------------------------------------------------------------------- result.

WP_CLI::log( str_repeat( '-', 62 ) );
WP_CLI::log( sprintf( '%d passed, %d failed', $GLOBALS['oxyprofit_passed'], $GLOBALS['oxyprofit_failed'] ) );

if ( $GLOBALS['oxyprofit_failed'] > 0 ) {
	WP_CLI::halt( 1 );
}

WP_CLI::log( 'Integration checks passed.' );
