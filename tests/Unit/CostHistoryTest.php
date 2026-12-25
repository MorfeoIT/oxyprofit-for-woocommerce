<?php
/**
 * Cost history tests.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use InvalidArgumentException;
use Oxysoft\OxyProfit\Domain\CostHistory;
use Oxysoft\OxyProfit\Domain\CostInterval;
use Oxysoft\OxyProfit\Domain\Money;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( CostHistory::class )]
#[CoversClass( CostInterval::class )]
final class CostHistoryTest extends TestCase {

	public function test_an_empty_history_knows_nothing(): void {
		$history = new CostHistory();

		$this->assertTrue( $history->is_empty() );
		$this->assertNull( $history->cost_at( '2026-08-11' ) );
	}

	public function test_it_returns_the_cost_in_force_on_a_date(): void {
		$history = ( new CostHistory() )
			->with_cost_from( $this->euro( '18.00' ), '2026-01-01' )
			->with_cost_from( $this->euro( '19.50' ), '2026-04-01' )
			->with_cost_from( $this->euro( '21.00' ), '2026-07-01' );

		$this->assertNull( $history->cost_at( '2025-12-31' ) );
		$this->assertSame( 1800, $history->cost_at( '2026-01-01' )?->minor() );
		$this->assertSame( 1800, $history->cost_at( '2026-03-31' )?->minor() );
		$this->assertSame( 1950, $history->cost_at( '2026-04-01' )?->minor() );
		$this->assertSame( 1950, $history->cost_at( '2026-06-30' )?->minor() );
		$this->assertSame( 2100, $history->cost_at( '2026-07-01' )?->minor() );
		$this->assertSame( 2100, $history->cost_at( '2030-01-01' )?->minor() );
	}

	public function test_intervals_are_half_open_so_they_meet_exactly(): void {
		$history = ( new CostHistory() )
			->with_cost_from( $this->euro( '10.00' ), '2026-01-01' )
			->with_cost_from( $this->euro( '15.00' ), '2026-03-01' );

		$intervals = $history->intervals();

		$this->assertCount( 2, $intervals );
		$this->assertSame( '2026-03-01', $intervals[0]->effective_to );
		$this->assertNull( $intervals[1]->effective_to );

		// The boundary day belongs to the new cost, never to both.
		$this->assertSame( 1000, $history->cost_at( '2026-02-28' )?->minor() );
		$this->assertSame( 1500, $history->cost_at( '2026-03-01' )?->minor() );
	}

	public function test_adding_a_cost_returns_a_new_history(): void {
		$original = ( new CostHistory() )->with_cost_from( $this->euro( '10.00' ), '2026-01-01' );
		$updated  = $original->with_cost_from( $this->euro( '15.00' ), '2026-03-01' );

		$this->assertSame( 1000, $original->cost_at( '2026-06-01' )?->minor(), 'the original must not be rewritten' );
		$this->assertSame( 1500, $updated->cost_at( '2026-06-01' )?->minor() );
	}

	public function test_it_rejects_overlapping_intervals(): void {
		$this->expectException( InvalidArgumentException::class );

		new CostHistory(
			array(
				new CostInterval( $this->euro( '10.00' ), '2026-01-01', '2026-06-01' ),
				new CostInterval( $this->euro( '12.00' ), '2026-05-01', '2026-09-01' ),
			)
		);
	}

	public function test_it_rejects_a_backwards_interval(): void {
		$this->expectException( InvalidArgumentException::class );

		new CostInterval( $this->euro( '10.00' ), '2026-06-01', '2026-01-01' );
	}

	public function test_a_later_correction_supersedes_a_future_interval(): void {
		$history = ( new CostHistory() )
			->with_cost_from( $this->euro( '10.00' ), '2026-01-01' )
			->with_cost_from( $this->euro( '15.00' ), '2026-06-01' )
			->with_cost_from( $this->euro( '12.00' ), '2026-03-01' );

		$this->assertSame( 1000, $history->cost_at( '2026-02-01' )?->minor() );
		$this->assertSame( 1200, $history->cost_at( '2026-03-01' )?->minor() );
		$this->assertSame( 1200, $history->cost_at( '2026-09-01' )?->minor() );
	}

	/**
	 * @param string $amount Decimal string.
	 * @return Money
	 */
	private function euro( string $amount ): Money {
		return Money::from_decimal_string( $amount, 'EUR' );
	}
}
