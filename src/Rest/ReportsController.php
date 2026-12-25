<?php
/**
 * The read API.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Rest;

use Oxysoft\OxyProfit\Domain\Period;
use Oxysoft\OxyProfit\Persistence\LedgerRepository;
use Oxysoft\OxyProfit\Persistence\OrderProfitRepository;
use Oxysoft\OxyProfit\Persistence\ReportRepository;
use Oxysoft\OxyProfit\Service\IntegrityChecker;
use Oxysoft\OxyProfit\Support\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Read-only routes over the figures the screens show.
 *
 * Every route carries a real `permission_callback`. `__return_true` is banned
 * here and the integration checks assert over the registered route list that no
 * route of this plugin uses it — a read route with no permission callback is how
 * a shop's margins end up in a search engine.
 *
 * Nothing here writes. Recalculation, imports and repairs are admin actions with
 * their own capabilities and their own nonces.
 *
 * See docs/security.md section 3.
 */
final class ReportsController {

	/**
	 * The namespace every route of this plugin lives under.
	 */
	public const NAMESPACE_V1 = 'oxyprofit/v1';

	/**
	 * Take what the routes read from.
	 *
	 * @param ReportRepository      $reports    Aggregate queries.
	 * @param OrderProfitRepository $orders     Stored order results.
	 * @param LedgerRepository      $ledger     The events behind them.
	 * @param IntegrityChecker      $integrity  The self-audit.
	 */
	public function __construct(
		private readonly ReportRepository $reports,
		private readonly OrderProfitRepository $orders,
		private readonly LedgerRepository $ledger,
		private readonly IntegrityChecker $integrity
	) {
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Declare every route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$period_args = array(
			'from' => array(
				'description'       => __( 'First day of the range, YYYY-MM-DD.', 'oxyprofit-for-woocommerce' ),
				'type'              => 'string',
				'required'          => false,
				'validate_callback' => array( $this, 'is_a_date' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'to'   => array(
				'description'       => __( 'Last day of the range, YYYY-MM-DD.', 'oxyprofit-for-woocommerce' ),
				'type'              => 'string',
				'required'          => false,
				'validate_callback' => array( $this, 'is_a_date' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
		);

		$limit_arg = array(
			'limit' => array(
				'description' => __( 'How many rows.', 'oxyprofit-for-woocommerce' ),
				'type'        => 'integer',
				'default'     => 20,
				'minimum'     => 1,
				'maximum'     => 100,
			),
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/summary',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'summary' ),
				'permission_callback' => array( $this, 'may_read_profit' ),
				'args'                => $period_args,
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/daily',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'daily' ),
				'permission_callback' => array( $this, 'may_read_profit' ),
				'args'                => $period_args,
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/products',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'products' ),
				'permission_callback' => array( $this, 'may_read_profit' ),
				'args'                => array_merge( $period_args, $limit_arg ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/orders/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'order' ),
				'permission_callback' => array( $this, 'may_read_profit' ),
				'args'                => array(
					'id' => array(
						'description'       => __( 'Order id.', 'oxyprofit-for-woocommerce' ),
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/integrity',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'integrity' ),
				'permission_callback' => array( $this, 'may_manage' ),
				'args'                => array(),
			)
		);
	}

	// ------------------------------------------------------------ permissions.

	/**
	 * Whether the caller may see profit figures at all.
	 *
	 * @return bool
	 */
	public function may_read_profit(): bool {
		return current_user_can( Capabilities::VIEW_PROFIT );
	}

	/**
	 * Whether the caller may look at the plugin's own health.
	 *
	 * @return bool
	 */
	public function may_manage(): bool {
		return current_user_can( Capabilities::MANAGE_SETTINGS );
	}

	/**
	 * Whether the caller may see what things cost.
	 *
	 * @return bool
	 */
	private function may_see_costs(): bool {
		return current_user_can( Capabilities::VIEW_COSTS ) || current_user_can( Capabilities::VIEW_COGS );
	}

	// ---------------------------------------------------------------- routes.

	/**
	 * Store-wide totals for a range.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function summary( WP_REST_Request $request ) {
		$period = $this->period( $request );

		if ( $period instanceof WP_Error ) {
			return $period;
		}

		$totals = $this->reports->totals( $period );

		if ( ! $this->may_see_costs() ) {
			$totals = $this->without_costs( $totals );
		}

		return new WP_REST_Response(
			array(
				'from'     => $period->from,
				'to'       => $period->to,
				'currency' => get_woocommerce_currency(),
				'totals'   => $totals,
				'flagged'  => $this->reports->flagged_orders( $period ),
			)
		);
	}

	/**
	 * Profit per day.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function daily( WP_REST_Request $request ) {
		$period = $this->period( $request );

		if ( $period instanceof WP_Error ) {
			return $period;
		}

		$series = array();

		foreach ( $this->reports->daily_profit( $period ) as $day => $minor ) {
			$series[] = array(
				'date'                      => $day,
				'contribution_profit_minor' => $minor,
			);
		}

		return new WP_REST_Response(
			array(
				'from'     => $period->from,
				'to'       => $period->to,
				'currency' => get_woocommerce_currency(),
				'series'   => $series,
			)
		);
	}

	/**
	 * Products ranked by profit.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function products( WP_REST_Request $request ) {
		$period = $this->period( $request );

		if ( $period instanceof WP_Error ) {
			return $period;
		}

		$costs = $this->may_see_costs();
		$rows  = array();

		foreach ( $this->reports->products( $period, (int) $request->get_param( 'limit' ) ) as $row ) {
			$id = (int) ( $row['variation_id'] > 0 ? $row['variation_id'] : $row['product_id'] );

			$entry = array(
				'product_id'                => (int) $row['product_id'],
				'variation_id'              => (int) $row['variation_id'],
				'name'                      => get_the_title( $id ),
				'units'                     => (float) $row['units'],
				'net_revenue_minor'         => (int) $row['revenue'],
				'contribution_profit_minor' => (int) $row['profit'],
			);

			if ( $costs ) {
				$entry['product_cost_minor'] = (int) $row['cost'];
			}

			$rows[] = $entry;
		}

		return new WP_REST_Response(
			array(
				'from'     => $period->from,
				'to'       => $period->to,
				'currency' => get_woocommerce_currency(),
				'products' => $rows,
			)
		);
	}

	/**
	 * One order, with the events behind it.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function order( WP_REST_Request $request ) {
		$order_id = (int) $request->get_param( 'id' );
		$row      = $this->orders->find( $order_id );

		if ( null === $row ) {
			return new WP_Error(
				'oxyprofit_order_not_calculated',
				__( 'That order has no profit figures.', 'oxyprofit-for-woocommerce' ),
				array( 'status' => 404 )
			);
		}

		// The snapshot holds the costs the order was calculated with, so it goes
		// out only to someone allowed to see costs.
		unset( $row['snapshot'] );

		if ( ! $this->may_see_costs() ) {
			$row = $this->without_costs( $row );
		}

		$events = array();

		foreach ( $this->ledger->for_order( $order_id ) as $event ) {
			$events[] = array(
				'type'         => $event['event_type'],
				'amount_minor' => (int) $event['base_amount_minor'],
				'date'         => (string) $event['event_date_local'],
				'item_id'      => (int) $event['order_item_id'],
			);
		}

		return new WP_REST_Response(
			array(
				'order'    => $row,
				'events'   => $events,
				'currency' => get_woocommerce_currency(),
			)
		);
	}

	/**
	 * Whether the figures still add up.
	 *
	 * @return WP_REST_Response
	 */
	public function integrity() {
		return new WP_REST_Response( $this->integrity->run()->to_array() );
	}

	// -------------------------------------------------------------- plumbing.

	/**
	 * The range asked for, defaulting to the last thirty days.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return Period|WP_Error
	 */
	private function period( WP_REST_Request $request ) {
		$today = current_time( 'Y-m-d' );

		$from = (string) ( $request->get_param( 'from' ) ?? '' );
		$to   = (string) ( $request->get_param( 'to' ) ?? '' );

		if ( '' === $from && '' === $to ) {
			return Period::last_days( 30, $today );
		}

		try {
			return new Period( '' === $from ? $to : $from, '' === $to ? $today : $to );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error(
				'oxyprofit_bad_range',
				__( 'That is not a date range.', 'oxyprofit-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}
	}

	/**
	 * Whether a parameter is a real calendar date.
	 *
	 * @param mixed $value Raw parameter.
	 * @return bool
	 */
	public function is_a_date( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) ) {
			return false;
		}

		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * Drop the fields that say what something cost.
	 *
	 * @param array<string, mixed> $row Row to clean.
	 * @return array<string, mixed>
	 */
	private function without_costs( array $row ): array {
		$hidden = array(
			'product_cost_minor',
			'packaging_cost_minor',
			'fulfillment_cost_minor',
			'shipping_cost_minor',
			'gateway_fee_minor',
			'marketplace_fee_minor',
			'affiliate_fee_minor',
			'advertising_cost_minor',
			'other_variable_cost_minor',
			'cogs_recovery_minor',
			'allocated_fixed_cost_minor',
		);

		foreach ( $hidden as $field ) {
			unset( $row[ $field ] );
		}

		return $row;
	}
}
