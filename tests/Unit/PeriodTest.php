<?php
/**
 * Period arithmetic.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use InvalidArgumentException;
use Oxysoft\OxyProfit\Domain\Period;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( Period::class )]
final class PeriodTest extends TestCase {

	public function test_last_days_includes_today(): void {
		$period = Period::last_days( 7, '2026-08-11' );

		$this->assertSame( '2026-08-05', $period->from, 'today and the six before it' );
		$this->assertSame( '2026-08-11', $period->to );
		$this->assertSame( 7, $period->length() );
	}

	public function test_a_single_day_has_length_one(): void {
		$period = new Period( '2026-08-11', '2026-08-11' );

		$this->assertSame( 1, $period->length() );
	}

	public function test_the_previous_period_has_the_same_length(): void {
		$period   = Period::last_days( 30, '2026-08-11' );
		$previous = $period->previous();

		$this->assertSame( $period->length(), $previous->length() );
		$this->assertSame( '2026-07-12', $previous->to, 'ends the day before this one starts' );
		$this->assertSame( '2026-06-13', $previous->from );
	}

	/**
	 * A calendar-month comparison would make March look better than February
	 * for no reason other than March being longer.
	 */
	public function test_comparison_is_by_length_not_by_calendar(): void {
		$march    = Period::month( '2026-03-15' );
		$previous = $march->previous();

		$this->assertSame( 31, $march->length() );
		$this->assertSame( 31, $previous->length(), 'not February, which is shorter' );
		$this->assertSame( '2026-02-28', $previous->to );
	}

	public function test_month_covers_the_whole_calendar_month(): void {
		$february = Period::month( '2026-02-07' );

		$this->assertSame( '2026-02-01', $february->from );
		$this->assertSame( '2026-02-28', $february->to );
		$this->assertSame( 28, $february->length() );
	}

	public function test_it_knows_about_leap_years(): void {
		$february = Period::month( '2024-02-07' );

		$this->assertSame( '2024-02-29', $february->to );
		$this->assertSame( 29, $february->length() );
	}

	public function test_a_period_crossing_a_month_end_counts_correctly(): void {
		$period = Period::last_days( 5, '2026-03-02' );

		$this->assertSame( '2026-02-26', $period->from );
		$this->assertSame( 5, $period->length() );
	}

	/**
	 * Found by this test: strtotime() without an explicit time and zone uses
	 * the server's current time of day, so the same comparison run in the
	 * evening landed a day earlier than one run in the morning.
	 */
	public function test_the_same_range_last_year(): void {
		$period = new Period( '2026-08-01', '2026-08-31' );
		$year   = $period->last_year();

		$this->assertSame( '2025-08-01', $year->from );
		$this->assertSame( '2025-08-31', $year->to );
	}

	public function test_last_year_does_not_depend_on_the_time_of_day(): void {
		$original = date_default_timezone_get();

		try {
			foreach ( array( 'UTC', 'Pacific/Kiritimati', 'Pacific/Niue' ) as $zone ) {
				date_default_timezone_set( $zone );

				$year = ( new Period( '2026-08-01', '2026-08-31' ) )->last_year();

				$this->assertSame( '2025-08-01', $year->from, 'in ' . $zone );
			}
		} finally {
			date_default_timezone_set( $original );
		}
	}

	public function test_days_lists_every_day_so_a_chart_has_no_gaps(): void {
		$days = Period::last_days( 3, '2026-08-11' )->days();

		$this->assertSame( array( '2026-08-09', '2026-08-10', '2026-08-11' ), $days );
	}

	public function test_days_crosses_a_year_end(): void {
		$days = ( new Period( '2025-12-30', '2026-01-02' ) )->days();

		$this->assertSame( array( '2025-12-30', '2025-12-31', '2026-01-01', '2026-01-02' ), $days );
	}

	public function test_contains(): void {
		$period = new Period( '2026-08-01', '2026-08-31' );

		$this->assertTrue( $period->contains( '2026-08-01' ) );
		$this->assertTrue( $period->contains( '2026-08-31' ) );
		$this->assertFalse( $period->contains( '2026-07-31' ) );
		$this->assertFalse( $period->contains( '2026-09-01' ) );
	}

	public function test_it_rejects_a_backwards_range(): void {
		$this->expectException( InvalidArgumentException::class );

		new Period( '2026-08-31', '2026-08-01' );
	}

	public function test_it_rejects_a_date_that_does_not_exist(): void {
		$this->expectException( InvalidArgumentException::class );

		new Period( '2026-02-30', '2026-03-01' );
	}

	public function test_it_rejects_something_that_is_not_a_date(): void {
		$this->expectException( InvalidArgumentException::class );

		new Period( 'last tuesday', '2026-03-01' );
	}
}
