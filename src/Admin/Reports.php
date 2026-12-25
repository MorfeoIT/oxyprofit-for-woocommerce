<?php
/**
 * The reports screen.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Admin;

use Oxysoft\OxyProfit\Domain\Period;
use Oxysoft\OxyProfit\Export\CsvExporter;
use Oxysoft\OxyProfit\Persistence\ReportRepository;
use Oxysoft\OxyProfit\Support\Capabilities;

/**
 * The same figures as the dashboard, cut four ways.
 *
 * The dashboard answers "how much did I earn". This screen answers "where did
 * it come from" — per order, per product, per category, and what the refunds
 * took back. Each tab is one query against an aggregate table, and each has an
 * export. An add-on can bring more tabs; see {@see self::tabs()}.
 *
 * See docs/architecture.md section 8.
 */
final class Reports {

	public const SLUG = 'oxyprofit-reports';

	/**
	 * Rows per page in the order list.
	 */
	private const PER_PAGE = 50;

	/**
	 * The tabs, in the order they appear.
	 *
	 * The keys are also the report names {@see CsvExporter::reports()} knows, so
	 * a tab and its export can never drift apart.
	 *
	 * @return array<string, string>
	 */
	private static function tabs(): array {
		$own = array(
			'orders'     => __( 'Orders', 'oxyprofit-for-woocommerce' ),
			'products'   => __( 'Products', 'oxyprofit-for-woocommerce' ),
			'categories' => __( 'Categories', 'oxyprofit-for-woocommerce' ),
			'refunds'    => __( 'Refunds', 'oxyprofit-for-woocommerce' ),
		);

		/**
		 * Filters the tabs an add-on brings to the reports screen.
		 *
		 * The key names the tab in the address bar and has to survive
		 * sanitize_key(); the value is its label. The tab is then drawn by
		 * `oxyprofit_render_report`.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, string> $tabs Extra tabs, label by key.
		 */
		$extra = (array) apply_filters( 'oxyprofit_report_tabs', array() );

		$tabs = $own;

		foreach ( $extra as $key => $label ) {
			// An add-on adds tabs, it does not replace ours: a figure on the
			// orders tab must keep coming from the code that is tested for it.
			if ( is_string( $key ) && is_string( $label ) && '' !== $key && sanitize_key( $key ) === $key && ! isset( $own[ $key ] ) ) {
				$tabs[ $key ] = $label;
			}
		}

		return $tabs;
	}

	/**
	 * Take the repositories the page reads from.
	 *
	 * @param ReportRepository $reports Aggregate queries.
	 */
	public function __construct( private readonly ReportRepository $reports ) {
	}

	/**
	 * Register the submenu.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
	}

	/**
	 * Add the entry under the plugin's menu.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		add_submenu_page(
			Dashboard::SLUG,
			__( 'Reports', 'oxyprofit-for-woocommerce' ),
			__( 'Reports', 'oxyprofit-for-woocommerce' ),
			Capabilities::VIEW_PROFIT,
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
		if ( ! current_user_can( Capabilities::VIEW_PROFIT ) ) {
			wp_die( esc_html__( 'You are not allowed to see profit figures.', 'oxyprofit-for-woocommerce' ) );
		}

		$tab      = $this->selected_tab();
		$period   = RangePicker::selected();
		$currency = get_woocommerce_currency();

		echo '<div class="wrap oxyprofit-dash">';
		printf( '<h1>%s</h1>', esc_html__( 'Profit reports', 'oxyprofit-for-woocommerce' ) );

		$this->tab_nav( $tab );

		RangePicker::render( self::SLUG, $period, array( 'tab' => $tab ) );

		$this->export_button( $tab, $period );

		switch ( $tab ) {
			case 'orders':
				$this->orders( $period, $currency );
				break;

			case 'products':
				$this->products( $period, $currency );
				break;

			case 'categories':
				$this->categories( $period, $currency );
				break;

			case 'refunds':
				$this->refunds( $period, $currency );
				break;

			default:
				/**
				 * Draws a tab added through `oxyprofit_report_tabs`.
				 *
				 * The capability to see profit has been checked by the time this
				 * fires; the one to see costs has not, because only the tab knows
				 * which of its columns are costs — {@see ReportTable::may_see_costs()}.
				 *
				 * @since 0.2.0
				 *
				 * @param string $tab      Open tab.
				 * @param Period $period   Range shown.
				 * @param string $currency Reporting currency.
				 */
				do_action( 'oxyprofit_render_report', $tab, $period, $currency );
				break;
		}

		echo '</div>';
	}

	/**
	 * Which tab is open.
	 *
	 * @return string A key of {@see self::tabs()}, always.
	 */
	private function selected_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Choosing a tab is a read.
		$asked = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'orders';

		return isset( self::tabs()[ $asked ] ) ? $asked : 'orders';
	}

	/**
	 * The tab bar.
	 *
	 * @param string $current Open tab.
	 * @return void
	 */
	private function tab_nav( string $current ): void {
		echo '<nav class="nav-tab-wrapper">';

		foreach ( self::tabs() as $key => $label ) {
			$url = add_query_arg(
				array(
					'page'  => self::SLUG,
					'tab'   => $key,
					'range' => RangePicker::key(),
				),
				admin_url( 'admin.php' )
			);

			printf(
				'<a class="nav-tab %1$s" href="%2$s">%3$s</a>',
				$key === $current ? 'nav-tab-active' : '',
				esc_url( $url ),
				esc_html( $label )
			);
		}

		echo '</nav>';
	}

	/**
	 * The download link, when the user may download.
	 *
	 * @param string $tab    Open tab, which is also the report name.
	 * @param Period $period Range shown.
	 * @return void
	 */
	private function export_button( string $tab, Period $period ): void {
		if ( ! current_user_can( Capabilities::EXPORT_DATA ) || ! in_array( $tab, CsvExporter::reports(), true ) ) {
			return;
		}

		printf(
			'<p class="oxyprofit-export"><a class="button" href="%1$s">%2$s</a></p>',
			esc_url( CsvExporter::url( $tab, $period ) ),
			esc_html__( 'Export CSV', 'oxyprofit-for-woocommerce' )
		);
	}

	/**
	 * Orders, newest first, paged.
	 *
	 * @param Period $period   Range to list.
	 * @param string $currency Reporting currency.
	 * @return void
	 */
	private function orders( Period $period, string $currency ): void {
		$total = $this->reports->orders_count( $period );

		if ( 0 === $total ) {
			ReportTable::nothing();

			return;
		}

		$page   = $this->current_page();
		$rows   = $this->reports->orders( $period, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$costs  = ReportTable::may_see_costs();
		$header = array(
			__( 'Order', 'oxyprofit-for-woocommerce' ),
			__( 'Date', 'oxyprofit-for-woocommerce' ),
			__( 'Status', 'oxyprofit-for-woocommerce' ),
			__( 'Net revenue', 'oxyprofit-for-woocommerce' ),
		);

		if ( $costs ) {
			$header[] = __( 'Cost of goods', 'oxyprofit-for-woocommerce' );
			$header[] = __( 'Shipping paid', 'oxyprofit-for-woocommerce' );
			$header[] = __( 'Payment fees', 'oxyprofit-for-woocommerce' );
		}

		$header[] = __( 'Refunds', 'oxyprofit-for-woocommerce' );
		$header[] = __( 'Profit', 'oxyprofit-for-woocommerce' );
		$header[] = __( 'Margin', 'oxyprofit-for-woocommerce' );

		ReportTable::open( $header, array( 0, 1, 2 ) );

		foreach ( $rows as $row ) {
			$cells = array(
				sprintf(
					'<a href="%s">#%d</a>',
					esc_url( $this->order_url( (int) $row['order_id'] ) ),
					(int) $row['order_id']
				),
				esc_html( (string) $row['order_date_local'] ),
				esc_html( $this->status_label( (string) $row['status'] ) ),
				ReportTable::money( (int) $row['net_revenue_minor'], $currency ),
			);

			if ( $costs ) {
				$cells[] = ReportTable::money( -1 * (int) $row['product_cost_minor'], $currency );
				$cells[] = ReportTable::money( -1 * (int) $row['shipping_cost_minor'], $currency );
				$cells[] = ReportTable::money( -1 * (int) $row['gateway_fee_minor'], $currency );
			}

			$cells[] = ReportTable::money( -1 * (int) $row['refund_total_minor'], $currency );
			$cells[] = ReportTable::money( (int) $row['contribution_profit_minor'], $currency );
			$cells[] = esc_html( $this->margin_from_bp( $row['margin_bp'] ) ) . $this->flag_marker( (string) $row['flags'] );

			ReportTable::row( $cells, array( 0, 1, 2 ) );
		}

		ReportTable::close();

		$this->pagination( $total, $page );
	}

	/**
	 * Products, best first.
	 *
	 * @param Period $period   Range to rank over.
	 * @param string $currency Reporting currency.
	 * @return void
	 */
	private function products( Period $period, string $currency ): void {
		$rows = $this->reports->products( $period, 100 );

		if ( array() === $rows ) {
			ReportTable::nothing();

			return;
		}

		$costs  = ReportTable::may_see_costs();
		$header = array(
			__( 'Product', 'oxyprofit-for-woocommerce' ),
			__( 'Units', 'oxyprofit-for-woocommerce' ),
			__( 'Net revenue', 'oxyprofit-for-woocommerce' ),
		);

		if ( $costs ) {
			$header[] = __( 'Cost of goods', 'oxyprofit-for-woocommerce' );
		}

		$header[] = __( 'Profit', 'oxyprofit-for-woocommerce' );
		$header[] = __( 'Margin', 'oxyprofit-for-woocommerce' );

		ReportTable::open( $header, array( 0, 1 ) );

		foreach ( $rows as $row ) {
			$id   = (int) ( $row['variation_id'] > 0 ? $row['variation_id'] : $row['product_id'] );
			$name = get_the_title( $id );

			$cells = array(
				sprintf(
					'<a href="%s">%s</a>',
					esc_url( get_edit_post_link( $id ) ?? '#' ),
					esc_html( '' === $name ? sprintf( '#%d', $id ) : $name )
				),
				esc_html( $this->units( $row['units'] ) ),
				ReportTable::money( (int) $row['revenue'], $currency ),
			);

			if ( $costs ) {
				$cells[] = ReportTable::money( -1 * (int) $row['cost'], $currency );
			}

			$cells[] = ReportTable::money( (int) $row['profit'], $currency );
			$cells[] = esc_html( ReportTable::margin( (int) $row['profit'], (int) $row['revenue'] ) );

			ReportTable::row( $cells, array( 0, 1 ) );
		}

		ReportTable::close();

		printf(
			'<p class="description">%s</p>',
			esc_html__(
				'Product figures are dated by the day of the sale, so a refund shows up on the day the order was placed, not the day the money went back.',
				'oxyprofit-for-woocommerce'
			)
		);
	}

	/**
	 * Categories, best first.
	 *
	 * @param Period $period   Range to group over.
	 * @param string $currency Reporting currency.
	 * @return void
	 */
	private function categories( Period $period, string $currency ): void {
		$rows = $this->reports->categories( $period );

		if ( array() === $rows ) {
			ReportTable::nothing();

			return;
		}

		$costs  = ReportTable::may_see_costs();
		$header = array(
			__( 'Category', 'oxyprofit-for-woocommerce' ),
			__( 'Units', 'oxyprofit-for-woocommerce' ),
			__( 'Net revenue', 'oxyprofit-for-woocommerce' ),
		);

		if ( $costs ) {
			$header[] = __( 'Cost of goods', 'oxyprofit-for-woocommerce' );
		}

		$header[] = __( 'Profit', 'oxyprofit-for-woocommerce' );
		$header[] = __( 'Margin', 'oxyprofit-for-woocommerce' );

		ReportTable::open( $header, array( 0, 1 ) );

		foreach ( $rows as $row ) {
			$term = get_term( (int) $row['category_id'] );
			$name = $term instanceof \WP_Term ? $term->name : sprintf( '#%d', (int) $row['category_id'] );

			$cells = array(
				esc_html( $name ),
				esc_html( $this->units( $row['units'] ) ),
				ReportTable::money( (int) $row['revenue'], $currency ),
			);

			if ( $costs ) {
				$cells[] = ReportTable::money( -1 * (int) $row['cost'], $currency );
			}

			$cells[] = ReportTable::money( (int) $row['profit'], $currency );
			$cells[] = esc_html( ReportTable::margin( (int) $row['profit'], (int) $row['revenue'] ) );

			ReportTable::row( $cells, array( 0, 1 ) );
		}

		ReportTable::close();

		printf(
			'<p class="description">%s</p>',
			esc_html__(
				'A product in two categories counts its profit under both, so these rows add up to more than the store total.',
				'oxyprofit-for-woocommerce'
			)
		);
	}

	/**
	 * Refunded orders, biggest refund first.
	 *
	 * @param Period $period   Range to list.
	 * @param string $currency Reporting currency.
	 * @return void
	 */
	private function refunds( Period $period, string $currency ): void {
		$rows = $this->reports->refunded_orders( $period, 200 );

		if ( array() === $rows ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html__( 'Nothing was refunded in this range.', 'oxyprofit-for-woocommerce' )
			);

			return;
		}

		$costs  = ReportTable::may_see_costs();
		$header = array(
			__( 'Order', 'oxyprofit-for-woocommerce' ),
			__( 'Date', 'oxyprofit-for-woocommerce' ),
			__( 'Revenue', 'oxyprofit-for-woocommerce' ),
			__( 'Refunded', 'oxyprofit-for-woocommerce' ),
		);

		if ( $costs ) {
			$header[] = __( 'Cost written back', 'oxyprofit-for-woocommerce' );
		}

		$header[] = __( 'Profit', 'oxyprofit-for-woocommerce' );

		ReportTable::open( $header, array( 0, 1 ) );

		foreach ( $rows as $row ) {
			$cells = array(
				sprintf(
					'<a href="%s">#%d</a>',
					esc_url( $this->order_url( (int) $row['order_id'] ) ),
					(int) $row['order_id']
				),
				esc_html( (string) $row['order_date_local'] ),
				ReportTable::money( (int) $row['gross_revenue_minor'], $currency ),
				ReportTable::money( -1 * (int) $row['refund_total_minor'], $currency ),
			);

			if ( $costs ) {
				$cells[] = ReportTable::money( (int) $row['cogs_recovery_minor'], $currency );
			}

			$cells[] = ReportTable::money( (int) $row['contribution_profit_minor'], $currency );

			ReportTable::row( $cells, array( 0, 1 ) );
		}

		ReportTable::close();

		printf(
			'<p class="description">%s</p>',
			esc_html__(
				'Cost written back is the part of the cost of goods recovered because the item came back saleable. A refund without a return recovers nothing.',
				'oxyprofit-for-woocommerce'
			)
		);
	}

	// ------------------------------------------------------------- plumbing.

	/**
	 * Which page of orders is being shown.
	 *
	 * @return int
	 */
	private function current_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Paging is a read.
		$asked = isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1;

		return max( 1, $asked );
	}

	/**
	 * The paging links.
	 *
	 * @param int $total How many rows there are.
	 * @param int $page  Which page is shown.
	 * @return void
	 */
	private function pagination( int $total, int $page ): void {
		$pages = (int) ceil( $total / self::PER_PAGE );

		if ( $pages < 2 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%' ),
				'format'    => '',
				'current'   => min( $page, $pages ),
				'total'     => $pages,
				'prev_text' => '‹',
				'next_text' => '›',
			)
		);

		printf(
			'<div class="tablenav"><div class="tablenav-pages">%s %s</div></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of orders. */
					_n( '%s order', '%s orders', $total, 'oxyprofit-for-woocommerce' ),
					number_format_i18n( $total )
				)
			),
			wp_kses_post( is_array( $links ) ? implode( ' ', $links ) : (string) $links )
		);
	}

	/**
	 * Where an order can be opened, whichever storage WooCommerce is using.
	 *
	 * @param int $order_id Order.
	 * @return string
	 */
	private function order_url( int $order_id ): string {
		$order = wc_get_order( $order_id );

		return $order instanceof \WC_Order ? $order->get_edit_order_url() : '#';
	}

	/**
	 * A status in the shop's own words.
	 *
	 * @param string $status Stored status, without the wc- prefix.
	 * @return string
	 */
	private function status_label( string $status ): string {
		$names = wc_get_order_statuses();

		return $names[ 'wc-' . $status ] ?? $status;
	}

	/**
	 * A quantity, without trailing zeroes on whole numbers.
	 *
	 * Quantities can be fractional: WooCommerce sells by weight as well as by
	 * the piece.
	 *
	 * @param mixed $units Raw value from the database.
	 * @return string
	 */
	private function units( $units ): string {
		$value = (float) $units;

		return number_format_i18n( $value, abs( $value - round( $value ) ) < 0.0001 ? 0 : 3 );
	}

	/**
	 * The stored margin, which is already in basis points.
	 *
	 * @param mixed $basis_points Raw value from the database, null when the order had no revenue.
	 * @return string
	 */
	private function margin_from_bp( $basis_points ): string {
		if ( null === $basis_points ) {
			return '—';
		}

		return number_format_i18n( (int) $basis_points / 100, 1 ) . '%';
	}

	/**
	 * A marker on orders whose figures are not to be trusted.
	 *
	 * @param string $flags Comma-separated flags.
	 * @return string
	 */
	private function flag_marker( string $flags ): string {
		if ( '' === $flags ) {
			return '';
		}

		return sprintf(
			' <span class="oxyprofit-flag" title="%s">!</span>',
			esc_attr( str_replace( ',', ', ', $flags ) )
		);
	}
}
