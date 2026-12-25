<?php
/**
 * CSV downloads.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Export;

use Oxysoft\OxyProfit\Domain\CostType;
use Oxysoft\OxyProfit\Domain\Currency;
use Oxysoft\OxyProfit\Domain\Period;
use Oxysoft\OxyProfit\Import\CostCsvParser;
use Oxysoft\OxyProfit\Persistence\CatalogueRepository;
use Oxysoft\OxyProfit\Persistence\ReportRepository;
use Oxysoft\OxyProfit\Support\Capabilities;

/**
 * Serves a report as a file.
 *
 * Three gates before a single row is read: the user must be logged in with the
 * export capability, the request must carry a valid nonce, and the report name
 * must be one this class knows. A download that leaks a store's cost structure
 * is the worst thing this plugin could do, so the checks come first and the
 * query second.
 *
 * See docs/security.md sections 3 and 5.
 */
final class CsvExporter {

	/**
	 * The admin-post action.
	 */
	public const ACTION = 'oxyprofit_export';

	/**
	 * How long the rate-limit window lasts, in seconds.
	 */
	private const WINDOW = 300;

	/**
	 * Most catalogue rows in one cost file.
	 *
	 * The same ceiling the importer accepts: a template that cannot be uploaded
	 * again is not a template.
	 */
	private const COST_ROWS = CostCsvParser::MAX_ROWS;

	/**
	 * Take the repositories the exports read from.
	 *
	 * @param ReportRepository         $reports   Aggregate queries.
	 * @param CatalogueRepository|null $catalogue Products next to their costs.
	 */
	public function __construct(
		private readonly ReportRepository $reports,
		private readonly ?CatalogueRepository $catalogue = null
	) {
	}

	/**
	 * Columns that say what something cost.
	 *
	 * A user can hold the export capability without being allowed to see the
	 * cost structure, and a download is exactly where that distinction would be
	 * quietly lost. These columns are dropped from the file when it is.
	 *
	 * @var list<string>
	 */
	private const COST_COLUMNS = array(
		'cost_of_goods',
		'shipping_cost',
		'payment_fee',
		'cost_written_back',
	);

	/**
	 * The reports this plugin builds itself.
	 *
	 * @var list<string>
	 */
	private const OWN = array( 'orders', 'products', 'categories', 'refunds', 'costs' );

	/**
	 * The reports that can be exported.
	 *
	 * @return list<string>
	 */
	public static function reports(): array {
		/**
		 * Filters the names of the reports an add-on can export.
		 *
		 * A name has to survive sanitize_key(). The table itself is asked for
		 * through `oxyprofit_export_table`, after the nonce, the capability and
		 * the rate limit have been checked here.
		 *
		 * @since 0.2.0
		 *
		 * @param list<string> $reports Extra report names.
		 */
		$extra = (array) apply_filters( 'oxyprofit_export_reports', array() );

		$extra = array_filter(
			$extra,
			static fn ( $name ): bool => is_string( $name ) && '' !== $name && sanitize_key( $name ) === $name
		);

		return array_values( array_unique( array_merge( self::OWN, $extra ) ) );
	}

	/**
	 * What a report needs beyond the export capability.
	 *
	 * The cost list is not a report with a few cost columns in it — it is the
	 * store's whole cost structure, so it needs the capability that governs
	 * seeing costs at all.
	 *
	 * @param string $report Report name.
	 * @return string Capability, or an empty string when nothing extra is needed.
	 */
	private static function extra_capability( string $report ): string {
		return 'costs' === $report ? Capabilities::VIEW_COGS : '';
	}

	/**
	 * Register the handler.
	 *
	 * Only the logged-in variant: there is no such thing as an anonymous export
	 * of a store's margins.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The URL that downloads a report.
	 *
	 * @param string $report One of {@see self::reports()}.
	 * @param Period $period Range to export.
	 * @return string
	 */
	public static function url( string $report, Period $period ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'report' => $report,
					'from'   => $period->from,
					'to'     => $period->to,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION,
			'_oxyprofit_nonce'
		);
	}

	/**
	 * Check, build, send.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! current_user_can( Capabilities::EXPORT_DATA ) ) {
			wp_die( esc_html__( 'You are not allowed to export data.', 'oxyprofit-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION, '_oxyprofit_nonce' );

		$report = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( (string) $_GET['report'] ) ) : '';

		if ( ! in_array( $report, self::reports(), true ) ) {
			wp_die( esc_html__( 'Unknown report.', 'oxyprofit-for-woocommerce' ), '', array( 'response' => 400 ) );
		}

		$extra = self::extra_capability( $report );

		if ( '' !== $extra && ! current_user_can( $extra ) ) {
			wp_die( esc_html__( 'You are not allowed to export this.', 'oxyprofit-for-woocommerce' ), '', array( 'response' => 403 ) );
		}

		$period = $this->requested_period();

		if ( null === $period ) {
			wp_die( esc_html__( 'That is not a date range.', 'oxyprofit-for-woocommerce' ), '', array( 'response' => 400 ) );
		}

		if ( ! self::within_rate_limit( get_current_user_id() ) ) {
			wp_die(
				esc_html__( 'Too many exports in a short time. Try again in a few minutes.', 'oxyprofit-for-woocommerce' ),
				'',
				array( 'response' => 429 )
			);
		}

		$this->send(
			CsvWriter::filename( $report . '-' . $period->from . '-to-' . $period->to, $period->to ),
			$this->file( $report, $period )
		);
	}

	/**
	 * The file a download would contain.
	 *
	 * Separate from {@see self::handle()} so that the content can be checked
	 * without a request: handle() ends in exit, which is untestable by
	 * construction. The gates live in handle(); what this returns still respects
	 * the current user's right to see costs, because that is a property of the
	 * file and not of the request.
	 *
	 * @param string $report One of {@see self::reports()}.
	 * @param Period $period Range to export.
	 * @return string
	 */
	public function file( string $report, Period $period ): string {
		if ( ! in_array( $report, self::reports(), true ) ) {
			return '';
		}

		$extra = self::extra_capability( $report );

		if ( '' !== $extra && ! current_user_can( $extra ) ) {
			return '';
		}

		$table = $this->build( $report, $period );

		if ( ! current_user_can( Capabilities::VIEW_COSTS ) && ! current_user_can( Capabilities::VIEW_COGS ) ) {
			$table = self::without( $table, array_merge( self::COST_COLUMNS, $table['costs'] ?? array() ) );
		}

		return CsvWriter::file( $table['header'], $table['rows'] );
	}

	/**
	 * Count this export against a per-user ceiling.
	 *
	 * A report of every order in a year is not a cheap query, and an account that
	 * has been taken over is exactly the account that would ask for it in a loop.
	 * The window is short and the ceiling generous: it stops a script, not a
	 * merchant clicking through the tabs.
	 *
	 * @param int $user_id Who is asking.
	 * @return bool Whether the export may proceed.
	 */
	private static function within_rate_limit( int $user_id ): bool {
		$key   = 'oxyprofit_exports_' . $user_id;
		$count = (int) get_transient( $key );

		/**
		 * Filters how many exports one user may take in five minutes.
		 *
		 * @since 0.1.0
		 *
		 * @param int $ceiling Exports allowed per window.
		 * @param int $user_id Who is asking.
		 */
		$ceiling = (int) apply_filters( 'oxyprofit_export_rate_limit', 30, $user_id );

		if ( $ceiling > 0 && $count >= $ceiling ) {
			return false;
		}

		// The window restarts on the first request after it expires, which is
		// enough here: this is an abuse ceiling, not a billing meter.
		set_transient( $key, $count + 1, self::WINDOW );

		return true;
	}

	/**
	 * The range asked for, or null when it is not one.
	 *
	 * @return Period|null
	 */
	private function requested_period(): ?Period {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The nonce is checked by the caller before this runs.
		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['from'] ) ) : '';
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['to'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		try {
			return new Period( $from, $to );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * Build one report's header and rows.
	 *
	 * @param string $report Report name, already checked against the allowlist.
	 * @param Period $period Range to export.
	 * @return array{header: list<string>, rows: list<list<string|int|null>>, costs?: list<string>}
	 */
	private function build( string $report, Period $period ): array {
		$decimals = Currency::exponent( get_woocommerce_currency() );

		$money = static fn ( $minor ): string => CsvWriter::money( (int) $minor, $decimals );

		switch ( $report ) {
			case 'orders':
				$rows = array();

				foreach ( $this->reports->orders( $period, 5000 ) as $row ) {
					$rows[] = array(
						(int) $row['order_id'],
						(string) $row['order_date_local'],
						(string) $row['status'],
						(string) $row['payment_method'],
						(string) $row['country'],
						$money( $row['net_revenue_minor'] ),
						$money( $row['product_cost_minor'] ),
						$money( $row['shipping_cost_minor'] ),
						$money( $row['gateway_fee_minor'] ),
						$money( $row['refund_total_minor'] ),
						$money( $row['contribution_profit_minor'] ),
						null === $row['margin_bp'] ? '' : CsvWriter::money( (int) $row['margin_bp'], 2 ),
						(string) $row['flags'],
					);
				}

				return array(
					'header' => array(
						'order',
						'date',
						'status',
						'gateway',
						'country',
						'net_revenue',
						'cost_of_goods',
						'shipping_cost',
						'payment_fee',
						'refunds',
						'contribution_profit',
						'margin_percent',
						'flags',
					),
					'rows'   => $rows,
				);

			case 'products':
				$rows = array();

				foreach ( $this->reports->products( $period, 100 ) as $row ) {
					$id = (int) ( $row['variation_id'] > 0 ? $row['variation_id'] : $row['product_id'] );

					$rows[] = array(
						$id,
						get_the_title( $id ),
						(string) $row['units'],
						$money( $row['revenue'] ),
						$money( $row['cost'] ),
						$money( $row['profit'] ),
					);
				}

				return array(
					'header' => array( 'id', 'product', 'units', 'net_revenue', 'cost_of_goods', 'contribution_profit' ),
					'rows'   => $rows,
				);

			case 'categories':
				$rows = array();

				foreach ( $this->reports->categories( $period ) as $row ) {
					$term = get_term( (int) $row['category_id'] );

					$rows[] = array(
						(int) $row['category_id'],
						$term instanceof \WP_Term ? $term->name : '',
						(string) $row['units'],
						$money( $row['revenue'] ),
						$money( $row['cost'] ),
						$money( $row['profit'] ),
					);
				}

				return array(
					'header' => array( 'id', 'category', 'units', 'net_revenue', 'cost_of_goods', 'contribution_profit' ),
					'rows'   => $rows,
				);

			case 'costs':
				return $this->cost_template( $period->to );

			case 'refunds':
				$rows = array();

				foreach ( $this->reports->refunded_orders( $period, 5000 ) as $row ) {
					$rows[] = array(
						(int) $row['order_id'],
						(string) $row['order_date_local'],
						$money( $row['gross_revenue_minor'] ),
						$money( $row['refund_total_minor'] ),
						$money( $row['cogs_recovery_minor'] ),
						$money( $row['contribution_profit_minor'] ),
					);
				}

				return array(
					'header' => array( 'order', 'date', 'revenue', 'refunded', 'cost_written_back', 'contribution_profit' ),
					'rows'   => $rows,
				);

			default:
				return $this->extension_table( $report, $period );
		}
	}

	/**
	 * A table built by an add-on.
	 *
	 * What comes back is checked rather than trusted. A row that does not match
	 * the header would shift every figure after the gap into the wrong column,
	 * and a shifted column in a file about money is worse than no file.
	 *
	 * @param string $report Report name.
	 * @param Period $period Range to export.
	 * @return array{header: list<string>, rows: list<list<string|int|null>>, costs: list<string>}
	 */
	private function extension_table( string $report, Period $period ): array {
		/**
		 * Filters the table behind a report added through `oxyprofit_export_reports`.
		 *
		 * Return an array with `header` (column titles), `rows` (one list per row,
		 * in the order of the header, amounts already through CsvWriter::money())
		 * and `costs`: the titles of the columns that say what something cost.
		 * Those are dropped for a user who may export but may not see costs.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, mixed>|null $table  The table, null until someone builds it.
		 * @param string                    $report Report name.
		 * @param Period                    $period Range to export.
		 */
		$table = apply_filters( 'oxyprofit_export_table', null, $report, $period );

		$built = array(
			'header' => array(),
			'rows'   => array(),
			'costs'  => array(),
		);

		if ( ! is_array( $table ) || ! is_array( $table['header'] ?? null ) || ! is_array( $table['rows'] ?? null ) ) {
			return $built;
		}

		$built['header'] = array_values( array_map( 'strval', $table['header'] ) );
		$built['costs']  = array_values( array_map( 'strval', (array) ( $table['costs'] ?? array() ) ) );

		foreach ( $table['rows'] as $row ) {
			if ( is_array( $row ) && count( $row ) === count( $built['header'] ) ) {
				$built['rows'][] = array_values( $row );
			}
		}

		return $built;
	}

	/**
	 * The catalogue with its costs, in the shape the importer reads back.
	 *
	 * Products with no cost are included with the cost column empty: the file is
	 * meant to be opened, filled in and uploaded again, and the rows that need
	 * filling in are exactly the ones a "costs we already know" export would
	 * leave out.
	 *
	 * @param string $date Date the costs must be valid on.
	 * @return array{header: list<string>, rows: list<list<string|int|null>>}
	 */
	private function cost_template( string $date ): array {
		$header = CostCsvParser::template_header();

		if ( ! $this->catalogue instanceof CatalogueRepository ) {
			return array(
				'header' => $header,
				'rows'   => array(),
			);
		}

		$rows = array();

		foreach ( $this->catalogue->page( $date, CostType::COGS, '', CatalogueRepository::ALL, self::COST_ROWS ) as $row ) {
			$variation = 'product_variation' === $row['post_type'];
			$own       = null === $row['own_cost'] ? null : (int) $row['own_cost'];
			$currency  = (string) ( $row['own_currency'] ?? '' );

			$rows[] = array(
				(string) $row['sku'],
				$variation ? (int) $row['post_parent'] : (int) $row['post_id'],
				$variation ? (int) $row['post_id'] : 0,
				CostType::COGS->value,
				// An inherited cost is left blank on purpose: writing the parent's
				// figure on the variation's row would turn an inheritance into an
				// override the moment the file was uploaded again.
				null === $own ? '' : CsvWriter::money( $own, Currency::exponent( $currency ) ),
				null === $own ? '' : $currency,
				null === $own ? '' : (string) $row['own_from'],
			);
		}

		return array(
			'header' => $header,
			'rows'   => $rows,
		);
	}

	/**
	 * Drop named columns from a built table.
	 *
	 * @param array{header: list<string>, rows: list<list<string|int|null>>, costs?: list<string>} $table  Built report.
	 * @param list<string>                                                                         $remove Column titles to drop.
	 * @return array{header: list<string>, rows: list<list<string|int|null>>}
	 */
	private static function without( array $table, array $remove ): array {
		$keep = array();

		foreach ( $table['header'] as $index => $title ) {
			if ( ! in_array( $title, $remove, true ) ) {
				$keep[] = $index;
			}
		}

		if ( count( $keep ) === count( $table['header'] ) ) {
			return $table;
		}

		$rows = array();

		foreach ( $table['rows'] as $row ) {
			$kept = array();

			foreach ( $keep as $index ) {
				$kept[] = $row[ $index ] ?? '';
			}

			$rows[] = $kept;
		}

		$header = array();

		foreach ( $keep as $index ) {
			$header[] = $table['header'][ $index ];
		}

		return array(
			'header' => $header,
			'rows'   => $rows,
		);
	}

	/**
	 * Send the file and stop.
	 *
	 * @param string $filename Name to offer.
	 * @param string $body     File contents.
	 * @return void
	 */
	private function send( string $filename, string $body ): void {
		nocache_headers();

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $body ) );
		// Without this a browser that sniffs content could decide a CSV full of
		// HTML-looking text is a page worth rendering.
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A CSV body: every cell is escaped by CsvWriter, and HTML escaping here would corrupt the file.
		echo $body;

		exit;
	}
}
