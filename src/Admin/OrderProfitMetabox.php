<?php
/**
 * The profit breakdown on the order screen.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Admin;

use Oxysoft\OxyProfit\Domain\Flag;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Persistence\LedgerRepository;
use Oxysoft\OxyProfit\Persistence\OrderProfitRepository;
use Oxysoft\OxyProfit\Support\Capabilities;
use Oxysoft\OxyProfit\Support\Settings;
use WC_Order;

/**
 * The first place a merchant meets the plugin: what this order actually earned.
 *
 * It reads the stored row rather than recalculating, so opening an order screen
 * costs three queries and never changes anything. The figures are the ones the
 * reports use — if they disagree, that is a bug worth seeing here.
 */
final class OrderProfitMetabox {

	/**
	 * Take the repositories the panel reads from.
	 *
	 * @param OrderProfitRepository $profits Stored order totals.
	 * @param LedgerRepository      $ledger  The events behind them.
	 */
	public function __construct(
		private readonly OrderProfitRepository $profits,
		private readonly LedgerRepository $ledger
	) {
	}

	/**
	 * Register the panel on both the legacy and the HPOS order screens.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ), 30, 2 );
	}

	/**
	 * Add the panel, if the current user may see profit at all.
	 *
	 * @param string $screen_id Screen the meta boxes are being added to.
	 * @param mixed  $context   Post or order object, unused.
	 * @return void
	 */
	public function add( $screen_id, $context = null ): void {
		unset( $context );

		if ( ! current_user_can( Capabilities::VIEW_PROFIT ) ) {
			return;
		}

		$order_screens = array( 'shop_order', 'woocommerce_page_wc-orders' );

		if ( ! in_array( (string) $screen_id, $order_screens, true ) ) {
			return;
		}

		add_meta_box(
			'oxyprofit-order-profit',
			__( 'Profit breakdown', 'oxyprofit-for-woocommerce' ),
			array( $this, 'render' ),
			$screen_id,
			'side',
			'default'
		);
	}

	/**
	 * Render the breakdown.
	 *
	 * @param mixed $post_or_order The order, or the post standing in for it.
	 * @return void
	 */
	public function render( $post_or_order ): void {
		if ( ! current_user_can( Capabilities::VIEW_PROFIT ) ) {
			return;
		}

		$order = $post_or_order instanceof WC_Order
			? $post_or_order
			: wc_get_order( is_object( $post_or_order ) && isset( $post_or_order->ID ) ? (int) $post_or_order->ID : 0 );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$row = $this->profits->find( $order->get_id() );

		if ( null === $row ) {
			printf(
				'<p>%s</p>',
				esc_html__(
					'Not calculated yet. Profit is worked out when the order reaches a status that counts as a sale.',
					'oxyprofit-for-woocommerce'
				)
			);

			return;
		}

		$currency  = (string) $row['base_currency'];
		$show_cost = current_user_can( Capabilities::VIEW_COSTS ) || current_user_can( Capabilities::VIEW_COGS );

		echo '<table class="widefat striped" style="border:0">';

		$this->line( __( 'Net revenue', 'oxyprofit-for-woocommerce' ), (int) $row['net_revenue_minor'], $currency );

		if ( $show_cost ) {
			foreach ( $this->cost_lines() as $column => $label ) {
				$amount = (int) $row[ $column ];

				if ( 0 === $amount ) {
					continue;
				}

				$this->line( $label, -$amount, $currency );
			}
		} else {
			$this->line(
				__( 'Costs', 'oxyprofit-for-woocommerce' ),
				-( (int) $row['net_revenue_minor'] - (int) $row['contribution_profit_minor'] ),
				$currency
			);
		}

		$this->line(
			__( 'Contribution profit', 'oxyprofit-for-woocommerce' ),
			(int) $row['contribution_profit_minor'],
			$currency,
			true
		);

		echo '</table>';

		$this->margin( $row['margin_bp'] );
		$this->flags( (string) $row['flags'] );
		$this->debug( $order->get_id(), $currency );
	}

	/**
	 * The cost columns, in the order they belong in the waterfall.
	 *
	 * @return array<string, string>
	 */
	private function cost_lines(): array {
		return array(
			'product_cost_minor'        => __( 'Cost of goods', 'oxyprofit-for-woocommerce' ),
			'packaging_cost_minor'      => __( 'Packaging', 'oxyprofit-for-woocommerce' ),
			'fulfillment_cost_minor'    => __( 'Fulfillment', 'oxyprofit-for-woocommerce' ),
			'shipping_cost_minor'       => __( 'Shipping', 'oxyprofit-for-woocommerce' ),
			'gateway_fee_minor'         => __( 'Payment fee', 'oxyprofit-for-woocommerce' ),
			'marketplace_fee_minor'     => __( 'Marketplace fee', 'oxyprofit-for-woocommerce' ),
			'affiliate_fee_minor'       => __( 'Affiliate fee', 'oxyprofit-for-woocommerce' ),
			'advertising_cost_minor'    => __( 'Advertising', 'oxyprofit-for-woocommerce' ),
			'other_variable_cost_minor' => __( 'Other costs', 'oxyprofit-for-woocommerce' ),
		);
	}

	/**
	 * One row of the breakdown.
	 *
	 * @param string $label    What it is.
	 * @param int    $minor    Signed amount in minor units.
	 * @param string $currency Reporting currency.
	 * @param bool   $total    Whether to render it as the total.
	 * @return void
	 */
	private function line( string $label, int $minor, string $currency, bool $total = false ): void {
		$weight = $total ? 'font-weight:600;border-top:1px solid #c3c4c7;' : '';

		printf(
			'<tr><td style="%1$s">%2$s</td><td style="%1$stext-align:right">%3$s</td></tr>',
			esc_attr( $weight ),
			esc_html( $label ),
			wp_kses_post( $this->format( $minor, $currency ) )
		);
	}

	/**
	 * Format an amount for display.
	 *
	 * This is the one place a float appears, and only to hand WooCommerce a
	 * number to render. Nothing calculated ever passes through it.
	 *
	 * @param int    $minor    Signed amount in minor units.
	 * @param string $currency Reporting currency.
	 * @return string
	 */
	private function format( int $minor, string $currency ): string {
		$money = Money::from_minor( $minor, $currency );

		return wc_price( (float) $money->to_decimal_string(), array( 'currency' => $currency ) );
	}

	/**
	 * The margin, or an explicit dash when it is not defined.
	 *
	 * @param mixed $margin_bp Stored basis points, or null.
	 * @return void
	 */
	private function margin( $margin_bp ): void {
		if ( null === $margin_bp ) {
			printf(
				'<p><strong>%s</strong> %s</p>',
				esc_html__( 'Margin', 'oxyprofit-for-woocommerce' ),
				esc_html__( '— not defined, because there is no net revenue to measure against.', 'oxyprofit-for-woocommerce' )
			);

			return;
		}

		printf(
			'<p><strong>%s</strong> %s</p>',
			esc_html__( 'Margin', 'oxyprofit-for-woocommerce' ),
			esc_html( number_format_i18n( (int) $margin_bp / 100, 2 ) . '%' )
		);
	}

	/**
	 * Say plainly when a figure should not be trusted.
	 *
	 * @param string $stored Stored flag list.
	 * @return void
	 */
	private function flags( string $stored ): void {
		$messages = array(
			Flag::MISSING_COST->value     => __( 'A product had no cost recorded, so this profit is an upper bound.', 'oxyprofit-for-woocommerce' ),
			Flag::NEGATIVE_REVENUE->value => __( 'Refunds exceed revenue on this order.', 'oxyprofit-for-woocommerce' ),
			Flag::REPLACEMENT->value      => __( 'This is a replacement; its costs belong to the original sale.', 'oxyprofit-for-woocommerce' ),
			Flag::MISSING_RATE->value     => __( 'No exchange rate was available, so the reporting figures are at parity.', 'oxyprofit-for-woocommerce' ),
		);

		foreach ( Flag::from_string( $stored ) as $flag ) {
			printf(
				'<p class="notice notice-warning" style="padding:6px 10px;margin:6px 0">%s</p>',
				esc_html( $messages[ $flag->value ] ?? $flag->value )
			);
		}
	}

	/**
	 * The events behind the figures, for whoever has to support this.
	 *
	 * @param int    $order_id Order being shown.
	 * @param string $currency Reporting currency.
	 * @return void
	 */
	private function debug( int $order_id, string $currency ): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) || true !== Settings::get( 'debug_mode' ) ) {
			return;
		}

		$events = $this->ledger->for_order( $order_id );

		if ( array() === $events ) {
			return;
		}

		echo '<details style="margin-top:8px"><summary>';
		esc_html_e( 'Ledger events', 'oxyprofit-for-woocommerce' );
		echo '</summary><table class="widefat" style="border:0">';

		foreach ( $events as $event ) {
			printf(
				'<tr><td>%s</td><td style="text-align:right">%s</td></tr>',
				esc_html( (string) $event['event_type'] ),
				wp_kses_post( $this->format( (int) $event['base_amount_minor'], $currency ) )
			);
		}

		echo '</table></details>';
	}
}
