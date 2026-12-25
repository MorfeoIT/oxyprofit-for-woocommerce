<?php
/**
 * The costs screen.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Admin;

use Oxysoft\OxyProfit\Domain\CostType;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\Period;
use Oxysoft\OxyProfit\Export\CsvExporter;
use Oxysoft\OxyProfit\Import\CostCsvParser;
use Oxysoft\OxyProfit\Persistence\CatalogueRepository;
use Oxysoft\OxyProfit\Persistence\CostHistoryRepository;
use Oxysoft\OxyProfit\Service\CostImportService;
use Oxysoft\OxyProfit\Support\Capabilities;

/**
 * Where a merchant sets what things cost, without opening eight hundred products.
 *
 * Three ways in, for three sizes of problem: fix one product inline, upload a
 * file for the whole catalogue, or read the history of a cost that looks wrong.
 * Every path writes through {@see CostHistoryRepository}, so a change is always
 * a new interval and never a rewrite of the past.
 */
final class Costs {

	public const SLUG = 'oxyprofit-costs';

	/**
	 * The admin-post actions.
	 */
	public const SAVE_ACTION   = 'oxyprofit_save_costs';
	public const IMPORT_ACTION = 'oxyprofit_import_costs';

	/**
	 * Rows per page.
	 */
	private const PER_PAGE = 40;

	/**
	 * How long an uploaded file is held between the preview and the apply.
	 */
	private const HOLD = 900;

	/**
	 * Largest file held for a second step, in bytes.
	 */
	private const HOLD_BYTES = 1048576;

	/**
	 * Take what the screen reads and writes through.
	 *
	 * @param CatalogueRepository   $catalogue Products next to their costs.
	 * @param CostHistoryRepository $costs     Cost storage.
	 * @param CostImportService     $importer  Applies a parsed file.
	 * @param CostRules             $rules     Draws the tab of the per-order costs.
	 */
	public function __construct(
		private readonly CatalogueRepository $catalogue,
		private readonly CostHistoryRepository $costs,
		private readonly CostImportService $importer,
		private readonly CostRules $rules
	) {
	}

	/**
	 * Register the screen and its handlers.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::IMPORT_ACTION, array( $this, 'handle_import' ) );
	}

	/**
	 * Add the entry under the plugin's menu.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		add_submenu_page(
			Dashboard::SLUG,
			__( 'Costs', 'oxyprofit-for-woocommerce' ),
			__( 'Costs', 'oxyprofit-for-woocommerce' ),
			Capabilities::VIEW_COGS,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	// --------------------------------------------------------------- the page.

	/**
	 * Draw the page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_COGS ) ) {
			wp_die( esc_html__( 'You are not allowed to see costs.', 'oxyprofit-for-woocommerce' ) );
		}

		$tab = $this->selected_tab();

		echo '<div class="wrap oxyprofit-dash">';
		printf( '<h1>%s</h1>', esc_html__( 'Costs', 'oxyprofit-for-woocommerce' ) );

		$this->notices();
		$this->tab_nav( $tab );

		switch ( $tab ) {
			case CostRules::TAB:
				$this->rules->render();
				break;

			case 'import':
				$this->import_tab();
				break;

			case 'history':
				$this->history_tab();
				break;

			default:
				$this->products_tab();
				break;
		}

		echo '</div>';
	}

	/**
	 * Which tab is open.
	 *
	 * @return string
	 */
	private function selected_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Choosing a tab is a read.
		$asked = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'products';

		$tabs = array( 'products', 'import', 'history' );

		if ( CostRules::is_visible() ) {
			$tabs[] = CostRules::TAB;
		}

		return in_array( $asked, $tabs, true ) ? $asked : 'products';
	}

	/**
	 * The tab bar.
	 *
	 * @param string $current Open tab.
	 * @return void
	 */
	private function tab_nav( string $current ): void {
		$tabs = array( 'products' => __( 'Product costs', 'oxyprofit-for-woocommerce' ) );

		if ( CostRules::is_visible() ) {
			$tabs[ CostRules::TAB ] = __( 'Fees and shipping', 'oxyprofit-for-woocommerce' );
		}

		$tabs['import'] = __( 'Import and export', 'oxyprofit-for-woocommerce' );

		echo '<nav class="nav-tab-wrapper">';

		foreach ( $tabs as $key => $label ) {
			printf(
				'<a class="nav-tab %1$s" href="%2$s">%3$s</a>',
				$key === $current ? 'nav-tab-active' : '',
				esc_url(
					add_query_arg(
						array(
							'page' => self::SLUG,
							'tab'  => $key,
						),
						admin_url( 'admin.php' )
					)
				),
				esc_html( $label )
			);
		}

		if ( 'history' === $current ) {
			printf( '<span class="nav-tab nav-tab-active">%s</span>', esc_html__( 'History', 'oxyprofit-for-woocommerce' ) );
		}

		echo '</nav>';
	}

	/**
	 * The list of products and their costs.
	 *
	 * @return void
	 */
	private function products_tab(): void {
		$type   = $this->selected_type();
		$date   = $this->selected_date();
		$search = $this->selected_search();
		$filter = $this->selected_filter();
		$page   = $this->current_page();

		$total    = $this->catalogue->count( $date, $type, $search, $filter );
		$rows     = $this->catalogue->page( $date, $type, $search, $filter, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$missing  = $this->catalogue->missing( $date, $type );
		$may_edit = current_user_can( Capabilities::EDIT_COGS );

		$this->filters( $type, $date, $search, $filter, $missing );

		if ( array() === $rows ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html__( 'No product matches this filter.', 'oxyprofit-for-woocommerce' )
			);

			return;
		}

		printf(
			'<form method="post" action="%s">',
			esc_url( admin_url( 'admin-post.php' ) )
		);

		wp_nonce_field( self::SAVE_ACTION, '_oxyprofit_nonce' );

		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::SAVE_ACTION ) );
		printf( '<input type="hidden" name="cost_type" value="%s" />', esc_attr( $type->value ) );
		printf( '<input type="hidden" name="redirect_to" value="%s" />', esc_attr( $this->current_url() ) );

		echo '<table class="widefat striped oxyprofit-report"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Product', 'oxyprofit-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'SKU', 'oxyprofit-for-woocommerce' ) );
		printf( '<th class="oxyprofit-amount">%s</th>', esc_html__( 'Price', 'oxyprofit-for-woocommerce' ) );
		printf( '<th class="oxyprofit-amount">%s</th>', esc_html__( 'Unit cost', 'oxyprofit-for-woocommerce' ) );
		printf( '<th class="oxyprofit-amount">%s</th>', esc_html__( 'Margin', 'oxyprofit-for-woocommerce' ) );
		printf( '<th>%s</th>', esc_html__( 'In force since', 'oxyprofit-for-woocommerce' ) );
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$this->product_row( $row, $may_edit );
		}

		echo '</tbody></table>';

		if ( $may_edit ) {
			echo '<p class="oxyprofit-save">';
			printf(
				'<label for="oxyprofit-effective">%s</label> ',
				esc_html__( 'Changes take effect from', 'oxyprofit-for-woocommerce' )
			);
			printf(
				'<input type="date" id="oxyprofit-effective" name="effective_from" value="%s" /> ',
				esc_attr( $date )
			);
			printf(
				'<button type="submit" class="button button-primary">%s</button>',
				esc_html__( 'Save costs', 'oxyprofit-for-woocommerce' )
			);
			printf(
				'<span class="description"> %s</span></p>',
				esc_html__(
					'Empty fields are left alone. A new cost never changes an order that has already been counted.',
					'oxyprofit-for-woocommerce'
				)
			);
		}

		echo '</form>';

		$this->pagination( $total, $page );
	}

	/**
	 * One row of the product table.
	 *
	 * @param array<string, mixed> $row      Catalogue row.
	 * @param bool                 $may_edit Whether the field is editable.
	 * @return void
	 */
	private function product_row( array $row, bool $may_edit ): void {
		$is_variation = 'product_variation' === $row['post_type'];
		$post_id      = (int) $row['post_id'];
		$product_id   = $is_variation ? (int) $row['post_parent'] : $post_id;
		$variation_id = $is_variation ? $post_id : 0;

		$own       = null === $row['own_cost'] ? null : (int) $row['own_cost'];
		$inherited = null === $own && null !== $row['parent_cost'] ? (int) $row['parent_cost'] : null;
		$currency  = (string) ( $row['own_currency'] ?? $row['parent_currency'] ?? get_woocommerce_currency() );
		$effective = null === $own ? '' : (string) $row['own_from'];

		$price = $this->price_minor( (string) ( $row['min_price'] ?? '' ), $currency );
		$shown = $own ?? $inherited;

		echo '<tr>';

		printf(
			'<td>%s<a href="%s">%s</a>%s</td>',
			$is_variation ? '<span class="oxyprofit-child">&#8627;</span> ' : '',
			esc_url( get_edit_post_link( $is_variation ? $product_id : $post_id ) ?? '#' ),
			esc_html( '' === (string) $row['post_title'] ? sprintf( '#%d', $post_id ) : (string) $row['post_title'] ),
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A link built and escaped by history_link().
			$this->history_link( $product_id, $variation_id )
		);

		printf( '<td><code>%s</code></td>', esc_html( (string) ( $row['sku'] ?? '' ) ) );

		printf(
			'<td class="oxyprofit-amount">%s</td>',
			null === $price ? '&mdash;' : wp_kses_post( wc_price( (float) Money::from_minor( $price, $currency )->to_decimal_string(), array( 'currency' => $currency ) ) )
		);

		echo '<td class="oxyprofit-amount">';

		if ( $may_edit ) {
			printf(
				'<input type="text" inputmode="decimal" class="oxyprofit-cost" name="cost[%1$d:%2$d]" value="%3$s" placeholder="%4$s" aria-label="%5$s" />',
				(int) $product_id,
				(int) $variation_id,
				esc_attr( null === $own ? '' : Money::from_minor( $own, $currency )->to_decimal_string() ),
				esc_attr( null === $inherited ? '' : Money::from_minor( $inherited, $currency )->to_decimal_string() ),
				esc_attr__( 'Unit cost', 'oxyprofit-for-woocommerce' )
			);
		} else {
			echo null === $shown
				? '&mdash;'
				: esc_html( Money::from_minor( $shown, $currency )->to_decimal_string() );
		}

		if ( null === $own && null !== $inherited ) {
			printf(
				' <span class="oxyprofit-tag" title="%s">%s</span>',
				esc_attr__( 'No cost of its own, so the parent product\'s cost applies.', 'oxyprofit-for-woocommerce' ),
				esc_html__( 'inherited', 'oxyprofit-for-woocommerce' )
			);
		} elseif ( null === $own ) {
			printf(
				' <span class="oxyprofit-flag" title="%s">!</span>',
				esc_attr__( 'No cost recorded: orders for this product report an upper bound, not a profit.', 'oxyprofit-for-woocommerce' )
			);
		}

		echo '</td>';

		printf( '<td class="oxyprofit-amount">%s</td>', esc_html( $this->margin( $price, $shown ) ) );
		printf( '<td>%s</td>', esc_html( '' === $effective ? '—' : $effective ) );

		echo '</tr>';
	}

	/**
	 * The filter bar.
	 *
	 * @param CostType $type    Cost type shown.
	 * @param string   $date    Date the costs are read at.
	 * @param string   $search  Search term.
	 * @param string   $filter  Which rows.
	 * @param int      $missing How many have no cost at all.
	 * @return void
	 */
	private function filters( CostType $type, string $date, string $search, string $filter, int $missing ): void {
		echo '<form method="get" class="oxyprofit-filters">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( self::SLUG ) );

		printf(
			'<input type="search" name="s" value="%s" placeholder="%s" />',
			esc_attr( $search ),
			esc_attr__( 'Name or SKU', 'oxyprofit-for-woocommerce' )
		);

		echo '<select name="cost_type">';

		foreach ( CostType::cases() as $case ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $case->value ),
				selected( $case->value, $type->value, false ),
				esc_html( $this->type_label( $case ) )
			);
		}

		echo '</select>';

		$filters = array(
			CatalogueRepository::ALL     => __( 'All products', 'oxyprofit-for-woocommerce' ),
			CatalogueRepository::MISSING => __( 'Without a cost', 'oxyprofit-for-woocommerce' ),
			CatalogueRepository::SET     => __( 'With a cost', 'oxyprofit-for-woocommerce' ),
		);

		echo '<select name="show">';

		foreach ( $filters as $key => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $key ),
				selected( $key, $filter, false ),
				esc_html( $label )
			);
		}

		echo '</select>';

		printf(
			'<label>%s <input type="date" name="on" value="%s" /></label>',
			esc_html__( 'as they were on', 'oxyprofit-for-woocommerce' ),
			esc_attr( $date )
		);

		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Filter', 'oxyprofit-for-woocommerce' ) );

		echo '</form>';

		if ( $missing > 0 ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s <a href="%s">%s</a></p></div>',
				esc_html(
					sprintf(
						/* translators: %s: number of products. */
						_n(
							'%s product has no cost recorded, so its orders report an upper bound rather than a profit.',
							'%s products have no cost recorded, so their orders report an upper bound rather than a profit.',
							$missing,
							'oxyprofit-for-woocommerce'
						),
						number_format_i18n( $missing )
					)
				),
				esc_url(
					add_query_arg(
						array(
							'page' => self::SLUG,
							'show' => CatalogueRepository::MISSING,
						),
						admin_url( 'admin.php' )
					)
				),
				esc_html__( 'Show them', 'oxyprofit-for-woocommerce' )
			);
		}
	}

	// ---------------------------------------------------------- import/export.

	/**
	 * The import and export tab.
	 *
	 * @return void
	 */
	private function import_tab(): void {
		$today  = current_time( 'Y-m-d' );
		$period = new Period( $today, $today );

		echo '<div class="oxyprofit-panel"><h2>';
		esc_html_e( 'Export', 'oxyprofit-for-woocommerce' );
		echo '</h2><p>';
		esc_html_e(
			'The export is the import template: every product and variation, with the cost already recorded where there is one. Fill in the blanks, upload it back.',
			'oxyprofit-for-woocommerce'
		);
		echo '</p>';

		if ( current_user_can( Capabilities::EXPORT_DATA ) ) {
			printf(
				'<p><a class="button" href="%s">%s</a></p>',
				esc_url( CsvExporter::url( 'costs', $period ) ),
				esc_html__( 'Download the cost file', 'oxyprofit-for-woocommerce' )
			);
		} else {
			printf(
				'<p class="description">%s</p>',
				esc_html__( 'You do not have permission to export data.', 'oxyprofit-for-woocommerce' )
			);
		}

		echo '</div>';

		if ( ! current_user_can( Capabilities::EDIT_COGS ) ) {
			return;
		}

		echo '<div class="oxyprofit-panel"><h2>';
		esc_html_e( 'Import', 'oxyprofit-for-woocommerce' );
		echo '</h2>';

		printf(
			'<p>%s</p><ul class="oxyprofit-rules"><li>%s</li><li>%s</li><li>%s</li><li>%s</li></ul>',
			esc_html__( 'A CSV whose first line names the columns. Accepted columns:', 'oxyprofit-for-woocommerce' )
			. ' <code>' . esc_html( implode( '</code>, <code>', CostCsvParser::template_header() ) ) . '</code>',
			esc_html__( 'A row needs a sku or a product_id, and a cost.', 'oxyprofit-for-woocommerce' ),
			esc_html__( 'Comma, semicolon or tab: whichever the file uses.', 'oxyprofit-for-woocommerce' ),
			esc_html__(
				'effective_from is the day the cost starts applying. Left out, it is today. Orders already counted keep the cost they were calculated with.',
				'oxyprofit-for-woocommerce'
			),
			esc_html(
				sprintf(
					/* translators: %s: number of rows. */
					__( 'Up to %s rows per file.', 'oxyprofit-for-woocommerce' ),
					number_format_i18n( CostCsvParser::MAX_ROWS )
				)
			)
		);

		printf( '<form method="post" enctype="multipart/form-data" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( self::IMPORT_ACTION, '_oxyprofit_nonce' );

		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::IMPORT_ACTION ) );

		echo '<p><input type="file" name="cost_file" accept=".csv,text/csv,text/plain" required /></p>';

		printf(
			'<p><label><input type="checkbox" name="preview" value="1" checked /> %s</label></p>',
			esc_html__( 'Show me what would change, without changing anything', 'oxyprofit-for-woocommerce' )
		);

		printf(
			'<p><button type="submit" class="button button-primary">%s</button></p>',
			esc_html__( 'Upload', 'oxyprofit-for-woocommerce' )
		);

		echo '</form></div>';

		$this->import_result();
	}

	/**
	 * The outcome of the last upload, if there is one to show.
	 *
	 * @return void
	 */
	private function import_result(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The token names a result this user already produced; it is not an instruction.
		$token = isset( $_GET['result'] ) ? sanitize_key( wp_unslash( (string) $_GET['result'] ) ) : '';

		if ( '' === $token ) {
			return;
		}

		$result = get_transient( $this->result_key( $token ) );

		if ( ! is_array( $result ) ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html__( 'That result has expired.', 'oxyprofit-for-woocommerce' )
			);

			return;
		}

		$summary   = (array) ( $result['summary'] ?? array() );
		$rows      = (array) ( $result['rows'] ?? array() );
		$previewed = ! empty( $result['preview'] );

		echo '<div class="oxyprofit-panel"><h2>';
		echo $previewed
			? esc_html__( 'What this file would do', 'oxyprofit-for-woocommerce' )
			: esc_html__( 'What this file did', 'oxyprofit-for-woocommerce' );
		echo '</h2>';

		$labels = array(
			CostImportService::CREATED   => $previewed
				? __( 'costs would be set for the first time', 'oxyprofit-for-woocommerce' )
				: __( 'costs set for the first time', 'oxyprofit-for-woocommerce' ),
			CostImportService::CHANGED   => $previewed
				? __( 'costs would change', 'oxyprofit-for-woocommerce' )
				: __( 'costs changed', 'oxyprofit-for-woocommerce' ),
			CostImportService::UNCHANGED => __( 'rows already say what is recorded', 'oxyprofit-for-woocommerce' ),
			CostImportService::SKIPPED   => __( 'rows carry no cost and were left alone', 'oxyprofit-for-woocommerce' ),
			CostImportService::FAILED    => __( 'rows could not be used', 'oxyprofit-for-woocommerce' ),
		);

		echo '<ul class="oxyprofit-summary">';

		foreach ( $labels as $key => $label ) {
			printf(
				'<li><strong>%s</strong> %s</li>',
				esc_html( number_format_i18n( (int) ( $summary[ $key ] ?? 0 ) ) ),
				esc_html( $label )
			);
		}

		echo '</ul>';

		if ( $previewed && ! empty( $result['token'] ) ) {
			printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
			wp_nonce_field( self::IMPORT_ACTION, '_oxyprofit_nonce' );
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::IMPORT_ACTION ) );
			printf( '<input type="hidden" name="held" value="%s" />', esc_attr( (string) $result['token'] ) );
			printf(
				'<p><button type="submit" class="button button-primary">%s</button> <span class="description">%s</span></p>',
				esc_html__( 'Apply these changes', 'oxyprofit-for-woocommerce' ),
				esc_html__( 'The file is held for fifteen minutes.', 'oxyprofit-for-woocommerce' )
			);
			echo '</form>';
		}

		if ( array() !== $rows ) {
			echo '<table class="widefat striped oxyprofit-report"><thead><tr>';
			printf( '<th>%s</th>', esc_html__( 'Line', 'oxyprofit-for-woocommerce' ) );
			printf( '<th>%s</th>', esc_html__( 'Product', 'oxyprofit-for-woocommerce' ) );
			printf( '<th>%s</th>', esc_html__( 'Cost type', 'oxyprofit-for-woocommerce' ) );
			printf( '<th>%s</th>', esc_html__( 'From', 'oxyprofit-for-woocommerce' ) );
			printf( '<th class="oxyprofit-amount">%s</th>', esc_html__( 'Before', 'oxyprofit-for-woocommerce' ) );
			printf( '<th class="oxyprofit-amount">%s</th>', esc_html__( 'After', 'oxyprofit-for-woocommerce' ) );
			printf( '<th>%s</th>', esc_html__( 'Outcome', 'oxyprofit-for-woocommerce' ) );
			echo '</tr></thead><tbody>';

			foreach ( $rows as $row ) {
				$failed = CostImportService::FAILED === ( $row['outcome'] ?? '' );

				printf(
					'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td>'
					. '<td class="oxyprofit-amount">%5$s</td><td class="oxyprofit-amount">%6$s</td>'
					. '<td class="%7$s">%8$s</td></tr>',
					esc_html( (string) ( $row['line'] ?? '' ) ),
					esc_html( (string) ( $row['identifier'] ?? '' ) ),
					esc_html( (string) ( $row['cost_type'] ?? '' ) ),
					esc_html( (string) ( $row['effective_from'] ?? '' ) ),
					esc_html( (string) ( $row['before'] ?? '' ) ),
					esc_html( (string) ( $row['after'] ?? '' ) ),
					$failed ? 'oxyprofit-negative' : '',
					esc_html(
						$failed
							? (string) ( $row['message'] ?? '' )
							: (string) ( $row['outcome'] ?? '' )
					)
				);
			}

			echo '</tbody></table>';

			printf(
				'<p class="description">%s</p>',
				esc_html__(
					'Rows that change nothing are counted above but not listed. Every row that could not be used is listed, whatever its position.',
					'oxyprofit-for-woocommerce'
				)
			);
		}

		echo '</div>';
	}

	// ---------------------------------------------------------------- history.

	/**
	 * Every cost this product has had.
	 *
	 * @return void
	 */
	private function history_tab(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reading a history is a read.
		$product_id   = isset( $_GET['product'] ) ? absint( wp_unslash( $_GET['product'] ) ) : 0;
		$variation_id = isset( $_GET['variation'] ) ? absint( wp_unslash( $_GET['variation'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$type = $this->selected_type();

		if ( 0 === $product_id ) {
			printf( '<p>%s</p>', esc_html__( 'No product named.', 'oxyprofit-for-woocommerce' ) );

			return;
		}

		$title = get_the_title( $variation_id > 0 ? $variation_id : $product_id );

		printf(
			'<h2>%s</h2>',
			esc_html(
				sprintf(
					/* translators: 1: product name, 2: cost type. */
					__( '%1$s — %2$s', 'oxyprofit-for-woocommerce' ),
					'' === $title ? sprintf( '#%d', $product_id ) : $title,
					$this->type_label( $type )
				)
			)
		);

		$intervals = $this->costs->history( $product_id, $variation_id, $type )->intervals();

		if ( array() === $intervals ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html__( 'No cost has ever been recorded for this product.', 'oxyprofit-for-woocommerce' )
			);
		} else {
			echo '<table class="widefat striped oxyprofit-report"><thead><tr>';
			printf( '<th>%s</th>', esc_html__( 'From', 'oxyprofit-for-woocommerce' ) );
			printf( '<th>%s</th>', esc_html__( 'Until', 'oxyprofit-for-woocommerce' ) );
			printf( '<th class="oxyprofit-amount">%s</th>', esc_html__( 'Unit cost', 'oxyprofit-for-woocommerce' ) );
			printf( '<th>%s</th>', esc_html__( 'Set by', 'oxyprofit-for-woocommerce' ) );
			echo '</tr></thead><tbody>';

			foreach ( array_reverse( $intervals ) as $interval ) {
				printf(
					'<tr><td>%s</td><td>%s</td><td class="oxyprofit-amount">%s</td><td>%s</td></tr>',
					esc_html( $interval->effective_from ),
					esc_html( null === $interval->effective_to ? __( 'now', 'oxyprofit-for-woocommerce' ) : $interval->effective_to ),
					esc_html( $interval->cost->to_decimal_string() . ' ' . $interval->cost->currency() ),
					esc_html( $interval->source )
				);
			}

			echo '</tbody></table>';
		}

		printf(
			'<p><a class="button" href="%s">%s</a></p>',
			esc_url(
				add_query_arg(
					array(
						'page' => self::SLUG,
						'tab'  => 'products',
					),
					admin_url( 'admin.php' )
				)
			),
			esc_html__( 'Back to the list', 'oxyprofit-for-woocommerce' )
		);
	}

	// --------------------------------------------------------------- handlers.

	/**
	 * Store the costs typed into the table.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		if ( ! current_user_can( Capabilities::EDIT_COGS ) ) {
			wp_die( esc_html__( 'You are not allowed to change costs.', 'oxyprofit-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::SAVE_ACTION, '_oxyprofit_nonce' );

		$type = CostType::tryFrom(
			isset( $_POST['cost_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['cost_type'] ) ) : ''
		) ?? CostType::COGS;

		$effective = isset( $_POST['effective_from'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['effective_from'] ) ) : '';

		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $effective ) ) {
			$effective = current_time( 'Y-m-d' );
		}

		$currency = get_woocommerce_currency();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is sanitized and validated as money inside the loop; sanitizing the array here would only hide that.
		$posted  = isset( $_POST['cost'] ) && is_array( $_POST['cost'] ) ? wp_unslash( $_POST['cost'] ) : array();
		$user_id = get_current_user_id();

		$saved   = 0;
		$refused = 0;

		foreach ( $posted as $key => $value ) {
			$value = trim( sanitize_text_field( (string) $value ) );

			if ( '' === $value ) {
				continue;
			}

			$ids = explode( ':', (string) $key );

			if ( 2 !== count( $ids ) ) {
				continue;
			}

			$product_id   = (int) $ids[0];
			$variation_id = (int) $ids[1];

			if ( $product_id <= 0 ) {
				continue;
			}

			try {
				$cost = Money::from_decimal_string( $value, $currency );
			} catch ( \InvalidArgumentException $e ) {
				++$refused;

				continue;
			}

			if ( $cost->is_negative() ) {
				++$refused;

				continue;
			}

			$current = $this->costs->history( $product_id, $variation_id, $type )->cost_at( $effective );

			if ( null !== $current && $current->equals( $cost ) ) {
				continue;
			}

			if ( $this->costs->set_cost( $product_id, $variation_id, $type, $cost, $effective, 'manual', $user_id ) ) {
				++$saved;
			} else {
				++$refused;
			}
		}

		$this->redirect_back(
			array(
				'saved'   => $saved,
				'refused' => $refused,
			)
		);
	}

	/**
	 * Read an uploaded cost file, and either describe it or apply it.
	 *
	 * @return void
	 */
	public function handle_import(): void {
		if ( ! current_user_can( Capabilities::EDIT_COGS ) ) {
			wp_die( esc_html__( 'You are not allowed to change costs.', 'oxyprofit-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::IMPORT_ACTION, '_oxyprofit_nonce' );

		$held = isset( $_POST['held'] ) ? sanitize_key( wp_unslash( (string) $_POST['held'] ) ) : '';

		if ( '' !== $held ) {
			$contents = get_transient( $this->file_key( $held ) );

			if ( ! is_string( $contents ) ) {
				$this->redirect_back( array( 'import_error' => 'expired' ) );
			}

			delete_transient( $this->file_key( $held ) );

			$this->finish_import( (string) $contents, false, '' );
		}

		$contents = $this->uploaded_file();

		$preview = isset( $_POST['preview'] )
			&& '1' === sanitize_key( wp_unslash( (string) $_POST['preview'] ) );

		$token = '';

		if ( $preview && strlen( $contents ) <= self::HOLD_BYTES ) {
			$token = wp_generate_password( 20, false, false );

			set_transient( $this->file_key( $token ), $contents, self::HOLD );
		}

		$this->finish_import( $contents, $preview, $token );
	}

	/**
	 * Parse, run and store the outcome, then go back to the page.
	 *
	 * @param string $contents File contents.
	 * @param bool   $preview  Whether this run must change nothing.
	 * @param string $token    Token the held file is under, empty when not held.
	 * @return void
	 */
	private function finish_import( string $contents, bool $preview, string $token ): void {
		$parsed = CostCsvParser::parse( $contents, get_woocommerce_currency(), current_time( 'Y-m-d' ) );

		if ( $parsed->failed() ) {
			$this->redirect_back( array( 'import_message' => rawurlencode( $parsed->error ) ) );
		}

		$outcome = $preview
			? $this->importer->plan( $parsed )
			: $this->importer->apply( $parsed, get_current_user_id() );

		$outcome['preview'] = $preview;
		$outcome['token']   = $token;

		$result = wp_generate_password( 20, false, false );

		set_transient( $this->result_key( $result ), $outcome, self::HOLD );

		$this->redirect_back(
			array(
				'tab'    => 'import',
				'result' => $result,
			)
		);
	}

	/**
	 * The uploaded file's contents, or a redirect explaining why not.
	 *
	 * @return string
	 */
	private function uploaded_file(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The nonce is checked by the caller; each field of the upload is sanitized and validated below, and tmp_name must survive is_uploaded_file().
		$file = isset( $_FILES['cost_file'] ) ? (array) $_FILES['cost_file'] : array();

		$tmp   = isset( $file['tmp_name'] ) ? sanitize_text_field( (string) $file['tmp_name'] ) : '';
		$error = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;

		if ( UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			$this->redirect_back( array( 'import_error' => 'upload' ) );
		}

		if ( (int) ( $file['size'] ?? 0 ) > CostCsvParser::MAX_BYTES ) {
			$this->redirect_back( array( 'import_error' => 'size' ) );
		}

		// The extension is checked, and then the contents are parsed as CSV
		// whatever the file claims to be: a name proves nothing.
		$name = isset( $file['name'] ) ? sanitize_file_name( (string) $file['name'] ) : '';

		if ( ! in_array( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ), array( 'csv', 'txt' ), true ) ) {
			$this->redirect_back( array( 'import_error' => 'type' ) );
		}

		$contents = file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local temporary file, not a remote request.

		return is_string( $contents ) ? $contents : '';
	}

	// --------------------------------------------------------------- plumbing.

	/**
	 * Show what the last action did.
	 *
	 * @return void
	 */
	private function notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reading back a redirect's own arguments.
		$saved   = isset( $_GET['saved'] ) ? absint( wp_unslash( $_GET['saved'] ) ) : 0;
		$refused = isset( $_GET['refused'] ) ? absint( wp_unslash( $_GET['refused'] ) ) : 0;
		$error   = isset( $_GET['import_error'] ) ? sanitize_key( wp_unslash( (string) $_GET['import_error'] ) ) : '';
		$message = isset( $_GET['import_message'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['import_message'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $saved > 0 ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: number of costs. */
						_n( '%s cost saved.', '%s costs saved.', $saved, 'oxyprofit-for-woocommerce' ),
						number_format_i18n( $saved )
					)
				)
			);
		}

		if ( $refused > 0 ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: number of values. */
						_n(
							'%s value was not a cost and was left alone.',
							'%s values were not costs and were left alone.',
							$refused,
							'oxyprofit-for-woocommerce'
						),
						number_format_i18n( $refused )
					)
				)
			);
		}

		$errors = array(
			'upload'  => __( 'The file did not arrive. Check its size against the server upload limit.', 'oxyprofit-for-woocommerce' ),
			'size'    => __( 'The file is too large.', 'oxyprofit-for-woocommerce' ),
			'type'    => __( 'That is not a CSV file.', 'oxyprofit-for-woocommerce' ),
			'expired' => __( 'The held file has expired. Upload it again.', 'oxyprofit-for-woocommerce' ),
		);

		if ( isset( $errors[ $error ] ) ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $errors[ $error ] ) );
		}

		if ( '' !== $message ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( rawurldecode( $message ) ) );
		}
	}

	/**
	 * Go back to the screen with a message.
	 *
	 * @param array<string, string|int> $args Query arguments to carry.
	 * @return never
	 */
	private function redirect_back( array $args ): never {
		$url = add_query_arg(
			array_merge( array( 'page' => self::SLUG ), $args ),
			admin_url( 'admin.php' )
		);

		wp_safe_redirect( $url );

		exit;
	}

	/**
	 * Where a held file lives.
	 *
	 * The key includes the user id, so one administrator's upload can never be
	 * applied from another's session.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	private function file_key( string $token ): string {
		return 'oxyprofit_costfile_' . get_current_user_id() . '_' . $token;
	}

	/**
	 * Where a stored outcome lives.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	private function result_key( string $token ): string {
		return 'oxyprofit_costresult_' . get_current_user_id() . '_' . $token;
	}

	/**
	 * The link to a product's cost history.
	 *
	 * @param int $product_id   Parent product.
	 * @param int $variation_id Variation, 0 for none.
	 * @return string
	 */
	private function history_link( int $product_id, int $variation_id ): string {
		return sprintf(
			' <a class="oxyprofit-history" href="%s">%s</a>',
			esc_url(
				add_query_arg(
					array(
						'page'      => self::SLUG,
						'tab'       => 'history',
						'product'   => $product_id,
						'variation' => $variation_id,
						'cost_type' => $this->selected_type()->value,
					),
					admin_url( 'admin.php' )
				)
			),
			esc_html__( 'history', 'oxyprofit-for-woocommerce' )
		);
	}

	/**
	 * Which cost type the screen is showing.
	 *
	 * @return CostType
	 */
	private function selected_type(): CostType {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Choosing a cost type is a read.
		$asked = isset( $_GET['cost_type'] ) ? sanitize_key( wp_unslash( (string) $_GET['cost_type'] ) ) : '';

		return CostType::tryFrom( $asked ) ?? CostType::COGS;
	}

	/**
	 * Which date the costs are read at.
	 *
	 * @return string
	 */
	private function selected_date(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Choosing a date is a read.
		$asked = isset( $_GET['on'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['on'] ) ) : '';

		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $asked ) ? $asked : current_time( 'Y-m-d' );
	}

	/**
	 * What the user searched for.
	 *
	 * @return string
	 */
	private function selected_search(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Searching is a read.
		return isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) ) : '';
	}

	/**
	 * Which rows to show.
	 *
	 * @return string
	 */
	private function selected_filter(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Filtering is a read.
		$asked = isset( $_GET['show'] ) ? sanitize_key( wp_unslash( (string) $_GET['show'] ) ) : '';

		return in_array(
			$asked,
			array( CatalogueRepository::ALL, CatalogueRepository::MISSING, CatalogueRepository::SET ),
			true
		) ? $asked : CatalogueRepository::ALL;
	}

	/**
	 * Which page of the list.
	 *
	 * @return int
	 */
	private function current_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Paging is a read.
		return max( 1, isset( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1 );
	}

	/**
	 * The URL of the screen as it is now.
	 *
	 * @return string
	 */
	private function current_url(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Rebuilding the current screen's own address.
		$args = array(
			'page'      => self::SLUG,
			'cost_type' => $this->selected_type()->value,
			'on'        => $this->selected_date(),
			's'         => $this->selected_search(),
			'show'      => $this->selected_filter(),
			'paged'     => $this->current_page(),
		);

		return add_query_arg( $args, admin_url( 'admin.php' ) );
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
					/* translators: %s: number of products. */
					_n( '%s product', '%s products', $total, 'oxyprofit-for-woocommerce' ),
					number_format_i18n( $total )
				)
			),
			wp_kses_post( is_array( $links ) ? implode( ' ', $links ) : (string) $links )
		);
	}

	/**
	 * A cost type in the merchant's words.
	 *
	 * @param CostType $type Cost type.
	 * @return string
	 */
	private function type_label( CostType $type ): string {
		return match ( $type ) {
			CostType::COGS        => __( 'Cost of goods', 'oxyprofit-for-woocommerce' ),
			CostType::PACKAGING   => __( 'Packaging', 'oxyprofit-for-woocommerce' ),
			CostType::FULFILLMENT => __( 'Fulfillment', 'oxyprofit-for-woocommerce' ),
			CostType::OTHER       => __( 'Other', 'oxyprofit-for-woocommerce' ),
		};
	}

	/**
	 * A price as minor units, or null when there is none.
	 *
	 * @param string $price    Price as WooCommerce stores it.
	 * @param string $currency Store currency.
	 * @return int|null
	 */
	private function price_minor( string $price, string $currency ): ?int {
		if ( '' === $price ) {
			return null;
		}

		try {
			return Money::from_decimal_string( $price, $currency )->minor();
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * The margin a cost leaves on a price.
	 *
	 * @param int|null $price Price in minor units.
	 * @param int|null $cost  Cost in minor units.
	 * @return string
	 */
	private function margin( ?int $price, ?int $cost ): string {
		if ( null === $price || null === $cost || $price <= 0 ) {
			return '—';
		}

		return number_format_i18n( Money::divide_round_half_up( ( $price - $cost ) * 1000, $price ) / 10, 1 ) . '%';
	}
}
