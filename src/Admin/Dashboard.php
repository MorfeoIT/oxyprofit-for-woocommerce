<?php
/**
 * The dashboard.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Admin;

use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\Period;
use Oxysoft\OxyProfit\Persistence\ReportRepository;
use Oxysoft\OxyProfit\Support\Capabilities;

use function Oxysoft\OxyProfit\plugin_url;

use const Oxysoft\OxyProfit\VERSION;

/**
 * Three questions, in this order: how much did I earn, why, what needs looking
 * at.
 *
 * No chart library, no framework, no build step. The page is HTML with one
 * inline SVG, which is what a screen of numbers needs and all it needs.
 *
 * See docs/architecture.md section 11.
 */
final class Dashboard {

	public const SLUG = 'oxyprofit';

	/**
	 * Take the repository the page reads from.
	 *
	 * @param ReportRepository $reports Aggregate queries.
	 */
	public function __construct( private readonly ReportRepository $reports ) {
	}

	/**
	 * Register the menu.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Load the stylesheet on this plugin's screens and nowhere else.
	 *
	 * @param string $hook Current admin screen.
	 * @return void
	 */
	public function enqueue( $hook ): void {
		if ( ! is_string( $hook ) || false === strpos( $hook, self::SLUG ) ) {
			return;
		}

		wp_enqueue_style(
			'oxyprofit-admin',
			plugin_url() . 'assets/css/admin.css',
			array(),
			VERSION
		);
	}

	/**
	 * Add the top-level menu entry.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		add_menu_page(
			__( 'OxyProfit', 'oxyprofit-for-woocommerce' ),
			__( 'OxyProfit', 'oxyprofit-for-woocommerce' ),
			Capabilities::VIEW_PROFIT,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-chart-area',
			56
		);
	}

	/**
	 * Draw the page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_PROFIT ) ) {
			wp_die( esc_html__( 'You are not allowed to see profit figures.', 'oxyprofit-for-woocommerce' ) );
		}

		$period   = RangePicker::selected();
		$previous = $period->previous();

		$totals   = $this->reports->totals( $period );
		$before   = $this->reports->totals( $previous );
		$currency = get_woocommerce_currency();
		$has_data = $this->reports->has_any_data();

		echo '<div class="wrap oxyprofit-dash">';
		printf( '<h1>%s</h1>', esc_html__( 'Profit', 'oxyprofit-for-woocommerce' ) );

		RangePicker::render( self::SLUG, $period );

		if ( ! $has_data ) {
			printf(
				'<div class="notice notice-info"><p>%s</p></div></div>',
				esc_html__(
					'Nothing has been calculated yet. Figures appear once orders reach a status that counts as a sale.',
					'oxyprofit-for-woocommerce'
				)
			);

			return;
		}

		$this->kpis( $totals, $before, $currency );
		$this->chart( $period );
		$this->waterfall( $totals, $currency );
		$this->products( $period, $currency );
		$this->caveats( $period );

		echo '</div>';
	}

	/**
	 * The four numbers that answer "how much did I earn".
	 *
	 * @param array<string, int|float> $totals   This period.
	 * @param array<string, int|float> $before   The period before.
	 * @param string                   $currency Reporting currency.
	 * @return void
	 */
	private function kpis( array $totals, array $before, string $currency ): void {
		$profit  = (int) $totals['contribution_profit_minor'];
		$revenue = (int) $totals['net_revenue_minor'];

		$cards = array(
			array(
				'label' => __( 'Contribution profit', 'oxyprofit-for-woocommerce' ),
				'value' => $this->money( $profit, $currency ),
				'delta' => $this->delta( $profit, (int) $before['contribution_profit_minor'] ),
				'big'   => true,
			),
			array(
				'label' => __( 'Margin', 'oxyprofit-for-woocommerce' ),
				'value' => $this->margin( $profit, $revenue ),
				'delta' => '',
			),
			array(
				'label' => __( 'Net revenue', 'oxyprofit-for-woocommerce' ),
				'value' => $this->money( $revenue, $currency ),
				'delta' => $this->delta( $revenue, (int) $before['net_revenue_minor'] ),
			),
			array(
				'label' => __( 'Orders', 'oxyprofit-for-woocommerce' ),
				'value' => number_format_i18n( (int) $totals['orders'] ),
				'delta' => $this->delta( (int) $totals['orders'], (int) $before['orders'] ),
			),
		);

		echo '<div class="oxyprofit-kpis">';

		foreach ( $cards as $card ) {
			printf(
				'<div class="oxyprofit-card%1$s"><span class="oxyprofit-label">%2$s</span>'
				. '<span class="oxyprofit-value">%3$s</span><span class="oxyprofit-delta">%4$s</span></div>',
				empty( $card['big'] ) ? '' : ' is-primary',
				esc_html( (string) $card['label'] ),
				wp_kses_post( (string) $card['value'] ),
				wp_kses_post( (string) $card['delta'] )
			);
		}

		echo '</div>';
	}

	/**
	 * Profit per day, as bars.
	 *
	 * Inline SVG rather than a chart library: the page must work with no
	 * network, and a plugin about financial data has no business loading a
	 * script from somewhere else.
	 *
	 * @param Period $period Range to draw.
	 * @return void
	 */
	private function chart( Period $period ): void {
		$series = $this->reports->daily_profit( $period );

		if ( array() === $series ) {
			return;
		}

		$peak = max( array_map( 'abs', $series ) );

		if ( 0 === $peak ) {
			return;
		}

		$count = count( $series );
		$width = 1000;
		$step  = $width / max( 1, $count );
		$mid   = 90;

		echo '<div class="oxyprofit-panel"><h2>';
		esc_html_e( 'Profit per day', 'oxyprofit-for-woocommerce' );
		echo '</h2>';

		printf(
			'<svg viewBox="0 0 %d 180" preserveAspectRatio="none" role="img" aria-label="%s" class="oxyprofit-chart">',
			(int) $width,
			esc_attr__( 'Daily contribution profit', 'oxyprofit-for-woocommerce' )
		);

		$index = 0;

		foreach ( $series as $day => $value ) {
			$height = (int) round( abs( $value ) / $peak * 80 );
			$y      = $value >= 0 ? $mid - $height : $mid;

			// Every value here is a number this method computed; they go through
			// esc_attr anyway, because an SVG attribute is output like any other
			// and a rule with exceptions stops being a rule.
			printf(
				'<rect x="%1$s" y="%2$s" width="%3$s" height="%4$s" fill="%5$s"><title>%6$s</title></rect>',
				esc_attr( number_format( $index * $step, 2, '.', '' ) ),
				esc_attr( (string) (int) $y ),
				esc_attr( number_format( max( 1.0, $step - 1.5 ), 2, '.', '' ) ),
				esc_attr( (string) max( 1, $height ) ),
				esc_attr( $value < 0 ? '#b32d2e' : '#0077FD' ),
				esc_attr( $day . ': ' . $this->plain_money( $value ) )
			);

			++$index;
		}

		printf( '<line x1="0" y1="%1$d" x2="%2$d" y2="%1$d" stroke="#c3c4c7" stroke-width="1" />', (int) $mid, (int) $width );

		echo '</svg></div>';
	}

	/**
	 * The waterfall from revenue to profit.
	 *
	 * @param array<string, int|float> $totals   Period totals.
	 * @param string                   $currency Reporting currency.
	 * @return void
	 */
	private function waterfall( array $totals, string $currency ): void {
		$show_costs = current_user_can( Capabilities::VIEW_COSTS ) || current_user_can( Capabilities::VIEW_COGS );

		$lines = array(
			'gross_revenue_minor'       => array( __( 'Revenue', 'oxyprofit-for-woocommerce' ), 1 ),
			'discount_total_minor'      => array( __( 'Discounts', 'oxyprofit-for-woocommerce' ), -1 ),
			'refund_total_minor'        => array( __( 'Refunds', 'oxyprofit-for-woocommerce' ), -1 ),
			'shipping_revenue_minor'    => array( __( 'Shipping charged', 'oxyprofit-for-woocommerce' ), 1 ),
			'product_cost_minor'        => array( __( 'Cost of goods', 'oxyprofit-for-woocommerce' ), -1 ),
			'cogs_recovery_minor'       => array( __( 'Cost written back', 'oxyprofit-for-woocommerce' ), 1 ),
			'packaging_cost_minor'      => array( __( 'Packaging', 'oxyprofit-for-woocommerce' ), -1 ),
			'fulfillment_cost_minor'    => array( __( 'Fulfillment', 'oxyprofit-for-woocommerce' ), -1 ),
			'shipping_cost_minor'       => array( __( 'Shipping paid', 'oxyprofit-for-woocommerce' ), -1 ),
			'gateway_fee_minor'         => array( __( 'Payment fees', 'oxyprofit-for-woocommerce' ), -1 ),
			'marketplace_fee_minor'     => array( __( 'Marketplace fees', 'oxyprofit-for-woocommerce' ), -1 ),
			'affiliate_fee_minor'       => array( __( 'Affiliate fees', 'oxyprofit-for-woocommerce' ), -1 ),
			'advertising_cost_minor'    => array( __( 'Advertising', 'oxyprofit-for-woocommerce' ), -1 ),
			'other_variable_cost_minor' => array( __( 'Other costs', 'oxyprofit-for-woocommerce' ), -1 ),
		);

		echo '<div class="oxyprofit-panel"><h2>';
		esc_html_e( 'Where the money went', 'oxyprofit-for-woocommerce' );
		echo '</h2><table class="widefat striped oxyprofit-waterfall"><tbody>';

		foreach ( $lines as $column => $line ) {
			$amount = (int) ( $totals[ $column ] ?? 0 );

			if ( 0 === $amount ) {
				continue;
			}

			if ( ! $show_costs && -1 === $line[1] && 'discount_total_minor' !== $column && 'refund_total_minor' !== $column ) {
				continue;
			}

			printf(
				'<tr><td>%s</td><td class="oxyprofit-amount">%s</td></tr>',
				esc_html( (string) $line[0] ),
				wp_kses_post( $this->money( $amount * $line[1], $currency ) )
			);
		}

		printf(
			'<tr class="oxyprofit-total"><td>%s</td><td class="oxyprofit-amount">%s</td></tr>',
			esc_html__( 'Contribution profit', 'oxyprofit-for-woocommerce' ),
			wp_kses_post( $this->money( (int) $totals['contribution_profit_minor'], $currency ) )
		);

		echo '</tbody></table></div>';
	}

	/**
	 * Best and worst products.
	 *
	 * @param Period $period   Range to rank over.
	 * @param string $currency Reporting currency.
	 * @return void
	 */
	private function products( Period $period, string $currency ): void {
		$tables = array(
			array( __( 'Making the most', 'oxyprofit-for-woocommerce' ), $this->reports->products( $period, 10, false ), '' ),
			array(
				__( 'Losing money', 'oxyprofit-for-woocommerce' ),
				$this->reports->products( $period, 10, true ),
				__( 'Nothing in this range sold at a loss.', 'oxyprofit-for-woocommerce' ),
			),
		);

		echo '<div class="oxyprofit-columns">';

		foreach ( $tables as $table ) {
			echo '<div class="oxyprofit-panel"><h2>' . esc_html( (string) $table[0] ) . '</h2>';

			if ( array() === $table[1] ) {
				printf( '<p>%s</p></div>', esc_html( (string) $table[2] ) );

				continue;
			}

			echo '<table class="widefat striped"><thead><tr>';
			printf( '<th>%s</th>', esc_html__( 'Product', 'oxyprofit-for-woocommerce' ) );
			printf( '<th class="oxyprofit-amount">%s</th>', esc_html__( 'Profit', 'oxyprofit-for-woocommerce' ) );
			printf( '<th class="oxyprofit-amount">%s</th>', esc_html__( 'Margin', 'oxyprofit-for-woocommerce' ) );
			echo '</tr></thead><tbody>';

			foreach ( $table[1] as $row ) {
				$id      = (int) ( $row['variation_id'] > 0 ? $row['variation_id'] : $row['product_id'] );
				$name    = get_the_title( $id );
				$profit  = (int) $row['profit'];
				$revenue = (int) $row['revenue'];

				printf(
					'<tr><td><a href="%1$s">%2$s</a></td><td class="oxyprofit-amount">%3$s</td>'
					. '<td class="oxyprofit-amount">%4$s</td></tr>',
					esc_url( get_edit_post_link( $id ) ?? '#' ),
					esc_html( '' === $name ? sprintf( '#%d', $id ) : $name ),
					wp_kses_post( $this->money( $profit, $currency ) ),
					esc_html( $this->margin( $profit, $revenue ) )
				);
			}

			echo '</tbody></table></div>';
		}

		echo '</div>';
	}

	/**
	 * Say when the figures should not be taken at face value.
	 *
	 * @param Period $period Range being shown.
	 * @return void
	 */
	private function caveats( Period $period ): void {
		$flagged = $this->reports->flagged_orders( $period );

		if ( 0 === $flagged ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of orders. */
					_n(
						'%d order in this range is missing a cost or has another problem, so the profit above is an upper bound.',
						'%d orders in this range are missing a cost or have another problem, so the profit above is an upper bound.',
						$flagged,
						'oxyprofit-for-woocommerce'
					),
					$flagged
				)
			)
		);
	}

	/**
	 * Format an amount, coloured by sign.
	 *
	 * @param int    $minor    Signed amount in minor units.
	 * @param string $currency Reporting currency.
	 * @return string
	 */
	private function money( int $minor, string $currency ): string {
		$class = $minor < 0 ? ' class="oxyprofit-negative"' : '';

		return sprintf(
			'<span%s>%s</span>',
			$class,
			wc_price( (float) Money::from_minor( $minor, $currency )->to_decimal_string(), array( 'currency' => $currency ) )
		);
	}

	/**
	 * An amount with no markup, for a tooltip.
	 *
	 * @param int $minor Signed amount in minor units.
	 * @return string
	 */
	private function plain_money( int $minor ): string {
		return Money::from_minor( $minor, get_woocommerce_currency() )->to_decimal_string();
	}

	/**
	 * A margin, or a dash when there is nothing to measure against.
	 *
	 * @param int $profit  Contribution profit.
	 * @param int $revenue Net revenue.
	 * @return string
	 */
	private function margin( int $profit, int $revenue ): string {
		if ( $revenue <= 0 ) {
			return '—';
		}

		return number_format_i18n( Money::divide_round_half_up( $profit * 10000, $revenue ) / 100, 1 ) . '%';
	}

	/**
	 * The change against the previous period.
	 *
	 * A percentage against zero is not a percentage, so it says so instead of
	 * printing an infinity or a misleading 100%.
	 *
	 * @param int $now    This period.
	 * @param int $before The period before.
	 * @return string
	 */
	private function delta( int $now, int $before ): string {
		if ( 0 === $before ) {
			return '';
		}

		$change = Money::divide_round_half_up( ( $now - $before ) * 1000, abs( $before ) ) / 10;

		return sprintf(
			'<span class="%s">%s%s%%</span>',
			$change < 0 ? 'oxyprofit-negative' : 'oxyprofit-positive',
			$change > 0 ? '+' : '',
			esc_html( number_format_i18n( $change, 1 ) )
		);
	}
}
