<?php
/**
 * Plugin Name:       OxyProfit – Real Profit for WooCommerce
 * Plugin URI:        https://oxywp.com/plugins/oxyprofit-for-woocommerce/
 * Update URI:        https://oxywp.com/plugins/oxyprofit-for-woocommerce/
 * Description:       Know your real profit before you sell. Cost of goods, fees, shipping and refunds turned into a reproducible profit figure for every order, product and category.
 * Version:           0.2.2
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            Oxysoft
 * Author URI:        https://oxysoft.it/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       oxyprofit-for-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 9.0
 * WC tested up to:   11.4
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

// Updates come from the product site, because this plugin is not in the
// WordPress.org directory. The file is left out of a build made for the
// directory, where updating from anywhere else is not allowed. It is loaded
// before everything else and whatever the requirements below say: a site
// this version cannot run on is exactly the one that needs the next.
if ( is_readable( __DIR__ . '/self-update.php' ) ) {
	require_once __DIR__ . '/self-update.php';
	SelfUpdate\register();
}

const VERSION     = '0.2.2';
const PLUGIN_FILE = __FILE__;
const MIN_PHP     = '8.1';
const MIN_WC      = '9.0';

/**
 * The version of what this plugin offers to an add-on.
 *
 * A whole number that goes up only when something an add-on relies on changes
 * shape: the `oxyprofit_*` hooks marked @since 0.2.0 and the classes listed in
 * docs/architecture.md section 8. An add-on reads it to know whether it can
 * attach, instead of guessing from the plugin's version number.
 */
const EXTENSION_API = 1;

/**
 * Absolute path to the plugin directory, with a trailing slash.
 *
 * @return string
 */
function plugin_dir(): string {
	return plugin_dir_path( __FILE__ );
}

/**
 * Public URL of the plugin directory, with a trailing slash.
 *
 * @return string
 */
function plugin_url(): string {
	return plugin_dir_url( __FILE__ );
}

/**
 * Minimal PSR-4 autoloader.
 *
 * The plugin ships no third-party runtime dependency, so Composer's autoloader
 * is a development tool only and never has to be bundled.
 *
 * @param string $class_name Fully qualified class name.
 * @return void
 */
function autoload( string $class_name ): void {
	$prefix = __NAMESPACE__ . '\\';

	if ( 0 !== strpos( $class_name, $prefix ) ) {
		return;
	}

	$relative = substr( $class_name, strlen( $prefix ) );
	$path     = plugin_dir() . 'src/' . str_replace( '\\', '/', $relative ) . '.php';

	if ( is_readable( $path ) ) {
		require_once $path;
	}
}
spl_autoload_register( __NAMESPACE__ . '\\autoload' );

/**
 * Declare compatibility with WooCommerce features.
 *
 * HPOS is a hard requirement of this plugin's design: order data is only ever
 * read through the CRUD API, never assumed to live in wp_posts.
 *
 * @return void
 */
function declare_woocommerce_compatibility(): void {
	if ( ! class_exists( FeaturesUtil::class ) ) {
		return;
	}

	FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
}
add_action( 'before_woocommerce_init', __NAMESPACE__ . '\\declare_woocommerce_compatibility' );

/**
 * Load the translations shipped in the package.
 *
 * WordPress does this by itself only from 6.7 on; before that it looks for them
 * in wp-content/languages and nowhere else. On `init` and not earlier, or 6.7
 * complains that it was asked too soon.
 *
 * @return void
 */
function load_translations(): void {
	load_plugin_textdomain( 'oxyprofit-for-woocommerce', false, dirname( plugin_basename( PLUGIN_FILE ) ) . '/languages' );
}
add_action( 'init', __NAMESPACE__ . '\\load_translations' );

/**
 * Whether the environment satisfies the plugin's requirements.
 *
 * @return bool
 */
function requirements_met(): bool {
	return version_compare( PHP_VERSION, MIN_PHP, '>=' )
		&& class_exists( 'WooCommerce' )
		&& defined( 'WC_VERSION' )
		&& version_compare( (string) constant( 'WC_VERSION' ), MIN_WC, '>=' );
}

/**
 * Explain, once, why the plugin is not running.
 *
 * @return void
 */
function requirements_notice(): void {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	$message = class_exists( 'WooCommerce' )
		? __( 'OxyProfit for WooCommerce needs PHP 8.1 or later and WooCommerce 9.0 or later.', 'oxyprofit-for-woocommerce' )
		: __( 'OxyProfit for WooCommerce needs WooCommerce to be installed and active.', 'oxyprofit-for-woocommerce' );

	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html( $message )
	);
}

/**
 * Boot the plugin once WooCommerce is loaded.
 *
 * @return void
 */
function bootstrap(): void {
	if ( ! requirements_met() ) {
		add_action( 'admin_notices', __NAMESPACE__ . '\\requirements_notice' );

		return;
	}

	( new Plugin() )->boot();

	/**
	 * Fires when the plugin has verified its environment and started.
	 *
	 * This is where an add-on registers its own screens and routes: the menu
	 * they hang from is queued, and nothing has been drawn yet.
	 *
	 * @since 0.1.0
	 */
	do_action( 'oxyprofit_init' );
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\bootstrap', 20 );

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );

// Deactivation stops the scheduled work and nothing else: the tables and every
// figure in them stay exactly where they are.
register_deactivation_hook( __FILE__, array( Integration\Scheduler::class, 'unschedule' ) );
register_deactivation_hook( __FILE__, array( Service\RuleBackfill::class, 'unschedule' ) );
