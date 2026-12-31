<?php
/**
 * A range of days, and the range before it.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The domain is framework-free: esc_html() does not exist here. These messages are for developers, and the one place that shows one to a user, the cost import report, escapes it on output.

/**
 * What "last 30 days" means, decided once.
 *
 * There is no clock in here: today is passed in. A report that quietly used the
 * server's idea of now would be untestable and would disagree with itself
 * across a midnight.
 */
final class Period {

	/**
	 * Seconds in a day.
	 *
	 * Spelled out rather than using WordPress's DAY_IN_SECONDS: this layer has
	 * no WordPress in it, which is what lets the unit suite run without loading
	 * one.
	 */
	private const DAY = 86400;

	/**
	 * Inclusive first day, "Y-m-d".
	 *
	 * @var string
	 */
	public readonly string $from;

	/**
	 * Inclusive last day, "Y-m-d".
	 *
	 * @var string
	 */
	public readonly string $to;

	/**
	 * Build a range.
	 *
	 * @param string $from Inclusive first day, "Y-m-d".
	 * @param string $to   Inclusive last day, "Y-m-d".
	 * @throws InvalidArgumentException When a date is malformed or the range is backwards.
	 */
	public function __construct( string $from, string $to ) {
		if ( ! self::is_date( $from ) || ! self::is_date( $to ) ) {
			throw new InvalidArgumentException( sprintf( 'Not a date range: %s to %s.', $from, $to ) );
		}

		if ( $to < $from ) {
			throw new InvalidArgumentException( sprintf( 'Range ends (%s) before it starts (%s).', $to, $from ) );
		}

		$this->from = $from;
		$this->to   = $to;
	}

	/**
	 * The last N days, ending today.
	 *
	 * Inclusive of today, so "last 7 days" is today and the six before it, which
	 * is what a merchant means by it.
	 *
	 * @param int    $days  How many days.
	 * @param string $today Today, "Y-m-d".
	 * @return self
	 */
	public static function last_days( int $days, string $today ): self {
		$days = max( 1, $days );

		return new self( self::shift( $today, -( $days - 1 ) ), $today );
	}

	/**
	 * The calendar month containing a date.
	 *
	 * @param string $date Any day in the month, "Y-m-d".
	 * @return self
	 * @throws InvalidArgumentException When the date is malformed.
	 */
	public static function month( string $date ): self {
		if ( ! self::is_date( $date ) ) {
			throw new InvalidArgumentException( sprintf( 'Not a date: %s.', $date ) );
		}

		$first = substr( $date, 0, 8 ) . '01';
		$last  = gmdate( 'Y-m-t', (int) strtotime( $first . ' 00:00:00 UTC' ) );

		return new self( $first, $last );
	}

	/**
	 * How many days the range covers, both ends included.
	 *
	 * @return int
	 */
	public function length(): int {
		$from = (int) strtotime( $this->from . ' 00:00:00 UTC' );
		$to   = (int) strtotime( $this->to . ' 00:00:00 UTC' );

		return (int) round( ( $to - $from ) / self::DAY ) + 1;
	}

	/**
	 * The range of the same length immediately before this one.
	 *
	 * Same length rather than the same calendar period: comparing 31 days
	 * against 28 makes March look better than February for no reason.
	 *
	 * @return self
	 */
	public function previous(): self {
		$length = $this->length();

		return new self(
			self::shift( $this->from, -$length ),
			self::shift( $this->from, -1 )
		);
	}

	/**
	 * The same range one year earlier.
	 *
	 * @return self
	 */
	public function last_year(): self {
		// Anchored to UTC midnight. Without the time and the zone, strtotime()
		// uses the current time of day in the server's zone, and a comparison
		// run in the evening lands a day earlier than one run in the morning.
		return new self(
			gmdate( 'Y-m-d', (int) strtotime( $this->from . ' 00:00:00 UTC -1 year' ) ),
			gmdate( 'Y-m-d', (int) strtotime( $this->to . ' 00:00:00 UTC -1 year' ) )
		);
	}

	/**
	 * Whether a day falls inside the range.
	 *
	 * @param string $date Day to test.
	 * @return bool
	 */
	public function contains( string $date ): bool {
		return $date >= $this->from && $date <= $this->to;
	}

	/**
	 * Every day in the range, in order.
	 *
	 * Used to fill gaps: a day with no orders has no aggregate row, and a chart
	 * that skipped it would draw a shorter month.
	 *
	 * @return list<string>
	 */
	public function days(): array {
		$days = array();
		$day  = $this->from;

		while ( $day <= $this->to ) {
			$days[] = $day;
			$day    = self::shift( $day, 1 );
		}

		return $days;
	}

	/**
	 * Move a date by a number of days.
	 *
	 * @param string $date Starting day, "Y-m-d".
	 * @param int    $days Days to add; negative moves back.
	 * @return string
	 */
	private static function shift( string $date, int $days ): string {
		return gmdate( 'Y-m-d', (int) strtotime( $date . ' 00:00:00 UTC' ) + ( $days * self::DAY ) );
	}

	/**
	 * Whether a string is a real calendar date.
	 *
	 * @param string $date Candidate.
	 * @return bool
	 */
	private static function is_date( string $date ): bool {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts ) ) {
			return false;
		}

		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}
}
