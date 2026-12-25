<?php
/**
 * How a report is drawn.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Admin;

use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Support\Capabilities;

/**
 * The table every report tab is made of.
 *
 * Public, and part of what an add-on may rely on: a tab added through
 * `oxyprofit_report_tabs` draws its rows with this, so that an amount, a margin
 * and a loss look the same whoever wrote the tab — and so that nobody has to
 * write the margin formula a second time.
 *
 * See docs/architecture.md section 8.
 */
final class ReportTable {

	/**
	 * Whether the current user may see what things cost.
	 *
	 * @return bool
	 */
	public static function may_see_costs(): bool {
		return current_user_can( Capabilities::VIEW_COSTS ) || current_user_can( Capabilities::VIEW_COGS );
	}

	/**
	 * Open a table.
	 *
	 * @param list<string> $header Column titles.
	 * @param list<int>    $left   Indexes that are not amounts.
	 * @return void
	 */
	public static function open( array $header, array $left ): void {
		echo '<table class="widefat striped oxyprofit-report"><thead><tr>';

		foreach ( $header as $index => $title ) {
			printf(
				'<th%s>%s</th>',
				in_array( $index, $left, true ) ? '' : ' class="oxyprofit-amount"',
				esc_html( $title )
			);
		}

		echo '</tr></thead><tbody>';
	}

	/**
	 * Write one row.
	 *
	 * @param list<string> $cells Cells, already escaped by the caller.
	 * @param list<int>    $left  Indexes that are not amounts.
	 * @return void
	 */
	public static function row( array $cells, array $left ): void {
		echo '<tr>';

		foreach ( $cells as $index => $cell ) {
			printf(
				'<td%s>%s</td>',
				in_array( $index, $left, true ) ? '' : ' class="oxyprofit-amount"',
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each cell is escaped where it is built; it carries markup (links, coloured amounts) that escaping here would print as text.
				wp_kses_post( $cell )
			);
		}

		echo '</tr>';
	}

	/**
	 * Close a table.
	 *
	 * @return void
	 */
	public static function close(): void {
		echo '</tbody></table>';
	}

	/**
	 * Say there is nothing to show.
	 *
	 * @return void
	 */
	public static function nothing(): void {
		printf(
			'<div class="notice notice-info inline"><p>%s</p></div>',
			esc_html__( 'Nothing in this range yet.', 'oxyprofit-for-woocommerce' )
		);
	}

	/**
	 * Format an amount, coloured by sign.
	 *
	 * @param int    $minor    Signed amount in minor units.
	 * @param string $currency Reporting currency.
	 * @return string
	 */
	public static function money( int $minor, string $currency ): string {
		$class = $minor < 0 ? ' class="oxyprofit-negative"' : '';

		return sprintf(
			'<span%s>%s</span>',
			$class,
			wc_price( (float) Money::from_minor( $minor, $currency )->to_decimal_string(), array( 'currency' => $currency ) )
		);
	}

	/**
	 * A margin, or a dash when there is nothing to measure against.
	 *
	 * @param int $profit  Contribution profit.
	 * @param int $revenue Net revenue.
	 * @return string
	 */
	public static function margin( int $profit, int $revenue ): string {
		if ( $revenue <= 0 ) {
			return '—';
		}

		return number_format_i18n( Money::divide_round_half_up( $profit * 10000, $revenue ) / 100, 1 ) . '%';
	}
}
