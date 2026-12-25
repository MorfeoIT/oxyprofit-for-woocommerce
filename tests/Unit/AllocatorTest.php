<?php
/**
 * Allocation tests: invariant A1 must hold for every input.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use InvalidArgumentException;
use Oxysoft\OxyProfit\Domain\Allocator;
use Oxysoft\OxyProfit\Domain\Money;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( Allocator::class )]
final class AllocatorTest extends TestCase {

	/**
	 * Scenario S25 from docs/test-plan.md.
	 */
	public function test_s25_largest_remainder_distribution(): void {
		$shares = Allocator::allocate( 333, array( 1000, 2000, 3333 ) );

		$this->assertSame( array( 53, 105, 175 ), $shares );
		$this->assertSame( 333, array_sum( $shares ) );
	}

	public function test_it_splits_equally_when_all_weights_are_zero(): void {
		$shares = Allocator::allocate( 100, array( 0, 0, 0 ) );

		$this->assertSame( array( 34, 33, 33 ), $shares );
		$this->assertSame( 100, array_sum( $shares ) );
	}

	public function test_it_preserves_keys(): void {
		$shares = Allocator::allocate( 10, array( 'a' => 1, 'b' => 1 ) );

		$this->assertSame( array( 'a' => 5, 'b' => 5 ), $shares );
	}

	public function test_it_allocates_negative_totals(): void {
		$shares = Allocator::allocate( -333, array( 1000, 2000, 3333 ) );

		$this->assertSame( array( -53, -105, -175 ), $shares );
		$this->assertSame( -333, array_sum( $shares ) );
	}

	public function test_it_breaks_ties_by_ascending_key(): void {
		// Two identical weights, one cent to give: the lower key wins.
		$this->assertSame( array( 1, 0 ), Allocator::allocate( 1, array( 5, 5 ) ) );
	}

	public function test_it_rejects_negative_weights(): void {
		$this->expectException( InvalidArgumentException::class );

		Allocator::allocate( 100, array( 5, -1 ) );
	}

	public function test_it_rejects_an_empty_bucket_list(): void {
		$this->expectException( InvalidArgumentException::class );

		Allocator::allocate( 100, array() );
	}

	public function test_it_keeps_the_currency_when_allocating_money(): void {
		$shares = Allocator::allocate_money( Money::from_minor( 333, 'EUR' ), array( 1000, 2000, 3333 ) );

		$this->assertSame( 53, $shares[0]->minor() );
		$this->assertSame( 'EUR', $shares[2]->currency() );
	}

	/**
	 * Invariant A1, exercised over a wide range of shapes rather than one case.
	 */
	public function test_a1_every_allocation_sums_to_the_total(): void {
		mt_srand( 20260811 );

		for ( $case = 0; $case < 2000; $case++ ) {
			$bucket_count = mt_rand( 1, 12 );
			$weights      = array();

			for ( $i = 0; $i < $bucket_count; $i++ ) {
				$weights[] = mt_rand( 0, 100000 );
			}

			$total  = mt_rand( -500000, 500000 );
			$shares = Allocator::allocate( $total, $weights );

			$this->assertSame(
				$total,
				array_sum( $shares ),
				sprintf(
					'Allocation lost units for total %d over %s',
					$total,
					(string) json_encode( $weights )
				)
			);
			$this->assertCount( $bucket_count, $shares );
		}
	}
}
