<?php
/**
 * What a recalculation owes the ledger.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Domain\LedgerReconciliation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( LedgerReconciliation::class )]
final class LedgerReconciliationTest extends TestCase {

	/**
	 * Shorthand for a pair of amounts.
	 *
	 * @param int      $amount Order currency.
	 * @param int|null $base   Reporting currency, defaulting to the same.
	 * @return array{amount: int, base: int}
	 */
	private function money( int $amount, ?int $base = null ): array {
		return array(
			'amount' => $amount,
			'base'   => $base ?? $amount,
		);
	}

	public function test_an_unchanged_order_owes_the_ledger_nothing(): void {
		$plan = LedgerReconciliation::plan(
			array(
				'sale' => $this->money( 3000 ),
				'cogs' => $this->money( -1000 ),
			),
			array(
				'sale' => $this->money( 3000 ),
				'cogs' => $this->money( -1000 ),
			)
		);

		$this->assertSame(
			array(
				'sale' => LedgerReconciliation::KEEP,
				'cogs' => LedgerReconciliation::KEEP,
			),
			$plan
		);
		$this->assertTrue( LedgerReconciliation::is_settled( $plan ) );
	}

	public function test_a_first_calculation_adds_everything(): void {
		$plan = LedgerReconciliation::plan(
			array(),
			array(
				'sale' => $this->money( 3000 ),
				'cogs' => $this->money( -1000 ),
			)
		);

		$this->assertSame( array( 'sale', 'cogs' ), LedgerReconciliation::keys_for( $plan, LedgerReconciliation::ADD ) );
		$this->assertFalse( LedgerReconciliation::is_settled( $plan ) );
	}

	public function test_a_cost_that_changed_is_replaced_not_added(): void {
		// The whole point: appending the new figure and leaving the old one would
		// make the order's profit disagree with the sum of its own events.
		$plan = LedgerReconciliation::plan(
			array( 'cogs' => $this->money( -1000 ) ),
			array( 'cogs' => $this->money( -9900 ) )
		);

		$this->assertSame( array( 'cogs' => LedgerReconciliation::REPLACE ), $plan );
	}

	public function test_a_fact_that_stopped_being_true_is_reversed(): void {
		$plan = LedgerReconciliation::plan(
			array(
				'sale'    => $this->money( 3000 ),
				'ad_cost' => $this->money( -500 ),
			),
			array( 'sale' => $this->money( 3000 ) )
		);

		$this->assertSame( LedgerReconciliation::KEEP, $plan['sale'] );
		$this->assertSame( LedgerReconciliation::REVERSE, $plan['ad_cost'] );
	}

	public function test_a_group_already_cancelled_out_is_left_alone(): void {
		// The original plus its reversal sum to nothing. Reversing it again would
		// add a pair of rows on every recalculation, for ever.
		$plan = LedgerReconciliation::plan(
			array( 'ad_cost' => $this->money( 0 ) ),
			array()
		);

		$this->assertSame( array( 'ad_cost' => LedgerReconciliation::KEEP ), $plan );
		$this->assertTrue( LedgerReconciliation::is_settled( $plan ) );
	}

	public function test_a_corrected_group_is_settled_on_the_next_run(): void {
		// After a correction the group holds the original, its reversal and the
		// replacement, and adds up to the new figure. Calculating again must find
		// nothing to do.
		$plan = LedgerReconciliation::plan(
			array( 'cogs' => $this->money( -9900 ) ),
			array( 'cogs' => $this->money( -9900 ) )
		);

		$this->assertTrue( LedgerReconciliation::is_settled( $plan ) );
	}

	public function test_the_reporting_currency_is_compared_too(): void {
		// Same amount in the order's currency, different in the store's: the rate
		// was corrected. Leaving it would make the reporting total disagree.
		$plan = LedgerReconciliation::plan(
			array( 'sale' => $this->money( 3000, 2500 ) ),
			array( 'sale' => $this->money( 3000, 2750 ) )
		);

		$this->assertSame( array( 'sale' => LedgerReconciliation::REPLACE ), $plan );
	}

	public function test_a_zero_amount_event_is_still_a_fact(): void {
		// A cost of zero is an answer -- a free sample -- and is not the same as
		// no cost at all. Adding it is work.
		$plan = LedgerReconciliation::plan( array(), array( 'cogs' => $this->money( 0 ) ) );

		$this->assertSame( array( 'cogs' => LedgerReconciliation::ADD ), $plan );
	}

	public function test_everything_at_once(): void {
		$plan = LedgerReconciliation::plan(
			array(
				'sale'    => $this->money( 3000 ),
				'cogs'    => $this->money( -1000 ),
				'ad_cost' => $this->money( -500 ),
				'spent'   => $this->money( 0 ),
			),
			array(
				'sale'    => $this->money( 3000 ),
				'cogs'    => $this->money( -1200 ),
				'fee'     => $this->money( -90 ),
			)
		);

		$this->assertSame( LedgerReconciliation::KEEP, $plan['sale'] );
		$this->assertSame( LedgerReconciliation::REPLACE, $plan['cogs'] );
		$this->assertSame( LedgerReconciliation::ADD, $plan['fee'] );
		$this->assertSame( LedgerReconciliation::REVERSE, $plan['ad_cost'] );
		$this->assertSame( LedgerReconciliation::KEEP, $plan['spent'] );
	}

	public function test_an_empty_plan_is_settled(): void {
		$this->assertTrue( LedgerReconciliation::is_settled( LedgerReconciliation::plan( array(), array() ) ) );
	}
}
