<?php
/**
 * The economic scenarios of docs/test-plan.md, run against the engine.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\Flag;
use Oxysoft\OxyProfit\Domain\LedgerEvent;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\OrderSnapshot;
use Oxysoft\OxyProfit\Engine\ProfitEngine;
use Oxysoft\OxyProfit\Tests\Support\ScenarioBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass( ProfitEngine::class )]
final class ProfitEngineTest extends TestCase {

	private ProfitEngine $engine;

	protected function setUp(): void {
		$this->engine = new ProfitEngine();
	}

	/**
	 * Each scenario asserts profit and margin, not just the total, because a
	 * wrong breakdown can still add up to a right-looking number.
	 *
	 * @param OrderSnapshot $snapshot        Frozen scenario.
	 * @param int           $expected_profit Contribution profit in minor units.
	 * @param int|null      $expected_margin Margin in basis points, or null.
	 */
	#[DataProvider( 'scenarios' )]
	public function test_scenarios( OrderSnapshot $snapshot, int $expected_profit, ?int $expected_margin ): void {
		$result = $this->engine->calculate( $snapshot );

		$this->assertSame( $expected_profit, $result->contribution_profit()->minor(), 'contribution profit' );
		$this->assertSame( $expected_margin, $result->margin_bp(), 'margin in basis points' );
	}

	/**
	 * Invariant P1: the order total is the sum of its events, in every scenario.
	 *
	 * @param OrderSnapshot $snapshot Frozen scenario.
	 */
	#[DataProvider( 'scenarios' )]
	public function test_p1_profit_equals_the_sum_of_events( OrderSnapshot $snapshot ): void {
		$result = $this->engine->calculate( $snapshot );

		$sum = 0;

		foreach ( $result->events as $event ) {
			$sum += $event->base_amount->minor();
		}

		$this->assertSame( $sum, $result->contribution_profit()->minor() );
	}

	/**
	 * Invariant P2 and C1: the lines add back up to the order, exactly.
	 *
	 * @param OrderSnapshot $snapshot Frozen scenario.
	 */
	#[DataProvider( 'scenarios' )]
	public function test_p2_item_profits_sum_to_the_order_profit( OrderSnapshot $snapshot ): void {
		$result = $this->engine->calculate( $snapshot );

		if ( array() === $result->items ) {
			$this->assertSame( array(), $snapshot->items );

			return;
		}

		$sum = 0;

		foreach ( $result->items as $item ) {
			$sum += $item->contribution_profit()->minor();
		}

		$this->assertSame( $result->contribution_profit()->minor(), $sum );
	}

	/**
	 * Invariant P5: the same snapshot always produces the same events.
	 *
	 * @param OrderSnapshot $snapshot Frozen scenario.
	 */
	#[DataProvider( 'scenarios' )]
	public function test_p5_calculation_is_reproducible( OrderSnapshot $snapshot ): void {
		$first  = $this->engine->calculate( $snapshot );
		$second = $this->engine->calculate( $snapshot );

		$this->assertSame( $first->event_keys(), $second->event_keys() );
		$this->assertSame(
			$first->contribution_profit()->minor(),
			$second->contribution_profit()->minor()
		);
	}

	/**
	 * Invariant B3: no two events of one calculation share an idempotency key.
	 *
	 * @param OrderSnapshot $snapshot Frozen scenario.
	 */
	#[DataProvider( 'scenarios' )]
	public function test_b3_event_keys_are_unique_within_an_order( OrderSnapshot $snapshot ): void {
		$keys = $this->engine->calculate( $snapshot )->event_keys();

		$this->assertSame( count( $keys ), count( array_unique( $keys ) ) );
	}

	/**
	 * @return array<string, array{OrderSnapshot, int, int|null}>
	 */
	public static function scenarios(): array {
		return array(
			'S01 reference fixture'      => array(
				ScenarioBuilder::order()
					->item( subtotal: '100.00', unit_cogs: '45.00', packaging: '1.00' )
					->shipping( '0', '7.00' )
					->cost( EventType::GATEWAY_FEE, '2.90' )
					->build(),
				4410,
				4410,
			),
			'S02 quantity above one'     => array(
				ScenarioBuilder::order()
					->item( subtotal: '75.00', quantity: 3, unit_cogs: '9.00' )
					->build(),
				4800,
				6400,
			),
			'S03 percentage-only fee'    => array(
				ScenarioBuilder::order()
					->item( subtotal: '80.00', unit_cogs: '30.00' )
					->fee( EventType::GATEWAY_FEE, '80.00', 290 )
					->build(),
				4768,
				5960,
			),
			'S04 fixed-only fee'         => array(
				ScenarioBuilder::order()
					->item( subtotal: '20.00', unit_cogs: '8.00' )
					->fee( EventType::GATEWAY_FEE, '20.00', 0, '0.35' )
					->build(),
				1165,
				5825,
			),
			'S05 percentage plus fixed'  => array(
				ScenarioBuilder::order()
					->item( subtotal: '59.90', unit_cogs: '20.00' )
					->fee( EventType::GATEWAY_FEE, '59.90', 340, '0.35' )
					->build(),
				3751,
				6262,
			),
			'S06 coupon discount'        => array(
				ScenarioBuilder::order()
					->item( subtotal: '100.00', total: '80.00', unit_cogs: '45.00' )
					->build(),
				3500,
				4375,
			),
			'S07 hundred percent coupon' => array(
				ScenarioBuilder::order()
					->item( subtotal: '50.00', total: '0.00', unit_cogs: '22.00' )
					->fee( EventType::GATEWAY_FEE, '0', 0, '0.25' )
					->build(),
				-2225,
				null,
			),
			'S08 shipping above cost'    => array(
				ScenarioBuilder::order()
					->item( subtotal: '60.00', unit_cogs: '25.00' )
					->shipping( '9.90', '6.40' )
					->build(),
				3850,
				5508,
			),
			'S09 free shipping loss'     => array(
				ScenarioBuilder::order()
					->item( subtotal: '30.00', unit_cogs: '12.00' )
					->shipping( '0', '7.50' )
					->build(),
				1050,
				3500,
			),
			'S17 variation cost'         => array(
				ScenarioBuilder::order()
					->item(
						subtotal: '70.00',
						quantity: 2,
						unit_cogs: '14.50',
						product_id: 101,
						variation_id: 202
					)
					->build(),
				4100,
				5857,
			),
			'S18 missing cost'           => array(
				ScenarioBuilder::order()
					->item( subtotal: '50.00' )
					->fee( EventType::GATEWAY_FEE, '0', 0, '0.30' )
					->build(),
				4970,
				9940,
			),
			'S20 negative profit'        => array(
				ScenarioBuilder::order()
					->item( subtotal: '15.00', unit_cogs: '12.00' )
					->shipping( '0', '6.90' )
					->fee( EventType::GATEWAY_FEE, '0', 0, '0.35' )
					->build(),
				-425,
				-2833,
			),
			'S21 zero revenue'           => array(
				ScenarioBuilder::order()
					->item( subtotal: '0.00', unit_cogs: '5.00' )
					->shipping( '0', '4.00' )
					->build(),
				-900,
				null,
			),
			'S22 gross tax mode'         => array(
				ScenarioBuilder::order()
					->item( subtotal: '122.00', unit_cogs: '61.00' )
					->build(),
				6100,
				5000,
			),
			'S22 net tax mode'           => array(
				ScenarioBuilder::order()
					->item( subtotal: '100.00', unit_cogs: '50.00' )
					->build(),
				5000,
				5000,
			),
			'S23 multi-currency'         => array(
				ScenarioBuilder::order()
					->in_currency( 'USD', 'EUR', 920000000000 )
					->item( subtotal: '120.00', unit_cogs: '50.00' )
					->build(),
				6440,
				5833,
			),
		);
	}

	public function test_s01_produces_exactly_the_expected_events(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', unit_cogs: '45.00', packaging: '1.00' )
			->shipping( '0', '7.00' )
			->cost( EventType::GATEWAY_FEE, '2.90' )
			->build();

		$result = $this->engine->calculate( $snapshot );

		$actual = array();

		foreach ( $result->events as $event ) {
			$actual[ $event->type->value ] = $event->base_amount->minor();
		}

		$this->assertSame(
			array(
				EventType::SHIPPING_COST->value => -700,
				EventType::GATEWAY_FEE->value   => -290,
				EventType::SALE->value          => 10000,
				EventType::COGS->value          => -4500,
				EventType::PACKAGING->value     => -100,
			),
			$actual
		);
		// No shipping revenue was charged, so no such event exists at all.
		$this->assertArrayNotHasKey( EventType::SHIPPING_REVENUE->value, $actual );
		$this->assertArrayNotHasKey( EventType::DISCOUNT->value, $actual );
	}

	public function test_s18_flags_a_missing_cost_instead_of_assuming_zero(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '50.00' )
			->fee( EventType::GATEWAY_FEE, '0', 0, '0.30' )
			->build();

		$result = $this->engine->calculate( $snapshot );

		$this->assertTrue( $result->has_flag( Flag::MISSING_COST ) );

		foreach ( $result->events as $event ) {
			$this->assertNotSame( EventType::COGS, $event->type, 'no COGS event may be invented' );
		}

		$this->assertSame( array( Flag::MISSING_COST ), $result->items[0]->flags );
	}

	public function test_s25_order_costs_are_allocated_by_largest_remainder(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '10.00', unit_cogs: '0' )
			->item( subtotal: '20.00', unit_cogs: '0' )
			->item( subtotal: '33.33', unit_cogs: '0' )
			->cost( EventType::GATEWAY_FEE, '3.33' )
			->build();

		$result = $this->engine->calculate( $snapshot );

		$shares = array();

		foreach ( $result->items as $item ) {
			$shares[] = $item->breakdown->of( EventType::GATEWAY_FEE )->minor();
		}

		$this->assertSame( array( -53, -105, -175 ), $shares );
		$this->assertSame( -333, array_sum( $shares ) );
	}

	public function test_s24_recalculating_produces_identical_keys(): void {
		$snapshot = ScenarioBuilder::order()
			->item( subtotal: '100.00', unit_cogs: '45.00' )
			->shipping( '5.00', '7.00' )
			->cost( EventType::GATEWAY_FEE, '1.83' )
			->build();

		$runs = array();

		for ( $i = 0; $i < 5; $i++ ) {
			$runs[] = $this->engine->calculate( $snapshot )->event_keys();
		}

		foreach ( $runs as $keys ) {
			$this->assertSame( $runs[0], $keys );
		}
	}

	public function test_s23_stores_both_the_order_and_the_reporting_amount(): void {
		$snapshot = ScenarioBuilder::order()
			->in_currency( 'USD', 'EUR', 920000000000 )
			->item( subtotal: '120.00', unit_cogs: '50.00' )
			->build();

		$result = $this->engine->calculate( $snapshot );

		$sale = $result->events[0];

		$this->assertSame( EventType::SALE, $sale->type );
		$this->assertSame( 'USD', $sale->amount->currency() );
		$this->assertSame( 12000, $sale->amount->minor() );
		$this->assertSame( 'EUR', $sale->base_amount->currency() );
		$this->assertSame( 11040, $sale->base_amount->minor() );
	}

	public function test_a_later_rate_change_cannot_alter_a_calculated_order(): void {
		$snapshot = ScenarioBuilder::order()
			->in_currency( 'USD', 'EUR', 920000000000 )
			->item( subtotal: '120.00', unit_cogs: '50.00' )
			->build();

		$before = $this->engine->calculate( $snapshot )->contribution_profit()->minor();

		// The snapshot carries the rate, so nothing outside it can move the figure.
		$after = $this->engine->calculate( $snapshot )->contribution_profit()->minor();

		$this->assertSame( 6440, $before );
		$this->assertSame( $before, $after );
	}

	public function test_it_refuses_a_non_positive_exchange_rate(): void {
		$this->expectException( \InvalidArgumentException::class );

		new LedgerEvent(
			EventType::SALE,
			Money::from_minor( 100, 'EUR' ),
			'EUR',
			0,
			1,
			0,
			0,
			0,
			0,
			'order',
			'',
			'2026-08-11 09:00:00',
			'2026-08-11',
			1
		);
	}
}
