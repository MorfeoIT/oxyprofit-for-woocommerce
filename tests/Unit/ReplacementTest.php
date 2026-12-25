<?php
/**
 * Scenario S15: a free replacement is not a free order.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\Flag;
use Oxysoft\OxyProfit\Domain\OrderLevelCost;
use Oxysoft\OxyProfit\Engine\ProfitEngine;
use Oxysoft\OxyProfit\Tests\Support\ScenarioBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The trap this guards against: a replacement shipped at zero looks, to any
 * plugin that reads order totals, like an order with no revenue and no cost —
 * economically neutral. It is the opposite. Somebody paid for those goods and
 * that carriage, and the sale it makes good is where the bill lands.
 */
#[CoversClass( ProfitEngine::class )]
final class ReplacementTest extends TestCase {

	private ProfitEngine $engine;

	protected function setUp(): void {
		$this->engine = new ProfitEngine();
	}

	public function test_a_replacement_order_earns_nothing_and_costs_nothing_of_its_own(): void {
		$replacement = ScenarioBuilder::order()
			->replaces( 5001 )
			->item( subtotal: '0.00', unit_cogs: '45.00' )
			->shipping( '0', '7.00' )
			->build();

		$result = $this->engine->calculate( $replacement );

		$this->assertSame( 0, $result->contribution_profit()->minor() );
		$this->assertTrue( $result->has_flag( Flag::REPLACEMENT ) );
	}

	public function test_the_replacement_knows_what_it_cost_the_business(): void {
		$replacement = ScenarioBuilder::order()
			->replaces( 5001 )
			->item( subtotal: '0.00', unit_cogs: '45.00' )
			->shipping( '0', '7.00' )
			->build();

		$this->assertSame( 5200, $replacement->replacement_cost()->minor(), '45.00 of goods and 7.00 of carriage' );
	}

	/**
	 * S15, the release gate of master prompt section 75.
	 *
	 * The original sale earned 45.00. Making it good cost 45.00 of goods and
	 * 7.00 of shipping. The sale is therefore a 7.00 loss, and that is the
	 * number the merchant needs to see.
	 */
	public function test_s15_the_cost_lands_on_the_sale_it_makes_good(): void {
		$replacement = ScenarioBuilder::order()
			->replaces( 5001 )
			->item( subtotal: '0.00', unit_cogs: '45.00' )
			->shipping( '0', '7.00' )
			->build();

		$original = ScenarioBuilder::order()
			->item( subtotal: '100.00', unit_cogs: '45.00', packaging: '1.00' )
			->shipping( '0', '6.00' )
			->cost( EventType::GATEWAY_FEE, '3.00' )
			->build();

		$before = $this->engine->calculate( $original );

		$this->assertSame( 4500, $before->contribution_profit()->minor(), 'the sale looked like 45.00' );

		$with_replacement = ScenarioBuilder::order()
			->item( subtotal: '100.00', unit_cogs: '45.00', packaging: '1.00' )
			->shipping( '0', '6.00' )
			->cost( EventType::GATEWAY_FEE, '3.00' )
			->cost( EventType::REPLACEMENT_COST, '52.00', 'replacement:5002' )
			->build();

		$after = $this->engine->calculate( $with_replacement );

		$this->assertSame( -700, $after->contribution_profit()->minor(), 'it was actually a 7.00 loss' );
		$this->assertSame(
			5200,
			$after->breakdown->magnitude_of( EventType::REPLACEMENT_COST )->minor()
		);
	}

	public function test_the_replacement_cost_is_traceable_to_the_order_that_caused_it(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', unit_cogs: '45.00' )
			->cost( EventType::REPLACEMENT_COST, '52.00', 'replacement:5002' )
			->build();

		$references = array();

		foreach ( $this->engine->calculate( $snapshot )->events as $event ) {
			if ( EventType::REPLACEMENT_COST === $event->type ) {
				$references[] = $event->source_reference;
			}
		}

		$this->assertSame( array( 'replacement:5002' ), $references );
	}

	public function test_two_replacements_of_one_sale_are_separate_facts(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', unit_cogs: '45.00' )
			->cost( EventType::REPLACEMENT_COST, '52.00', 'replacement:5002' )
			->cost( EventType::REPLACEMENT_COST, '52.00', 'replacement:5003' )
			->build();

		$result = $this->engine->calculate( $snapshot );
		$keys   = $result->event_keys();

		$this->assertSame( count( $keys ), count( array_unique( $keys ) ) );
		$this->assertSame(
			10400,
			$result->breakdown->magnitude_of( EventType::REPLACEMENT_COST )->minor()
		);
	}

	public function test_a_replacement_with_no_resolvable_cost_is_flagged_not_assumed_free(): void {
		$replacement = ScenarioBuilder::order()
			->replaces( 5001 )
			->item( subtotal: '0.00' )
			->build();

		$result = $this->engine->calculate( $replacement );

		$this->assertTrue( $result->has_flag( Flag::MISSING_COST ) );
		$this->assertSame( 0, $replacement->replacement_cost()->minor() );
	}

	public function test_order_level_costs_count_towards_the_replacement_bill(): void {
		$replacement = ScenarioBuilder::order()
			->replaces( 5001 )
			->item( subtotal: '0.00', unit_cogs: '10.00', packaging: '0.50' )
			->build();

		$with_extra = new \Oxysoft\OxyProfit\Domain\OrderSnapshot(
			$replacement->order_id,
			$replacement->currency,
			$replacement->base_currency,
			$replacement->rate_scaled,
			$replacement->event_at,
			$replacement->event_date_local,
			$replacement->items,
			$replacement->shipping_revenue,
			array( new OrderLevelCost( EventType::SHIPPING_COST, \Oxysoft\OxyProfit\Domain\Money::from_decimal_string( '4.00', 'EUR' ) ) ),
			1,
			array( Flag::REPLACEMENT ),
			5001
		);

		$this->assertSame( 1450, $with_extra->replacement_cost()->minor() );
	}
}
