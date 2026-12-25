<?php
/**
 * The health screen.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Admin;

use Oxysoft\OxyProfit\Domain\IntegrityReport;
use Oxysoft\OxyProfit\Persistence\Migrator;
use Oxysoft\OxyProfit\Rest\ReportsController;
use Oxysoft\OxyProfit\Service\AggregationService;
use Oxysoft\OxyProfit\Service\IntegrityChecker;
use Oxysoft\OxyProfit\Service\OrderCalculator;
use Oxysoft\OxyProfit\Support\Capabilities;
use Oxysoft\OxyProfit\Support\FeatureGate;

/**
 * Where the plugin says whether its own figures still add up.
 *
 * Every screen in this plugin asks to be believed. This one is where that claim
 * is testable: each invariant is checked against the real tables, and a failure
 * comes with the order numbers rather than a warning triangle.
 *
 * The two repairs offered here are the only ones a merchant should ever need:
 * calculate the orders that were never calculated, and rebuild the aggregates.
 * Both are ordinary work done deliberately, not surgery — nothing here edits a
 * figure by hand.
 */
final class Health {

	public const SLUG = 'oxyprofit-health';

	/**
	 * The admin-post actions.
	 */
	public const CALCULATE_ACTION = 'oxyprofit_calculate_missing';
	public const REBUILD_ACTION   = 'oxyprofit_queue_rebuild';

	/**
	 * How many orders one click will calculate.
	 *
	 * Small enough to finish inside a request on a slow host, and repeatable: the
	 * button says how many are left.
	 */
	private const BATCH = 25;

	/**
	 * Take what the screen reads and acts through.
	 *
	 * @param IntegrityChecker   $integrity   The self-audit.
	 * @param OrderCalculator    $calculator  Calculates an order.
	 * @param AggregationService $aggregation Rebuilds the aggregates.
	 */
	public function __construct(
		private readonly IntegrityChecker $integrity,
		private readonly OrderCalculator $calculator,
		private readonly AggregationService $aggregation
	) {
	}

	/**
	 * Register the screen and its actions.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_' . self::CALCULATE_ACTION, array( $this, 'handle_calculate' ) );
		add_action( 'admin_post_' . self::REBUILD_ACTION, array( $this, 'handle_rebuild' ) );
	}

	/**
	 * Add the entry under the plugin's menu.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		add_submenu_page(
			Dashboard::SLUG,
			__( 'Health', 'oxyprofit-for-woocommerce' ),
			__( 'Health', 'oxyprofit-for-woocommerce' ),
			Capabilities::MANAGE_SETTINGS,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Draw the page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to see this.', 'oxyprofit-for-woocommerce' ) );
		}

		$report = $this->integrity->run();

		echo '<div class="wrap oxyprofit-dash">';
		printf( '<h1>%s</h1>', esc_html__( 'Health', 'oxyprofit-for-woocommerce' ) );

		$this->notices();
		$this->verdict( $report );
		$this->checks( $report );
		$this->repairs( $report );
		$this->environment();

		echo '</div>';
	}

	/**
	 * The one-line answer.
	 *
	 * @param IntegrityReport $report The report.
	 * @return void
	 */
	private function verdict( IntegrityReport $report ): void {
		if ( $report->is_clean() ) {
			printf(
				'<div class="notice notice-success inline"><p>%s</p></div>',
				esc_html__( 'Every check passed. The figures agree with the events behind them.', 'oxyprofit-for-woocommerce' )
			);

			return;
		}

		if ( $report->is_healthy() ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html__(
					'Nothing disagrees. There are things worth knowing about below, but no figure contradicts another.',
					'oxyprofit-for-woocommerce'
				)
			);

			return;
		}

		printf(
			'<div class="notice notice-error inline"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of rows. */
					_n(
						'%s row does not agree with the events behind it. The figures on the other screens are not to be trusted until this is fixed.',
						'%s rows do not agree with the events behind them. The figures on the other screens are not to be trusted until this is fixed.',
						$report->affected(),
						'oxyprofit-for-woocommerce'
					),
					number_format_i18n( $report->affected() )
				)
			)
		);
	}

	/**
	 * Every check, with what it found.
	 *
	 * @param IntegrityReport $report The report.
	 * @return void
	 */
	private function checks( IntegrityReport $report ): void {
		$labels = array(
			'orders_against_events'            => __( 'Orders match their events', 'oxyprofit-for-woocommerce' ),
			'items_against_orders'             => __( 'Lines add up to their order', 'oxyprofit-for-woocommerce' ),
			'days_against_events'              => __( 'Daily totals match their events', 'oxyprofit-for-woocommerce' ),
			'customers_against_orders'         => __( 'Customers match their orders', 'oxyprofit-for-woocommerce' ),
			'sales_never_calculated'           => __( 'Sales that were never calculated', 'oxyprofit-for-woocommerce' ),
			'days_waiting_to_be_rebuilt'       => __( 'Days waiting to be rebuilt', 'oxyprofit-for-woocommerce' ),
			'orders_with_a_flag'               => __( 'Orders with a missing cost', 'oxyprofit-for-woocommerce' ),
			'orders_from_an_older_calculation' => __( 'Orders from an older calculation', 'oxyprofit-for-woocommerce' ),
		);

		echo '<table class="widefat striped oxyprofit-report"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Check', 'oxyprofit-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Result', 'oxyprofit-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'Where to look', 'oxyprofit-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

		foreach ( $report->checks() as $check ) {
			$name    = (string) $check['name'];
			$passed  = (bool) $check['passed'];
			$caveat  = IntegrityReport::CAVEAT === $check['severity'];
			$outcome = $passed
				? '<span class="oxyprofit-positive">' . esc_html__( 'passed', 'oxyprofit-for-woocommerce' ) . '</span>'
				: sprintf(
					'<span class="%s">%s</span>',
					$caveat ? 'oxyprofit-tag' : 'oxyprofit-negative',
					esc_html(
						sprintf(
							/* translators: %s: number of rows. */
							_n( '%s row', '%s rows', (int) $check['affected'], 'oxyprofit-for-woocommerce' ),
							number_format_i18n( (int) $check['affected'] )
						)
					)
				);

			printf(
				'<tr><td><strong>%1$s</strong><br /><span class="description">%2$s</span></td>'
				. '<td>%3$s</td><td><code>%4$s</code></td></tr>',
				esc_html( $labels[ $name ] ?? $name ),
				esc_html( (string) $check['detail'] ),
				wp_kses_post( $outcome ),
				esc_html( implode( ', ', array_map( 'strval', (array) $check['sample'] ) ) )
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * The two things a merchant can do about it.
	 *
	 * @param IntegrityReport $report The report.
	 * @return void
	 */
	private function repairs( IntegrityReport $report ): void {
		$uncalculated = 0;
		$days         = 0;

		foreach ( $report->checks() as $check ) {
			if ( 'sales_never_calculated' === $check['name'] ) {
				$uncalculated = (int) $check['affected'];
			}

			if ( 'days_against_events' === $check['name'] ) {
				$days = (int) $check['affected'];
			}
		}

		echo '<div class="oxyprofit-panel"><h2>';
		esc_html_e( 'Putting it right', 'oxyprofit-for-woocommerce' );
		echo '</h2>';

		printf(
			'<p>%s</p>',
			esc_html__(
				'Both of these are ordinary work done on purpose: they recalculate from the orders and the events, and neither edits a figure by hand.',
				'oxyprofit-for-woocommerce'
			)
		);

		$this->action_form(
			self::CALCULATE_ACTION,
			sprintf(
				/* translators: %s: number of orders. */
				__( 'Calculate the next %s orders', 'oxyprofit-for-woocommerce' ),
				number_format_i18n( min( self::BATCH, max( 1, $uncalculated ) ) )
			),
			0 === $uncalculated
				? __( 'Nothing is waiting.', 'oxyprofit-for-woocommerce' )
				: sprintf(
					/* translators: %s: number of orders. */
					_n( '%s sale has never been through the engine.', '%s sales have never been through the engine.', $uncalculated, 'oxyprofit-for-woocommerce' ),
					number_format_i18n( $uncalculated )
				),
			0 === $uncalculated
		);

		$this->action_form(
			self::REBUILD_ACTION,
			__( 'Queue a full rebuild of the totals', 'oxyprofit-for-woocommerce' ),
			$days > 0
				? __( 'Some daily totals disagree with their events. A rebuild recomputes them from the ledger.', 'oxyprofit-for-woocommerce' )
				: __( 'Recomputes every day from the ledger. Safe at any time; it runs in the background.', 'oxyprofit-for-woocommerce' ),
			false
		);

		echo '</div>';
	}

	/**
	 * One button with an explanation.
	 *
	 * @param string $action   Admin-post action.
	 * @param string $label    Button label.
	 * @param string $comment  What it will do.
	 * @param bool   $disabled Whether there is nothing to do.
	 * @return void
	 */
	private function action_form( string $action, string $label, string $comment, bool $disabled ): void {
		printf( '<form method="post" action="%s" class="oxyprofit-save">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( $action, '_oxyprofit_nonce' );

		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $action ) );
		printf(
			'<button type="submit" class="button"%s>%s</button>',
			$disabled ? ' disabled="disabled"' : '',
			esc_html( $label )
		);
		printf( '<span class="description">%s</span>', esc_html( $comment ) );

		echo '</form>';
	}

	/**
	 * What the plugin is running on.
	 *
	 * @return void
	 */
	private function environment(): void {
		$scheduler = function_exists( 'as_has_scheduled_action' )
			? __( 'available', 'oxyprofit-for-woocommerce' )
			: __( 'missing — background work falls back to WP-Cron', 'oxyprofit-for-woocommerce' );

		$rows = array(
			__( 'Plugin version', 'oxyprofit-for-woocommerce' ) => \Oxysoft\OxyProfit\VERSION,
			__( 'Edition', 'oxyprofit-for-woocommerce' ) => FeatureGate::edition(),
			__( 'Database schema', 'oxyprofit-for-woocommerce' ) => (string) get_option( Migrator::VERSION_OPTION, '0' ),
			__( 'Capability set', 'oxyprofit-for-woocommerce' ) => (string) get_option( Capabilities::VERSION_OPTION, '0' ),
			__( 'REST namespace', 'oxyprofit-for-woocommerce' ) => ReportsController::NAMESPACE_V1,
			__( 'Reporting currency', 'oxyprofit-for-woocommerce' ) => get_woocommerce_currency(),
			__( 'Site timezone', 'oxyprofit-for-woocommerce' ) => wp_timezone_string(),
			__( 'Action Scheduler', 'oxyprofit-for-woocommerce' ) => $scheduler,
		);

		echo '<div class="oxyprofit-panel"><h2>';
		esc_html_e( 'Environment', 'oxyprofit-for-woocommerce' );
		echo '</h2><table class="widefat striped oxyprofit-report"><tbody>';

		foreach ( $rows as $label => $value ) {
			printf( '<tr><td>%s</td><td><code>%s</code></td></tr>', esc_html( (string) $label ), esc_html( (string) $value ) );
		}

		echo '</tbody></table></div>';
	}

	// --------------------------------------------------------------- handlers.

	/**
	 * Calculate a batch of orders that were never calculated.
	 *
	 * @return void
	 */
	public function handle_calculate(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'oxyprofit-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::CALCULATE_ACTION, '_oxyprofit_nonce' );

		$done = 0;

		foreach ( $this->integrity->uncalculated_order_ids( self::BATCH ) as $order_id ) {
			if ( null !== $this->calculator->calculate( $order_id ) ) {
				++$done;
			}
		}

		$this->back( array( 'calculated' => $done ) );
	}

	/**
	 * Queue every day with events for a rebuild.
	 *
	 * @return void
	 */
	public function handle_rebuild(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'oxyprofit-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::REBUILD_ACTION, '_oxyprofit_nonce' );

		$queued = $this->aggregation->queue_full_rebuild();

		$this->back( array( 'queued' => $queued ) );
	}

	/**
	 * Say what happened.
	 *
	 * @return void
	 */
	private function notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reading back a redirect's own arguments.
		$calculated = isset( $_GET['calculated'] ) ? absint( wp_unslash( $_GET['calculated'] ) ) : -1;
		$queued     = isset( $_GET['queued'] ) ? absint( wp_unslash( $_GET['queued'] ) ) : -1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $calculated >= 0 ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: number of orders. */
						_n( '%s order calculated.', '%s orders calculated.', $calculated, 'oxyprofit-for-woocommerce' ),
						number_format_i18n( $calculated )
					)
				)
			);
		}

		if ( $queued >= 0 ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: number of days. */
						_n(
							'%s day queued. The totals are rebuilt in the background.',
							'%s days queued. The totals are rebuilt in the background.',
							$queued,
							'oxyprofit-for-woocommerce'
						),
						number_format_i18n( $queued )
					)
				)
			);
		}
	}

	/**
	 * Back to the screen.
	 *
	 * @param array<string, int> $args Query arguments to carry.
	 * @return never
	 */
	private function back( array $args ): never {
		wp_safe_redirect(
			add_query_arg(
				array_merge( array( 'page' => self::SLUG ), $args ),
				admin_url( 'admin.php' )
			)
		);

		exit;
	}
}
