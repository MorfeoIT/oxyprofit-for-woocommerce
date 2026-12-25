<?php
/**
 * The date range every screen is filtered by.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Admin;

use Oxysoft\OxyProfit\Domain\Period;

/**
 * One range control, shared by the dashboard and the reports.
 *
 * Two screens offering different ranges, or reading the same query argument
 * differently, is the kind of thing nobody notices until two pages disagree
 * about the same week.
 */
final class RangePicker {

	/**
	 * The ranges offered, and how long each is.
	 *
	 * The keys are prefixed because PHP turns a numeric string key into an
	 * integer, and a lookup that quietly coerces is a lookup waiting to be
	 * misread.
	 *
	 * @var array<string, int>
	 */
	public const RANGES = array(
		'd7'   => 7,
		'd30'  => 30,
		'd90'  => 90,
		'd365' => 365,
	);

	/**
	 * The default range.
	 */
	public const FALLBACK = 'd30';

	/**
	 * Which range key the request asked for.
	 *
	 * @return string A key of {@see self::RANGES}, always.
	 */
	public static function key(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Choosing a date range is a read, not a change; there is nothing to forge.
		$asked = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( (string) $_GET['range'] ) ) : self::FALLBACK;

		return isset( self::RANGES[ $asked ] ) ? $asked : self::FALLBACK;
	}

	/**
	 * The period the request asked for.
	 *
	 * @return Period
	 */
	public static function selected(): Period {
		return Period::last_days( self::RANGES[ self::key() ], current_time( 'Y-m-d' ) );
	}

	/**
	 * Draw the buttons.
	 *
	 * @param string                $page   Admin page slug to link back to.
	 * @param Period                $period The range in use.
	 * @param array<string, string> $extra  Query arguments to carry across, such as the open tab.
	 * @return void
	 */
	public static function render( string $page, Period $period, array $extra = array() ): void {
		$labels = array(
			'd7'   => __( 'Last 7 days', 'oxyprofit-for-woocommerce' ),
			'd30'  => __( 'Last 30 days', 'oxyprofit-for-woocommerce' ),
			'd90'  => __( 'Last 90 days', 'oxyprofit-for-woocommerce' ),
			'd365' => __( 'Last 12 months', 'oxyprofit-for-woocommerce' ),
		);

		$current = self::key();

		echo '<p class="oxyprofit-ranges">';

		foreach ( $labels as $key => $label ) {
			$url = add_query_arg(
				array_merge(
					$extra,
					array(
						'page'  => $page,
						'range' => $key,
					)
				),
				admin_url( 'admin.php' )
			);

			printf(
				'<a class="button %1$s" href="%2$s">%3$s</a> ',
				$key === $current ? 'button-primary' : '',
				esc_url( $url ),
				esc_html( $label )
			);
		}

		printf(
			'<span class="oxyprofit-dates">%s</span></p>',
			esc_html( sprintf( '%s → %s', $period->from, $period->to ) )
		);
	}
}
