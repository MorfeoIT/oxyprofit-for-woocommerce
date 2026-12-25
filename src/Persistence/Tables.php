<?php
/**
 * The plugin's table names.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Persistence;

/**
 * One place that knows what the tables are called.
 *
 * Table names cannot be bound as SQL placeholders, so every query interpolates
 * them. Routing them all through these constants means the interpolated value
 * can never come from a request.
 */
final class Tables {

	public const LEDGER         = 'oxyprofit_profit_ledger';
	public const ORDER_PROFIT   = 'oxyprofit_order_profit';
	public const ITEM_PROFIT    = 'oxyprofit_order_item_profit';
	public const COST_HISTORY   = 'oxyprofit_cost_history';
	public const COST_RULES     = 'oxyprofit_cost_rules';
	public const DAILY_TOTALS   = 'oxyprofit_daily_totals';
	public const PRODUCT_DAILY  = 'oxyprofit_product_profit_daily';
	public const CATEGORY_DAILY = 'oxyprofit_category_profit_daily';
	public const CUSTOMER       = 'oxyprofit_customer_profit';
	public const JOBS           = 'oxyprofit_jobs';
	public const AUDIT_LOG      = 'oxyprofit_audit_log';
	public const DIRTY_DAYS     = 'oxyprofit_dirty_days';

	/**
	 * Fully qualified table name for the current site.
	 *
	 * @param string $table One of this class's constants.
	 * @return string
	 */
	public static function name( string $table ): string {
		global $wpdb;

		return $wpdb->prefix . $table;
	}

	/**
	 * Every table the plugin owns.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array(
			self::LEDGER,
			self::ORDER_PROFIT,
			self::ITEM_PROFIT,
			self::COST_HISTORY,
			self::COST_RULES,
			self::DAILY_TOTALS,
			self::PRODUCT_DAILY,
			self::CATEGORY_DAILY,
			self::CUSTOMER,
			self::JOBS,
			self::AUDIT_LOG,
			self::DIRTY_DAYS,
		);
	}
}
