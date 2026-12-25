<?php
/**
 * Cost resolution order and the historical-accuracy release gate.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Domain\CostType;
use Oxysoft\OxyProfit\Domain\Flag;
use Oxysoft\OxyProfit\Domain\LedgerEvent;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\OrderInput;
use Oxysoft\OxyProfit\Domain\OrderItemInput;
use Oxysoft\OxyProfit\Engine\CostEngine;
use Oxysoft\OxyProfit\Engine\CostQuery;
use Oxysoft\OxyProfit\Engine\ProfitEngine;
use Oxysoft\OxyProfit\Engine\SnapshotFactory;
use Oxysoft\OxyProfit\Tests\Support\InMemoryCostSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( CostEngine::class )]
#[CoversClass( SnapshotFactory::class )]
final class CostEngineTest extends TestCase {

	public function test_it_returns_null_when_no_source_knows(): void {
		$engine = new CostEngine( array( new InMemoryCostSource() ) );

		$this->assertNull( $engine->resolve( $this->query( 101, 0 ) ) );
	}

	public function test_a_resolved_zero_is_an_answer_not_an_absence(): void {
		$source = ( new InMemoryCostSource() )->set( 101, 0, CostType::COGS, '0.00' );
		$engine = new CostEngine( array( $source ) );

		$resolved = $engine->resolve( $this->query( 101, 0 ) );

		$this->assertNotNull( $resolved );
		$this->assertSame( 0, $resolved->amount->minor() );
	}

	public function test_the_first_source_that_answers_wins(): void {
		$authoritative = ( new InMemoryCostSource( 'history' ) )->set( 101, 0, CostType::COGS, '12.00' );
		$fallback      = ( new InMemoryCostSource( 'native' ) )->set( 101, 0, CostType::COGS, '99.00' );

		$engine = new CostEngine( array( $authoritative, $fallback ) );

		$resolved = $engine->resolve( $this->query( 101, 0 ) );

		$this->assertSame( 1200, $resolved?->amount->minor() );
		$this->assertSame( 'history', $resolved?->source );
	}

	public function test_a_variation_cost_beats_the_parent(): void {
		$source = ( new InMemoryCostSource() )
			->set( 101, 0, CostType::COGS, '12.00' )
			->set( 101, 202, CostType::COGS, '14.50' );

		$engine   = new CostEngine( array( $source ) );
		$resolved = $engine->resolve( $this->query( 101, 202 ) );

		$this->assertSame( 1450, $resolved?->amount->minor() );
		$this->assertFalse( $resolved?->from_parent );
	}

	public function test_a_variation_without_its_own_cost_falls_back_to_the_parent(): void {
		$source = ( new InMemoryCostSource() )->set( 101, 0, CostType::COGS, '12.00' );

		$engine   = new CostEngine( array( $source ) );
		$resolved = $engine->resolve( $this->query( 101, 202 ) );

		$this->assertSame( 1200, $resolved?->amount->minor() );
		$this->assertTrue( $resolved?->from_parent, 'the fallback must be visible on the snapshot' );
	}

	public function test_an_earlier_source_answering_for_the_parent_beats_a_later_one_for_the_variation(): void {
		$history = ( new InMemoryCostSource( 'history' ) )->set( 101, 0, CostType::COGS, '12.00' );
		$native  = ( new InMemoryCostSource( 'native' ) )->set( 101, 202, CostType::COGS, '14.50' );

		$engine   = new CostEngine( array( $history, $native ) );
		$resolved = $engine->resolve( $this->query( 101, 202 ) );

		$this->assertSame( 'history', $resolved?->source );
	}

	/**
	 * Release gate, docs/test-plan.md S16 and master prompt section 73.
	 *
	 * Order A must keep its original cost of goods no matter what happens to
	 * the product's cost afterwards. This is the single most important
	 * guarantee in the plugin.
	 */
	public function test_s16_release_gate_a_cost_change_never_moves_a_past_order(): void {
		$source = ( new InMemoryCostSource( 'history' ) )
			->set( 101, 0, CostType::COGS, '10.00', '2026-01-01' );

		$factory = new SnapshotFactory( new CostEngine( array( $source ) ) );
		$engine  = new ProfitEngine();

		$snapshot_a = $factory->create( $this->order( 5001, '2026-02-10' ) );
		$result_a   = $engine->calculate( $snapshot_a );

		$this->assertSame( 2000, $result_a->contribution_profit()->minor(), 'order A profit' );
		$this->assertSame( 6667, $result_a->margin_bp(), 'order A margin' );

		// The supplier raises the price.
		$source->set( 101, 0, CostType::COGS, '15.00', '2026-03-01' );

		$result_b = $engine->calculate( $factory->create( $this->order( 5002, '2026-03-15' ) ) );

		$this->assertSame( 1500, $result_b->contribution_profit()->minor(), 'order B profit' );
		$this->assertSame( 5000, $result_b->margin_bp(), 'order B margin' );

		// It rises again, and order A is rebuilt from scratch.
		$source->set( 101, 0, CostType::COGS, '21.00', '2026-07-01' );

		$rebuilt_a = $engine->calculate( $factory->create( $this->order( 5001, '2026-02-10' ) ) );

		$this->assertSame( 2000, $rebuilt_a->contribution_profit()->minor() );

		// And even a retroactive edit of the history cannot reach the stored
		// snapshot, which is the calculation the merchant already saw.
		$source->set( 101, 0, CostType::COGS, '21.00', '2020-01-01' );

		$recalculated_from_snapshot = $engine->calculate( $snapshot_a );

		$this->assertSame(
			2000,
			$recalculated_from_snapshot->contribution_profit()->minor(),
			'recalculating from the snapshot must reproduce the original figure'
		);
	}

	public function test_a_snapshot_without_a_cost_carries_the_missing_cost_flag(): void {
		$factory = new SnapshotFactory( new CostEngine( array( new InMemoryCostSource() ) ) );

		$snapshot = $factory->create( $this->order( 5003, '2026-02-10' ) );

		$this->assertSame( array( Flag::MISSING_COST ), $snapshot->flags );
		$this->assertNull( $snapshot->items[0]->unit_cogs );
	}

	/**
	 * Build a one-line order of a single unit at 30.00.
	 *
	 * @param int    $order_id Order id.
	 * @param string $date     Order date, "Y-m-d".
	 * @return OrderInput
	 */
	private function order( int $order_id, string $date ): OrderInput {
		$price = Money::from_decimal_string( '30.00', 'EUR' );

		return new OrderInput(
			$order_id,
			'EUR',
			'EUR',
			LedgerEvent::RATE_SCALE,
			$date . ' 09:00:00',
			$date,
			$date,
			array( new OrderItemInput( $order_id * 10, 101, 0, 0, 10000, $price, $price ) ),
			Money::zero( 'EUR' )
		);
	}

	/**
	 * Build a cost-of-goods query.
	 *
	 * @param int $product_id   Product id.
	 * @param int $variation_id Variation id.
	 * @return CostQuery
	 */
	private function query( int $product_id, int $variation_id ): CostQuery {
		return new CostQuery( $product_id, $variation_id, CostType::COGS, '2026-08-11', 'EUR' );
	}
}
