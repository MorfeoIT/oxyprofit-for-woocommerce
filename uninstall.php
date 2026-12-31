<?php
/**
 * What happens when the plugin is deleted.
 *
 * Deleting a plugin is not the same as deciding to throw away years of cost
 * history, so by default **nothing is removed**. A merchant who wants the data
 * gone turns on "delete data on uninstall" first, and then means it.
 *
 * This file runs outside the plugin: WordPress loads it directly, with no class
 * of ours autoloaded, so everything it needs is spelled out here.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove everything this plugin owns from one site.
 *
 * @param \wpdb $wpdb Database handle.
 * @return void
 */
function oxyprofit_uninstall_site( $wpdb ): void {
	$settings = get_option( 'oxyprofit_settings', array() );

	// The default is to keep everything. Only an explicit yes removes data.
	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	$tables = array(
		'oxyprofit_profit_ledger',
		'oxyprofit_order_profit',
		'oxyprofit_order_item_profit',
		'oxyprofit_cost_history',
		'oxyprofit_cost_rules',
		'oxyprofit_daily_totals',
		'oxyprofit_product_profit_daily',
		'oxyprofit_category_profit_daily',
		'oxyprofit_customer_profit',
		'oxyprofit_jobs',
		'oxyprofit_audit_log',
		'oxyprofit_dirty_days',
	);

	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall, table names from a fixed list.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" );
	}

	$options = array(
		'oxyprofit_settings',
		'oxyprofit_db_version',
		'oxyprofit_capabilities_version',
		'oxyprofit_customer_salt',
	);

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Transients this plugin makes: held import files and their previews.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall; there is no core API for a prefix delete.
	$wpdb->query(
		"DELETE FROM {$wpdb->options}
		 WHERE option_name LIKE '_transient_oxyprofit\_%'
			OR option_name LIKE '_transient_timeout_oxyprofit\_%'"
	);

	// The capabilities, from every role that has them.
	$capabilities = array(
		'oxyprofit_view_profit',
		'oxyprofit_view_cogs',
		'oxyprofit_edit_cogs',
		'oxyprofit_view_costs',
		'oxyprofit_edit_costs',
		'oxyprofit_view_ad_cost',
		'oxyprofit_view_company_profit',
		'oxyprofit_use_simulator',
		'oxyprofit_manage_settings',
		'oxyprofit_export_data',
	);

	$roles = wp_roles();

	foreach ( $roles->role_objects as $role ) {
		foreach ( $capabilities as $capability ) {
			$role->remove_cap( $capability );
		}
	}
}

global $wpdb;

if ( is_multisite() ) {
	// Each site keeps its own tables, its own settings and its own answer to the
	// question of whether the data should go.
	$oxyprofit_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( (array) $oxyprofit_sites as $oxyprofit_site_id ) {
		switch_to_blog( (int) $oxyprofit_site_id );
		oxyprofit_uninstall_site( $wpdb );
		restore_current_blog();
	}
} else {
	oxyprofit_uninstall_site( $wpdb );
}
