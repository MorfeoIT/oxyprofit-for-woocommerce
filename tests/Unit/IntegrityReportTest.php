<?php
/**
 * Reading a health report.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Domain\IntegrityReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( IntegrityReport::class )]
final class IntegrityReportTest extends TestCase {

	public function test_a_store_with_nothing_wrong_is_healthy_and_clean(): void {
		$report = IntegrityReport::start()
			->with( 'events_match_orders', true )
			->with( 'daily_totals_match_events', true );

		$this->assertTrue( $report->is_healthy() );
		$this->assertTrue( $report->is_clean() );
		$this->assertSame( 0, $report->affected() );
		$this->assertCount( 2, $report->checks() );
	}

	public function test_a_broken_invariant_makes_the_store_unhealthy(): void {
		$report = IntegrityReport::start()
			->with( 'events_match_orders', false, 3, array( '101', '102', '103' ) );

		$this->assertFalse( $report->is_healthy() );
		$this->assertSame( 3, $report->affected() );
		$this->assertCount( 1, $report->failures() );
		$this->assertSame( array( '101', '102', '103' ), $report->failures()[0]['sample'] );
	}

	public function test_a_caveat_is_worth_saying_but_does_not_mean_broken(): void {
		// An order with no cost recorded is not an inconsistency: the figures agree
		// with each other, they are simply an upper bound. Calling that corrupt
		// would teach people to ignore the report.
		$report = IntegrityReport::start()
			->with( 'orders_with_a_missing_cost', false, 12, array( '55' ), IntegrityReport::CAVEAT );

		$this->assertTrue( $report->is_healthy() );
		$this->assertFalse( $report->is_clean() );
		$this->assertSame( 0, $report->affected(), 'caveats are not counted as damage' );
		$this->assertCount( 1, $report->failures( IntegrityReport::CAVEAT ) );
		$this->assertCount( 0, $report->failures( IntegrityReport::BROKEN ) );
	}

	public function test_the_two_kinds_of_problem_are_counted_apart(): void {
		$report = IntegrityReport::start()
			->with( 'events_match_orders', true )
			->with( 'daily_totals_match_events', false, 2, array( '2026-02-10' ) )
			->with( 'orders_with_a_missing_cost', false, 40, array(), IntegrityReport::CAVEAT );

		$this->assertFalse( $report->is_healthy() );
		$this->assertSame( 2, $report->affected() );
		$this->assertCount( 2, $report->failures() );
		$this->assertCount( 1, $report->failures( IntegrityReport::BROKEN ) );
	}

	public function test_a_sample_is_a_sample_not_the_whole_list(): void {
		$report = IntegrityReport::start()
			->with( 'events_match_orders', false, 5000, range( 1, 400 ) );

		$this->assertCount( 10, $report->failures()[0]['sample'], 'a report nobody can read is a report nobody reads' );
		$this->assertSame( 5000, $report->failures()[0]['affected'], 'but the count is the real one' );
	}

	public function test_an_unknown_severity_is_treated_as_broken(): void {
		// Erring the other way would let a typo hide a real problem.
		$report = IntegrityReport::start()->with( 'something', false, 1, array(), 'mildly-concerning' );

		$this->assertFalse( $report->is_healthy() );
		$this->assertSame( IntegrityReport::BROKEN, $report->checks()[0]['severity'] );
	}

	public function test_a_negative_count_is_not_a_count(): void {
		$report = IntegrityReport::start()->with( 'something', false, -7 );

		$this->assertSame( 0, $report->checks()[0]['affected'] );
	}

	public function test_adding_a_check_leaves_the_earlier_report_alone(): void {
		$first  = IntegrityReport::start()->with( 'a', true );
		$second = $first->with( 'b', false, 1 );

		$this->assertCount( 1, $first->checks() );
		$this->assertCount( 2, $second->checks() );
		$this->assertTrue( $first->is_healthy() );
		$this->assertFalse( $second->is_healthy() );
	}

	public function test_the_shape_handed_to_the_rest_route(): void {
		$data = IntegrityReport::start()
			->with( 'events_match_orders', false, 2, array( '7' ), IntegrityReport::BROKEN, 'two orders disagree' )
			->to_array();

		$this->assertSame( false, $data['healthy'] );
		$this->assertSame( false, $data['clean'] );
		$this->assertSame( 2, $data['affected'] );
		$this->assertSame( 'two orders disagree', $data['checks'][0]['detail'] );
		$this->assertSame( 'events_match_orders', $data['checks'][0]['name'] );
	}

	public function test_an_empty_report_claims_nothing(): void {
		$report = IntegrityReport::start();

		$this->assertTrue( $report->is_healthy() );
		$this->assertSame( array(), $report->checks() );
	}
}
