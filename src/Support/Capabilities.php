<?php
/**
 * The plugin's custom capabilities.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Support;

/**
 * Who may see what.
 *
 * Cost structure and margins are commercially sensitive: a shop manager who
 * needs to process orders does not necessarily get to see what the goods cost.
 * So the capabilities are separate from `manage_woocommerce`, and no screen
 * ever settles for a role check.
 *
 * See docs/security.md section 2.
 */
final class Capabilities {

	/**
	 * Raised whenever the capability set changes.
	 *
	 * Granting only on activation is not enough: an update that adds a
	 * capability never runs the activation hook again, so the new screen would
	 * be invisible to everyone until the plugin was manually reactivated.
	 */
	public const VERSION = 1;

	/**
	 * Option holding the granted version.
	 */
	public const VERSION_OPTION = 'oxyprofit_capabilities_version';

	public const VIEW_PROFIT         = 'oxyprofit_view_profit';
	public const VIEW_COGS           = 'oxyprofit_view_cogs';
	public const EDIT_COGS           = 'oxyprofit_edit_cogs';
	public const VIEW_COSTS          = 'oxyprofit_view_costs';
	public const EDIT_COSTS          = 'oxyprofit_edit_costs';
	public const VIEW_AD_COST        = 'oxyprofit_view_ad_cost';
	public const VIEW_COMPANY_PROFIT = 'oxyprofit_view_company_profit';
	public const USE_SIMULATOR       = 'oxyprofit_use_simulator';
	public const MANAGE_SETTINGS     = 'oxyprofit_manage_settings';
	public const EXPORT_DATA         = 'oxyprofit_export_data';

	/**
	 * Every capability the plugin defines.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array(
			self::VIEW_PROFIT,
			self::VIEW_COGS,
			self::EDIT_COGS,
			self::VIEW_COSTS,
			self::EDIT_COSTS,
			self::VIEW_AD_COST,
			self::VIEW_COMPANY_PROFIT,
			self::USE_SIMULATOR,
			self::MANAGE_SETTINGS,
			self::EXPORT_DATA,
		);
	}

	/**
	 * What a shop manager gets by default: looking, not changing.
	 *
	 * Deliberately conservative. Widening a role afterwards is a deliberate act;
	 * discovering that everyone could already see the margins is not.
	 *
	 * @return list<string>
	 */
	public static function shop_manager_defaults(): array {
		return array(
			self::VIEW_PROFIT,
			self::VIEW_COGS,
			self::VIEW_COSTS,
		);
	}

	/**
	 * Grant the capabilities if this build's set has not been granted yet.
	 *
	 * Idempotent and cheap: one autoloaded option read, and nothing else on
	 * every subsequent request.
	 *
	 * @return bool Whether anything was granted.
	 */
	public static function ensure_granted(): bool {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION ) {
			return false;
		}

		self::grant();
		update_option( self::VERSION_OPTION, self::VERSION, true );

		return true;
	}

	/**
	 * Grant the capabilities.
	 *
	 * @return void
	 */
	public static function grant(): void {
		$administrator = get_role( 'administrator' );

		if ( null !== $administrator ) {
			foreach ( self::all() as $capability ) {
				$administrator->add_cap( $capability );
			}
		}

		$shop_manager = get_role( 'shop_manager' );

		if ( null !== $shop_manager ) {
			foreach ( self::shop_manager_defaults() as $capability ) {
				$shop_manager->add_cap( $capability );
			}
		}
	}

	/**
	 * Remove the capabilities from every role.
	 *
	 * Called on uninstall. Deactivation leaves them alone: a plugin that is
	 * briefly disabled should not silently reshuffle who can see what.
	 *
	 * @return void
	 */
	public static function revoke(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( self::all() as $capability ) {
				$role->remove_cap( $capability );
			}
		}
	}
}
