<?php
/**
 * Background aggregation.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Integration;

use Oxysoft\OxyProfit\Service\AggregationService;

/**
 * Runs the aggregation on WooCommerce's Action Scheduler.
 *
 * Not on WP-Cron: a store that recomputes figures needs the work to survive a
 * quiet hour with no visitors, and to be visible when it fails. Action
 * Scheduler is already present with WooCommerce, keeps a log, and retries.
 *
 * See docs/architecture.md section 9.
 */
final class Scheduler {

	/**
	 * The recurring action's hook.
	 */
	public const HOOK = 'oxyprofit_aggregate_pending';

	/**
	 * How often it runs.
	 */
	public const INTERVAL = 300;

	/**
	 * Group shown in WooCommerce's scheduled actions screen.
	 */
	public const GROUP = 'oxyprofit';

	/**
	 * Take the service that does the work.
	 *
	 * @param AggregationService $aggregation Rebuilds the days that moved.
	 */
	public function __construct( private readonly AggregationService $aggregation ) {
	}

	/**
	 * Register the hook and make sure the recurring action exists.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ), 20 );

		// And once more while somebody is looking at the plugin's own screens.
		//
		// The totals are read from daily aggregates, and the aggregates are
		// rebuilt in the background: on a site where nothing runs them the
		// dashboard stays empty for ever, with the figures sitting right there
		// in the database. It happens more often than it should — a host with
		// no system cron and DISABLE_WP_CRON set, a staging site nobody visits
		// — and from the merchant's chair it does not look like a scheduling
		// problem. It looks like a plugin that does not work.
		//
		// One batch per page load, the same size the scheduled run uses. It is
		// bounded, it converges, and it costs nothing once there is no backlog.
		add_action( 'load-toplevel_page_' . \Oxysoft\OxyProfit\Admin\Dashboard::SLUG, array( $this, 'catch_up' ) );
		add_action( 'admin_notices', array( $this, 'notice_if_behind' ) );
	}

	/**
	 * Rebuild a batch of days while an admin screen is loading.
	 *
	 * @return void
	 */
	public function catch_up(): void {
		if ( $this->aggregation->pending() < 1 ) {
			return;
		}

		$this->aggregation->run();
	}

	/**
	 * Say so when there is a backlog and nothing is going to clear it.
	 *
	 * Only where it matters — on the plugin's own screens — and only when the
	 * backlog is real. A warning that is always there is furniture.
	 *
	 * @return void
	 */
	public function notice_if_behind(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( null === $screen || ! str_contains( (string) $screen->id, 'oxyprofit' ) ) {
			return;
		}

		$pending = $this->aggregation->pending();

		if ( $pending < 1 ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of days still to rebuild. */
					_n(
						'%d day of figures is still being rebuilt in the background. Reload this page in a moment; nothing is lost, and the totals below will include it once it is done.',
						'%d days of figures are still being rebuilt in the background. Reload this page in a moment; nothing is lost, and the totals below will include them once it is done.',
						$pending,
						'oxyprofit-for-woocommerce'
					),
					$pending
				)
			)
		);
	}

	/**
	 * Schedule the recurring action once.
	 *
	 * @return void
	 */
	public function ensure_scheduled(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		if ( as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			return;
		}

		as_schedule_recurring_action( time() + 60, self::INTERVAL, self::HOOK, array(), self::GROUP );
	}

	/**
	 * Rebuild the days waiting, then queue another run if any are left.
	 *
	 * Chaining rather than relying on the next tick means a store catching up
	 * after an import finishes in minutes instead of hours.
	 *
	 * @return void
	 */
	public function run(): void {
		$done = $this->aggregation->run();

		if ( array() === $done ) {
			return;
		}

		if ( $this->aggregation->pending() > 0 && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 10, self::HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Stop the recurring action. Called when the plugin is deactivated.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
	}
}
