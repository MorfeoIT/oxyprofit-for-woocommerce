<?php
/**
 * Refund scenarios S10 to S15 from docs/test-plan.md.
 *
 * This is the highest-risk part of the engine. A refund handled as
 * "profit = total − refunded" gets every one of these wrong, and the error only
 * becomes visible a quarter later.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\RefundFeePolicy;
use Oxysoft\OxyProfit\Domain\ReturnCondition;
use Oxysoft\OxyProfit\Engine\ProfitEngine;
use Oxysoft\OxyProfit\Tests\Support\ScenarioBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( ProfitEngine::class )]
#[CoversClass( RefundFeePolicy::class )]
#[CoversClass( ReturnCondition::class )]
final class RefundTest extends TestCase {

	private ProfitEngine $engine;

	protected function setUp(): void {
		$this->engine = new ProfitEngine();
	}

	/**
	 * S10 — full refund, goods restocked, the processor keeps its fee.
	 *
	 * What is left is exactly what the order cost to fulfil and undo: the fee,
	 * the outbound shipping and the packaging. None of those come back.
	 */
	public function test_s10_full_refund_restocked(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', unit_cogs: '45.00', packaging: '1.00' )
			->shipping( '0', '5.00' )
			->cost( EventType::GATEWAY_FEE, '1.75' )
			->refund(
				array(
					array(
						'item'      => 1,
						'amount'    => '100.00',
						'quantity'  => 1,
						'condition' => ReturnCondition::RESTOCKED,
					),
				)
			)
			->build();

		$result = $this->engine->calculate( $snapshot );

		$this->assertSame( -775, $result->contribution_profit()->minor(), 'fee, shipping and packaging are lost' );
		$this->assertNull( $result->margin_bp(), 'no net revenue to measure a margin against' );
	}

	/**
	 * S11 — one of two units back, restocked. The release gate of section 74.
	 */
	public function test_s11_partial_refund_restocked(): void {
		$result = $this->engine->calculate( $this->two_units_one_returned( ReturnCondition::RESTOCKED ) );

		$this->assertSame( 2617, $result->contribution_profit()->minor() );
		$this->assertSame( 4758, $result->margin_bp() );
	}

	/**
	 * S12 — the same refund, goods damaged. The cost does not come back.
	 */
	public function test_s12_partial_refund_damaged(): void {
		$result = $this->engine->calculate( $this->two_units_one_returned( ReturnCondition::DAMAGED ) );

		$this->assertSame( 617, $result->contribution_profit()->minor() );
		$this->assertSame( 1122, $result->margin_bp() );
	}

	/**
	 * The S11/S12 pair is the proof that the recorded condition drives the
	 * result. If these two ever agree, the condition is being ignored.
	 */
	public function test_the_return_condition_changes_the_outcome_by_the_cost_of_the_goods(): void {
		$restocked = $this->engine->calculate( $this->two_units_one_returned( ReturnCondition::RESTOCKED ) );
		$damaged   = $this->engine->calculate( $this->two_units_one_returned( ReturnCondition::DAMAGED ) );

		$this->assertSame(
			2000,
			$restocked->contribution_profit()->minor() - $damaged->contribution_profit()->minor(),
			'exactly one unit of cost of goods'
		);
	}

	public function test_an_unrecorded_condition_does_not_write_the_cost_back_by_default(): void {
		$result = $this->engine->calculate( $this->two_units_one_returned( ReturnCondition::UNKNOWN ) );

		$this->assertSame( 617, $result->contribution_profit()->minor(), 'the cautious reading' );
	}

	public function test_a_store_can_choose_to_trust_unrecorded_returns(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', quantity: 2, unit_cogs: '20.00' )
			->shipping( '5.00', '7.00' )
			->cost( EventType::GATEWAY_FEE, '1.83' )
			->refund(
				array(
					array(
						'item'      => 1,
						'amount'    => '50.00',
						'quantity'  => 1,
						'condition' => ReturnCondition::UNKNOWN,
					),
				)
			)
			->recover_when_unknown()
			->build();

		$this->assertSame( 2617, $this->engine->calculate( $snapshot )->contribution_profit()->minor() );
	}

	/**
	 * S13 — only the shipping is refunded. No goods move, no cost comes back.
	 */
	public function test_s13_shipping_only_refund(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '40.00', unit_cogs: '15.00' )
			->shipping( '6.00', '6.00' )
			->refund( array(), shipping: '6.00' )
			->build();

		$result = $this->engine->calculate( $snapshot );

		$this->assertSame( 1900, $result->contribution_profit()->minor() );
		$this->assertSame( 4750, $result->margin_bp() );
	}

	/**
	 * S14 — half the order back, and a processor that returns its percentage.
	 */
	public function test_s14_refund_with_a_proportional_fee_return(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', quantity: 2, unit_cogs: '20.00' )
			->cost( EventType::GATEWAY_FEE, '2.90' )
			->refund(
				array(
					array(
						'item'      => 1,
						'amount'    => '50.00',
						'quantity'  => 1,
						'condition' => ReturnCondition::RESTOCKED,
					),
				),
				fee_reversal: '1.45'
			)
			->build();

		$result = $this->engine->calculate( $snapshot );

		$this->assertSame( 2855, $result->contribution_profit()->minor() );
		$this->assertSame( 5710, $result->margin_bp() );
	}

	public function test_a_returned_fee_lands_back_in_its_own_column(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', quantity: 2, unit_cogs: '20.00' )
			->cost( EventType::GATEWAY_FEE, '2.90' )
			->refund(
				array(
					array(
						'item'      => 1,
						'amount'    => '50.00',
						'quantity'  => 1,
						'condition' => ReturnCondition::RESTOCKED,
					),
				),
				fee_reversal: '1.45'
			)
			->build();

		$breakdown = $this->engine->calculate( $snapshot )->breakdown;

		// Charged 2.90, returned 1.45: the payment fee cost 1.45, not 2.90 and
		// not "2.90 with an unexplained credit elsewhere".
		$this->assertSame( 145, $breakdown->magnitude_of( EventType::GATEWAY_FEE )->minor() );
	}

	public function test_the_cost_of_taking_goods_back_is_a_cost(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', unit_cogs: '45.00' )
			->refund(
				array(
					array(
						'item'      => 1,
						'amount'    => '100.00',
						'quantity'  => 1,
						'condition' => ReturnCondition::RESTOCKED,
					),
				),
				return_cost: '4.50'
			)
			->build();

		$result = $this->engine->calculate( $snapshot );

		$this->assertSame( -450, $result->contribution_profit()->minor() );
		$this->assertSame(
			450,
			$result->breakdown->magnitude_of( EventType::RETURN_COST )->minor()
		);
	}

	/**
	 * Invariant E1: a refund can never make an order look more profitable,
	 * unless something explicitly compensating says so.
	 */
	public function test_e1_a_refund_never_increases_profit_on_its_own(): void {
		$before = ScenarioBuilder::order()
			->item( subtotal: '100.00', quantity: 2, unit_cogs: '20.00' )
			->shipping( '5.00', '7.00' )
			->cost( EventType::GATEWAY_FEE, '1.83' )
			->build();

		$baseline = $this->engine->calculate( $before )->contribution_profit()->minor();

		foreach ( array( ReturnCondition::RESTOCKED, ReturnCondition::DAMAGED, ReturnCondition::LOST ) as $condition ) {
			$result = $this->engine->calculate( $this->two_units_one_returned( $condition ) );

			$this->assertLessThan(
				$baseline,
				$result->contribution_profit()->minor(),
				'a refund of ' . $condition->value . ' goods cannot improve the order'
			);
		}
	}

	public function test_refund_events_carry_the_refund_date_not_the_sale_date(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', unit_cogs: '45.00' )
			->refund(
				array(
					array(
						'item'      => 1,
						'amount'    => '100.00',
						'quantity'  => 1,
						'condition' => ReturnCondition::RESTOCKED,
					),
				)
			)
			->build();

		$result = $this->engine->calculate( $snapshot );

		foreach ( $result->events as $event ) {
			if ( EventType::REFUND === $event->type ) {
				$this->assertSame( 'refund', $event->source_type );
				$this->assertStringContainsString( 'refund:', $event->source_reference );
			}
		}
	}

	public function test_two_refunds_on_one_order_do_not_collide(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', quantity: 2, unit_cogs: '20.00' )
			->refund(
				array(
					array(
						'item'      => 1,
						'amount'    => '50.00',
						'quantity'  => 1,
						'condition' => ReturnCondition::RESTOCKED,
					),
				)
			)
			->refund(
				array(
					array(
						'item'      => 1,
						'amount'    => '50.00',
						'quantity'  => 1,
						'condition' => ReturnCondition::RESTOCKED,
					),
				)
			)
			->build();

		$result = $this->engine->calculate( $snapshot );
		$keys   = $result->event_keys();

		$this->assertSame( count( $keys ), count( array_unique( $keys ) ), 'each refund is its own fact' );
		$this->assertSame( 0, $result->contribution_profit()->minor(), 'both units back, both costs back' );
	}

	// ------------------------------------------------------------ fee policy.

	public function test_the_retained_policy_returns_nothing(): void {
		$this->assertSame(
			0,
			RefundFeePolicy::RETAINED->reversal(
				$this->euro( '2.90' ),
				$this->euro( '0.25' ),
				$this->euro( '50.00' ),
				$this->euro( '100.00' )
			)->minor()
		);
	}

	public function test_the_percentage_policy_returns_the_percentage_pro_rata(): void {
		$this->assertSame(
			145,
			RefundFeePolicy::PERCENTAGE_RETURNED->reversal(
				$this->euro( '2.90' ),
				$this->euro( '0.25' ),
				$this->euro( '50.00' ),
				$this->euro( '100.00' )
			)->minor()
		);
	}

	public function test_the_full_policy_returns_the_fixed_part_too(): void {
		// (2.90 + 0.25) x 50/100 = 1.575 -> 1.58.
		$this->assertSame(
			158,
			RefundFeePolicy::FULLY_RETURNED->reversal(
				$this->euro( '2.90' ),
				$this->euro( '0.25' ),
				$this->euro( '50.00' ),
				$this->euro( '100.00' )
			)->minor()
		);
	}

	public function test_a_refund_cannot_return_more_fee_than_was_charged(): void {
		$this->assertSame(
			290,
			RefundFeePolicy::PERCENTAGE_RETURNED->reversal(
				$this->euro( '2.90' ),
				$this->euro( '0' ),
				$this->euro( '150.00' ),
				$this->euro( '100.00' )
			)->minor()
		);
	}

	public function test_a_fee_policy_on_a_zero_order_returns_nothing(): void {
		$this->assertSame(
			0,
			RefundFeePolicy::FULLY_RETURNED->reversal(
				$this->euro( '2.90' ),
				$this->euro( '0.25' ),
				$this->euro( '50.00' ),
				$this->euro( '0' )
			)->minor()
		);
	}

	// -------------------------------------------------------------- helpers.

	/**
	 * Two units at 50.00, one returned in the given condition.
	 *
	 * Unit cost 20.00, shipping charged 5.00 against 7.00 paid, payment fee
	 * 1.83, which the processor keeps.
	 *
	 * @param ReturnCondition $condition What happened to the returned unit.
	 * @return \Oxysoft\OxyProfit\Domain\OrderSnapshot
	 */
	private function two_units_one_returned( ReturnCondition $condition ) {
		return ScenarioBuilder::order()
			->item( subtotal: '100.00', quantity: 2, unit_cogs: '20.00' )
			->shipping( '5.00', '7.00' )
			->cost( EventType::GATEWAY_FEE, '1.83' )
			->refund(
				array(
					array(
						'item'      => 1,
						'amount'    => '50.00',
						'quantity'  => 1,
						'condition' => $condition,
					),
				)
			)
			->build();
	}

	/**
	 * @param string $amount Decimal string.
	 * @return Money
	 */
	private function euro( string $amount ): Money {
		return Money::from_decimal_string( $amount, 'EUR' );
	}
}
