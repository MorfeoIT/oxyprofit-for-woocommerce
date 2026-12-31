<?php
/**
 * Schema creation and versioned upgrades.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Persistence;

/**
 * Creates the plugin's tables and moves them between schema versions.
 *
 * Migrations are idempotent: each run checks the current state before acting,
 * so an upgrade interrupted halfway can simply be run again. Ordinary upgrades
 * never drop a column or delete a row.
 *
 * See docs/database-schema.md section 11.
 */
final class Migrator {

	/**
	 * Schema version this build expects.
	 */
	public const SCHEMA_VERSION = 3;

	/**
	 * Option holding the installed schema version.
	 */
	public const VERSION_OPTION = 'oxyprofit_db_version';

	/**
	 * Bring the database up to SCHEMA_VERSION.
	 *
	 * @return void
	 */
	public function migrate(): void {
		$installed = (int) get_option( self::VERSION_OPTION, 0 );

		if ( $installed >= self::SCHEMA_VERSION ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$this->before_schema( $installed );

		foreach ( $this->schema() as $statement ) {
			dbDelta( $statement );
		}

		$this->after_schema( $installed );

		update_option( self::VERSION_OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * What has to happen before dbDelta runs.
	 *
	 * @param int $installed Version currently installed, 0 on a fresh site.
	 * @return void
	 */
	private function before_schema( int $installed ): void {
		global $wpdb;

		/*
		 * A migration is the one place where changing the schema is the job, and
		 * the only interpolated value is a table name built from a constant.
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names come from Tables::name(), which is $wpdb->prefix plus a class constant, and these statements take no input.

		// Version 3 rekeys the customer table on the customer key rather than the
		// user id, because WooCommerce files every guest order under user 0 and a
		// table keyed on that merges every guest in the shop into one customer.
		// dbDelta cannot move a primary key, so the table is recreated. Nothing
		// has ever written to it — customer figures arrive with this version — so
		// there is nothing to carry across.
		if ( $installed > 0 && $installed < 3 ) {
			$customer = Tables::name( Tables::CUSTOMER );

			$wpdb->query( "DROP TABLE IF EXISTS {$customer}" );
		}
	}

	/**
	 * What has to happen once the tables have the right shape.
	 *
	 * @param int $installed Version that was installed before this run.
	 * @return void
	 */
	private function after_schema( int $installed ): void {
		global $wpdb;

		if ( 0 === $installed || $installed >= 3 ) {
			return;
		}

		$orders = Tables::name( Tables::ORDER_PROFIT );

		// Orders calculated before this version have no customer key. A
		// registered buyer's key can be rebuilt from their user id; a guest's
		// cannot, because it is a hash of an address this table never held. Each
		// such order therefore becomes its own customer until it is recalculated,
		// which understates loyalty rather than inventing it.
		$wpdb->query(
			"UPDATE {$orders} SET customer_key = CONCAT('u:', customer_id)
			 WHERE customer_key = '' AND customer_id > 0"
		);

		$wpdb->query(
			"UPDATE {$orders} SET customer_key = CONCAT('g:order-', order_id)
			 WHERE customer_key = '' AND customer_id = 0"
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Whether the installed schema is older than this build expects.
	 *
	 * @return bool
	 */
	public function needs_migration(): bool {
		return (int) get_option( self::VERSION_OPTION, 0 ) < self::SCHEMA_VERSION;
	}

	/**
	 * The CREATE TABLE statements for the current schema version.
	 *
	 * Written in the shape dbDelta() insists on: one field per line, two spaces
	 * before PRIMARY KEY, lowercase types, and KEY names always given.
	 *
	 * @return list<string>
	 */
	private function schema(): array {
		global $wpdb;

		$collate = $wpdb->get_charset_collate();

		$ledger         = Tables::name( Tables::LEDGER );
		$order_profit   = Tables::name( Tables::ORDER_PROFIT );
		$item_profit    = Tables::name( Tables::ITEM_PROFIT );
		$cost_history   = Tables::name( Tables::COST_HISTORY );
		$cost_rules     = Tables::name( Tables::COST_RULES );
		$daily_totals   = Tables::name( Tables::DAILY_TOTALS );
		$product_daily  = Tables::name( Tables::PRODUCT_DAILY );
		$category_daily = Tables::name( Tables::CATEGORY_DAILY );
		$customer       = Tables::name( Tables::CUSTOMER );
		$jobs           = Tables::name( Tables::JOBS );
		$audit_log      = Tables::name( Tables::AUDIT_LOG );
		$dirty_days     = Tables::name( Tables::DIRTY_DAYS );

		$money_columns = '
			gross_revenue_minor bigint NOT NULL DEFAULT 0,
			discount_total_minor bigint NOT NULL DEFAULT 0,
			refund_total_minor bigint NOT NULL DEFAULT 0,
			net_revenue_minor bigint NOT NULL DEFAULT 0,
			product_cost_minor bigint NOT NULL DEFAULT 0,
			packaging_cost_minor bigint NOT NULL DEFAULT 0,
			fulfillment_cost_minor bigint NOT NULL DEFAULT 0,
			shipping_revenue_minor bigint NOT NULL DEFAULT 0,
			shipping_cost_minor bigint NOT NULL DEFAULT 0,
			gateway_fee_minor bigint NOT NULL DEFAULT 0,
			marketplace_fee_minor bigint NOT NULL DEFAULT 0,
			affiliate_fee_minor bigint NOT NULL DEFAULT 0,
			advertising_cost_minor bigint NOT NULL DEFAULT 0,
			other_variable_cost_minor bigint NOT NULL DEFAULT 0,
			cogs_recovery_minor bigint NOT NULL DEFAULT 0,
			contribution_profit_minor bigint NOT NULL DEFAULT 0,';

		return array(
			"CREATE TABLE {$ledger} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				event_key char(40) NOT NULL,
				event_type varchar(32) NOT NULL,
				order_id bigint unsigned NOT NULL DEFAULT 0,
				order_item_id bigint unsigned NOT NULL DEFAULT 0,
				product_id bigint unsigned NOT NULL DEFAULT 0,
				variation_id bigint unsigned NOT NULL DEFAULT 0,
				customer_id bigint unsigned NOT NULL DEFAULT 0,
				channel varchar(64) DEFAULT NULL,
				campaign varchar(64) DEFAULT NULL,
				country char(2) DEFAULT NULL,
				currency char(3) NOT NULL,
				amount_minor bigint NOT NULL,
				exchange_rate decimal(24,12) NOT NULL DEFAULT 1,
				base_currency char(3) NOT NULL,
				base_amount_minor bigint NOT NULL,
				tax_amount_minor bigint NOT NULL DEFAULT 0,
				tax_included tinyint(1) NOT NULL DEFAULT 0,
				quantity decimal(14,4) NOT NULL DEFAULT 0,
				unit_amount_minor bigint DEFAULT NULL,
				event_at datetime NOT NULL,
				event_date_local date NOT NULL,
				source_type varchar(32) NOT NULL,
				source_reference varchar(191) DEFAULT NULL,
				reverses_id bigint unsigned DEFAULT NULL,
				calculation_version smallint unsigned NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL DEFAULT 0,
				metadata longtext DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uniq_event_key (event_key),
				KEY idx_order (order_id,event_type),
				KEY idx_product_date (product_id,event_date_local),
				KEY idx_date_type (event_date_local,event_type),
				KEY idx_customer (customer_id,event_date_local),
				KEY idx_reverses (reverses_id)
			) {$collate};",

			"CREATE TABLE {$order_profit} (
				order_id bigint unsigned NOT NULL,
				status varchar(20) NOT NULL DEFAULT '',
				currency char(3) NOT NULL,
				base_currency char(3) NOT NULL,{$money_columns}
				allocated_fixed_cost_minor bigint NOT NULL DEFAULT 0,
				allocated_profit_minor bigint NOT NULL DEFAULT 0,
				margin_bp int DEFAULT NULL,
				flags varchar(191) NOT NULL DEFAULT '',
				snapshot longtext DEFAULT NULL,
				snapshot_at datetime DEFAULT NULL,
				calculation_version smallint unsigned NOT NULL DEFAULT 1,
				order_date_local date NOT NULL,
				customer_id bigint unsigned NOT NULL DEFAULT 0,
				customer_key varchar(66) NOT NULL DEFAULT '',
				country char(2) DEFAULT NULL,
				payment_method varchar(64) DEFAULT NULL,
				shipping_method varchar(64) DEFAULT NULL,
				replacement_of_order_id bigint unsigned DEFAULT NULL,
				calculated_at datetime NOT NULL,
				PRIMARY KEY  (order_id),
				KEY idx_date (order_date_local),
				KEY idx_customer (customer_id),
				KEY idx_customer_key (customer_key,order_date_local),
				KEY idx_country_date (country,order_date_local),
				KEY idx_payment_date (payment_method,order_date_local),
				KEY idx_flags (flags(32)),
				KEY idx_replacement (replacement_of_order_id)
			) {$collate};",

			"CREATE TABLE {$item_profit} (
				order_item_id bigint unsigned NOT NULL,
				order_id bigint unsigned NOT NULL,
				product_id bigint unsigned NOT NULL DEFAULT 0,
				variation_id bigint unsigned NOT NULL DEFAULT 0,
				primary_category_id bigint unsigned NOT NULL DEFAULT 0,
				quantity decimal(14,4) NOT NULL DEFAULT 0,
				refunded_quantity decimal(14,4) NOT NULL DEFAULT 0,{$money_columns}
				unit_cost_minor bigint DEFAULT NULL,
				margin_bp int DEFAULT NULL,
				flags varchar(191) NOT NULL DEFAULT '',
				order_date_local date NOT NULL,
				PRIMARY KEY  (order_item_id),
				KEY idx_order (order_id),
				KEY idx_product_date (product_id,order_date_local),
				KEY idx_variation_date (variation_id,order_date_local),
				KEY idx_category_date (primary_category_id,order_date_local)
			) {$collate};",

			"CREATE TABLE {$cost_history} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				product_id bigint unsigned NOT NULL,
				variation_id bigint unsigned NOT NULL DEFAULT 0,
				cost_type varchar(20) NOT NULL,
				currency char(3) NOT NULL,
				cost_minor bigint NOT NULL,
				effective_from date NOT NULL,
				effective_to date DEFAULT NULL,
				source varchar(32) NOT NULL DEFAULT 'manual',
				created_at datetime NOT NULL,
				created_by bigint unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY uniq_interval (product_id,variation_id,cost_type,effective_from),
				KEY idx_lookup (product_id,variation_id,cost_type,effective_from,effective_to)
			) {$collate};",

			"CREATE TABLE {$cost_rules} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				rule_type varchar(24) NOT NULL,
				label varchar(191) NOT NULL DEFAULT '',
				percentage_bp int NOT NULL DEFAULT 0,
				fixed_minor bigint NOT NULL DEFAULT 0,
				currency char(3) NOT NULL,
				fee_base varchar(32) NOT NULL DEFAULT 'order_total',
				conditions longtext DEFAULT NULL,
				priority int NOT NULL DEFAULT 10,
				stackable tinyint(1) NOT NULL DEFAULT 0,
				enabled tinyint(1) NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY idx_active (enabled,rule_type,priority)
			) {$collate};",

			"CREATE TABLE {$daily_totals} (
				date_local date NOT NULL,{$money_columns}
				orders bigint unsigned NOT NULL DEFAULT 0,
				units decimal(14,4) NOT NULL DEFAULT 0,
				customers_new bigint unsigned NOT NULL DEFAULT 0,
				customers_returning bigint unsigned NOT NULL DEFAULT 0,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (date_local)
			) {$collate};",

			"CREATE TABLE {$product_daily} (
				date_local date NOT NULL,
				product_id bigint unsigned NOT NULL,
				variation_id bigint unsigned NOT NULL DEFAULT 0,{$money_columns}
				orders bigint unsigned NOT NULL DEFAULT 0,
				units decimal(14,4) NOT NULL DEFAULT 0,
				refunded_units decimal(14,4) NOT NULL DEFAULT 0,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (date_local,product_id,variation_id),
				KEY idx_product (product_id,date_local)
			) {$collate};",

			"CREATE TABLE {$category_daily} (
				date_local date NOT NULL,
				category_id bigint unsigned NOT NULL,{$money_columns}
				orders bigint unsigned NOT NULL DEFAULT 0,
				units decimal(14,4) NOT NULL DEFAULT 0,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (date_local,category_id)
			) {$collate};",

			"CREATE TABLE {$customer} (
				customer_key varchar(66) NOT NULL,
				customer_id bigint unsigned NOT NULL DEFAULT 0,
				orders bigint unsigned NOT NULL DEFAULT 0,
				first_order_date date DEFAULT NULL,
				last_order_date date DEFAULT NULL,
				cohort_month char(7) NOT NULL DEFAULT '',
				lifetime_revenue_minor bigint NOT NULL DEFAULT 0,
				lifetime_cost_minor bigint NOT NULL DEFAULT 0,
				lifetime_profit_minor bigint NOT NULL DEFAULT 0,
				refund_minor bigint NOT NULL DEFAULT 0,
				acquisition_cost_minor bigint NOT NULL DEFAULT 0,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (customer_key),
				KEY idx_profit (lifetime_profit_minor),
				KEY idx_cohort (cohort_month),
				KEY idx_customer_id (customer_id)
			) {$collate};",

			"CREATE TABLE {$jobs} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				job_type varchar(32) NOT NULL,
				status varchar(16) NOT NULL DEFAULT 'queued',
				cursor_position varchar(191) DEFAULT NULL,
				processed bigint unsigned NOT NULL DEFAULT 0,
				failed_count bigint unsigned NOT NULL DEFAULT 0,
				total bigint unsigned NOT NULL DEFAULT 0,
				args longtext DEFAULT NULL,
				last_error text DEFAULT NULL,
				started_at datetime DEFAULT NULL,
				updated_at datetime DEFAULT NULL,
				finished_at datetime DEFAULT NULL,
				created_by bigint unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY idx_status (status,job_type)
			) {$collate};",

			// Schema 2. One row per day whose figures have moved and whose
			// aggregates have not caught up. A table rather than an option
			// because INSERT IGNORE on a primary key is atomic: two orders
			// saved at the same moment cannot lose one another's mark, which a
			// read-modify-write on an option would.
			"CREATE TABLE {$dirty_days} (
				date_local date NOT NULL,
				marked_at datetime NOT NULL,
				PRIMARY KEY  (date_local)
			) {$collate};",

			"CREATE TABLE {$audit_log} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				object_type varchar(32) NOT NULL,
				object_id varchar(64) NOT NULL DEFAULT '',
				action varchar(24) NOT NULL,
				old_value longtext DEFAULT NULL,
				new_value longtext DEFAULT NULL,
				reason text DEFAULT NULL,
				user_id bigint unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY idx_object (object_type,object_id),
				KEY idx_date (created_at)
			) {$collate};",
		);
	}
}
