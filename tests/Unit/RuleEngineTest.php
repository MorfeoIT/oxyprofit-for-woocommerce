<?php
/**
 * Fee rules: matching, precedence and the amounts they produce.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\FeeBase;
use Oxysoft\OxyProfit\Domain\FeeRule;
use Oxysoft\OxyProfit\Domain\FeeType;
use Oxysoft\OxyProfit\Domain\ItemSnapshot;
use Oxysoft\OxyProfit\Domain\LedgerEvent;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\OrderContext;
use Oxysoft\OxyProfit\Domain\OrderSnapshot;
use Oxysoft\OxyProfit\Domain\RuleConditions;
use Oxysoft\OxyProfit\Engine\ManualOrderCost;
use Oxysoft\OxyProfit\Engine\OrderCostResolver;
use Oxysoft\OxyProfit\Engine\ProfitEngine;
use Oxysoft\OxyProfit\Engine\RuleMatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass( FeeRule::class )]
#[CoversClass( RuleConditions::class )]
#[CoversClass( RuleMatcher::class )]
#[CoversClass( OrderCostResolver::class )]
#[CoversClass( OrderContext::class )]
final class RuleEngineTest extends TestCase {

	private RuleMatcher $matcher;
	private OrderCostResolver $resolver;

	protected function setUp(): void {
		$this->matcher  = new RuleMatcher();
		$this->resolver = new OrderCostResolver( $this->matcher );
	}

	// ------------------------------------------------------------- amounts.

	public function test_s03_percentage_only_on_product_revenue(): void {
		$rule = $this->rule( 1, FeeType::GATEWAY, 290, '0', FeeBase::PRODUCT_REVENUE_NET );

		$this->assertSame( 232, $rule->amount( $this->context( '80.00' ) )->minor() );
	}

	public function test_s04_fixed_only(): void {
		$rule = $this->rule( 1, FeeType::GATEWAY, 0, '0.35', FeeBase::PRODUCT_REVENUE_NET );

		$this->assertSame( 35, $rule->amount( $this->context( '20.00' ) )->minor() );
	}

	public function test_s11_percentage_plus_fixed_on_the_order_total(): void {
		$rule    = $this->rule( 1, FeeType::GATEWAY, 150, '0.25', FeeBase::ORDER_TOTAL );
		$context = $this->context( '100.00', shipping: '5.00' );

		// 105.00 x 1.5% = 1.575 -> 1.58, plus the fixed 0.25.
		$this->assertSame( 183, $rule->amount( $context )->minor() );
	}

	public function test_the_base_changes_the_amount(): void {
		$context = $this->context( '100.00', shipping: '5.00', gross: '120.00' );

		$net      = $this->rule( 1, FeeType::GATEWAY, 1000, '0', FeeBase::PRODUCT_REVENUE_NET );
		$gross    = $this->rule( 2, FeeType::GATEWAY, 1000, '0', FeeBase::PRODUCT_REVENUE_GROSS );
		$total    = $this->rule( 3, FeeType::GATEWAY, 1000, '0', FeeBase::ORDER_TOTAL );

		$this->assertSame( 1000, $net->amount( $context )->minor(), '10% of 100.00' );
		$this->assertSame( 1200, $gross->amount( $context )->minor(), '10% of 120.00' );
		$this->assertSame( 1050, $total->amount( $context )->minor(), '10% of 105.00' );
	}

	public function test_a_payment_fee_is_taken_on_the_money_that_moved_vat_included(): void {
		$rule = $this->rule( 1, FeeType::GATEWAY, 150, '0.25', FeeBase::AMOUNT_PAID );

		// 122.00 paid on 100.00 of goods: 1.83 and not 1.50, plus the fixed 0.25.
		$this->assertSame( 208, $rule->amount( $this->context( '100.00', paid: '122.00' ) )->minor() );
		$this->assertSame( 175, $rule->amount( $this->context( '100.00' ) )->minor(), 'the order total when the amount is unknown' );
	}

	public function test_an_order_that_costs_nothing_has_no_payment_fee(): void {
		$rule = $this->rule( 1, FeeType::GATEWAY, 0, '0.25', FeeBase::AMOUNT_PAID );

		$this->assertTrue( $rule->applies_to( $this->context( '10.00' ) ) );
		$this->assertFalse( $rule->applies_to( $this->context( '0' ) ) );
	}

	public function test_an_order_that_ships_nothing_has_no_shipping_cost(): void {
		$rule = $this->rule( 1, FeeType::SHIPPING, 0, '6.40', FeeBase::ORDER_TOTAL );

		$this->assertTrue( $rule->applies_to( $this->context( '10.00' ) ) );
		$this->assertFalse( $rule->applies_to( $this->context( '10.00', method: '' ) ) );
	}

	public function test_the_fixed_part_follows_the_currency_of_the_order(): void {
		$rule    = $this->rule( 1, FeeType::GATEWAY, 150, '1.00', FeeBase::ORDER_TOTAL );
		$dollars = $rule->in_currency( 'USD', 1100000000000 );

		$this->assertSame( 110, $dollars->fixed->minor() );
		$this->assertSame( 'USD', $dollars->fixed->currency() );
		$this->assertSame( 150, $dollars->percentage_bp );
		$this->assertSame( $rule, $rule->in_currency( 'EUR', 1100000000000 ), 'nothing to convert' );
	}

	public function test_a_rule_survives_being_kept_with_an_order(): void {
		$rule = $this->rule( 7, FeeType::GATEWAY, 290, '0.35', FeeBase::AMOUNT_PAID, new RuleConditions( gateway: 'stripe', country: 'DE' ), 20, true );
		$json = json_decode( (string) json_encode( $rule->to_array() ), true );

		$this->assertEquals( $rule, FeeRule::from_array( $json ) );
	}

	public function test_an_unreadable_stored_rule_is_refused_rather_than_guessed_at(): void {
		$stored = $this->rule( 1, FeeType::GATEWAY, 290, '0', FeeBase::ORDER_TOTAL )->to_array();

		$this->assertNull( FeeRule::from_array( array( 'base' => 'something_else' ) + $stored ) );
		$this->assertNull( FeeRule::from_array( array( 'type' => 'something_else' ) + $stored ) );
		$this->assertNull( FeeRule::from_array( array() ) );
	}

	#[DataProvider( 'percentages' )]
	public function test_a_typed_percentage_is_read( string $typed, ?int $expected ): void {
		if ( null === $expected ) {
			$this->expectException( \InvalidArgumentException::class );
		}

		$this->assertSame( $expected, FeeRule::percentage_from_string( $typed ) );
	}

	/**
	 * @return array<string, array{string, int|null}>
	 */
	public static function percentages(): array {
		return array(
			'dot'               => array( '1.5', 150 ),
			'comma'             => array( '1,5', 150 ),
			'with the sign'     => array( ' 2,90 % ', 290 ),
			'one hundredth'     => array( '0.05', 5 ),
			'whole'             => array( '3', 300 ),
			'nothing'           => array( '', 0 ),
			'all of it'         => array( '100', 10000 ),
			'more than all'     => array( '100.01', null ),
			'too many decimals' => array( '1.255', null ),
			'negative'          => array( '-1', null ),
			'words'             => array( 'abc', null ),
		);
	}

	// ------------------------------------------------------------ matching.

	public function test_a_rule_matches_only_its_gateway(): void {
		$paypal = $this->rule(
			1,
			FeeType::GATEWAY,
			340,
			'0.35',
			FeeBase::ORDER_TOTAL,
			new RuleConditions( gateway: 'paypal' )
		);

		$this->assertTrue( $paypal->applies_to( $this->context( '50.00', gateway: 'paypal' ) ) );
		$this->assertFalse( $paypal->applies_to( $this->context( '50.00', gateway: 'stripe' ) ) );
	}

	public function test_conditions_ignore_case(): void {
		$rule = $this->rule(
			1,
			FeeType::GATEWAY,
			100,
			'0',
			FeeBase::ORDER_TOTAL,
			new RuleConditions( gateway: 'PayPal', country: 'de' )
		);

		$this->assertTrue(
			$rule->applies_to( $this->context( '50.00', gateway: 'paypal', country: 'DE' ) )
		);
	}

	public function test_an_unset_condition_restricts_nothing(): void {
		$rule = $this->rule( 1, FeeType::GATEWAY, 100, '0', FeeBase::ORDER_TOTAL );

		$this->assertTrue( $rule->applies_to( $this->context( '50.00', gateway: 'anything' ) ) );
		$this->assertSame( 0, $rule->specificity() );
	}

	public function test_order_total_bounds_are_inclusive(): void {
		$rule = $this->rule(
			1,
			FeeType::GATEWAY,
			100,
			'0',
			FeeBase::ORDER_TOTAL,
			new RuleConditions(
				order_total_min: Money::from_decimal_string( '50.00', 'EUR' ),
				order_total_max: Money::from_decimal_string( '100.00', 'EUR' )
			)
		);

		$this->assertFalse( $rule->applies_to( $this->context( '49.99' ) ) );
		$this->assertTrue( $rule->applies_to( $this->context( '50.00' ) ) );
		$this->assertTrue( $rule->applies_to( $this->context( '100.00' ) ) );
		$this->assertFalse( $rule->applies_to( $this->context( '100.01' ) ) );
	}

	public function test_a_rule_can_require_a_category_in_the_order(): void {
		$rule = $this->rule(
			1,
			FeeType::AFFILIATE,
			500,
			'0',
			FeeBase::PRODUCT_REVENUE_NET,
			new RuleConditions( category_id: 42 )
		);

		$this->assertTrue( $rule->applies_to( $this->context( '50.00', categories: array( 7, 42 ) ) ) );
		$this->assertFalse( $rule->applies_to( $this->context( '50.00', categories: array( 7 ) ) ) );
	}

	// ---------------------------------------------------------- precedence.

	public function test_higher_priority_wins(): void {
		$rules = array(
			$this->rule( 1, FeeType::GATEWAY, 100, '0', FeeBase::ORDER_TOTAL, null, priority: 10 ),
			$this->rule( 2, FeeType::GATEWAY, 200, '0', FeeBase::ORDER_TOTAL, null, priority: 50 ),
		);

		$matched = $this->matcher->match( $rules, $this->context( '100.00' ) );

		$this->assertCount( 1, $matched );
		$this->assertSame( 2, $matched[0]->id );
	}

	public function test_at_equal_priority_the_more_specific_rule_wins(): void {
		$rules = array(
			$this->rule( 1, FeeType::GATEWAY, 100, '0', FeeBase::ORDER_TOTAL, new RuleConditions( gateway: 'paypal' ) ),
			$this->rule(
				2,
				FeeType::GATEWAY,
				200,
				'0',
				FeeBase::ORDER_TOTAL,
				new RuleConditions( gateway: 'paypal', country: 'DE' )
			),
		);

		$matched = $this->matcher->match( $rules, $this->context( '100.00', gateway: 'paypal', country: 'DE' ) );

		$this->assertCount( 1, $matched );
		$this->assertSame( 2, $matched[0]->id, 'PayPal-in-Germany beats PayPal-anywhere' );
	}

	public function test_at_equal_specificity_the_lower_id_wins_so_the_result_is_stable(): void {
		$rules = array(
			$this->rule( 9, FeeType::GATEWAY, 900, '0', FeeBase::ORDER_TOTAL ),
			$this->rule( 3, FeeType::GATEWAY, 300, '0', FeeBase::ORDER_TOTAL ),
		);

		$matched = $this->matcher->match( $rules, $this->context( '100.00' ) );

		$this->assertSame( 3, $matched[0]->id );
	}

	public function test_rules_of_one_type_do_not_stack_by_default(): void {
		$rules = array(
			$this->rule( 1, FeeType::GATEWAY, 100, '0', FeeBase::ORDER_TOTAL ),
			$this->rule( 2, FeeType::GATEWAY, 200, '0', FeeBase::ORDER_TOTAL ),
			$this->rule( 3, FeeType::GATEWAY, 300, '0', FeeBase::ORDER_TOTAL ),
		);

		$costs = $this->resolver->resolve( $this->context( '100.00' ), $rules );

		$this->assertCount( 1, $costs, 'a store with three overlapping rules is charged once' );
		$this->assertSame( 100, $costs[0]->magnitude->minor() );
	}

	public function test_a_stackable_rule_applies_on_top(): void {
		$rules = array(
			$this->rule( 1, FeeType::GATEWAY, 100, '0', FeeBase::ORDER_TOTAL ),
			$this->rule( 2, FeeType::GATEWAY, 0, '0.20', FeeBase::ORDER_TOTAL, null, stackable: true ),
		);

		$costs = $this->resolver->resolve( $this->context( '100.00' ), $rules );

		$this->assertCount( 2, $costs );
		$this->assertSame( 120, $this->resolver->total( $costs, 'EUR' )->minor() );
	}

	public function test_disabled_rules_are_ignored(): void {
		$rules = array(
			$this->rule( 1, FeeType::GATEWAY, 100, '0', FeeBase::ORDER_TOTAL, null, enabled: false ),
		);

		$this->assertSame( array(), $this->resolver->resolve( $this->context( '100.00' ), $rules ) );
	}

	public function test_different_fee_types_coexist(): void {
		$rules = array(
			$this->rule( 1, FeeType::GATEWAY, 290, '0', FeeBase::ORDER_TOTAL ),
			$this->rule( 2, FeeType::SHIPPING, 0, '6.40', FeeBase::ORDER_TOTAL ),
			$this->rule( 3, FeeType::PACKAGING, 0, '0.80', FeeBase::ORDER_TOTAL ),
		);

		$costs = $this->resolver->resolve( $this->context( '100.00' ), $rules );

		$types = array_map( static fn ( $cost ) => $cost->type, $costs );

		$this->assertCount( 3, $costs );
		$this->assertContains( EventType::GATEWAY_FEE, $types );
		$this->assertContains( EventType::SHIPPING_COST, $types );
		$this->assertContains( EventType::PACKAGING, $types );
	}

	public function test_a_rule_that_costs_nothing_produces_no_event(): void {
		$rules = array( $this->rule( 1, FeeType::GATEWAY, 0, '0', FeeBase::ORDER_TOTAL ) );

		$this->assertSame( array(), $this->resolver->resolve( $this->context( '100.00' ), $rules ) );
	}

	// ------------------------------------------------------ manual entries.

	public function test_a_manual_cost_replaces_the_rule_of_the_same_type(): void {
		$rules  = array( $this->rule( 1, FeeType::SHIPPING, 0, '6.40', FeeBase::ORDER_TOTAL ) );
		$manual = array(
			new ManualOrderCost( FeeType::SHIPPING, Money::from_decimal_string( '9.15', 'EUR' ), 'carrier invoice' ),
		);

		$costs = $this->resolver->resolve( $this->context( '100.00' ), $rules, $manual );

		$this->assertCount( 1, $costs, 'the estimate is replaced, not added to' );
		$this->assertSame( 915, $costs[0]->magnitude->minor() );
		$this->assertSame( 'manual:shipping:0', $costs[0]->source_reference );
	}

	public function test_a_manual_cost_leaves_other_types_alone(): void {
		$rules  = array( $this->rule( 1, FeeType::GATEWAY, 290, '0', FeeBase::ORDER_TOTAL ) );
		$manual = array(
			new ManualOrderCost( FeeType::SHIPPING, Money::from_decimal_string( '9.15', 'EUR' ), 'carrier invoice' ),
		);

		$costs = $this->resolver->resolve( $this->context( '100.00' ), $rules, $manual );

		$this->assertCount( 2, $costs );
		$this->assertSame( 1205, $this->resolver->total( $costs, 'EUR' )->minor() );
	}

	public function test_several_manual_entries_of_one_type_are_distinguishable(): void {
		$manual = array(
			new ManualOrderCost( FeeType::OTHER, Money::from_decimal_string( '2.00', 'EUR' ), 'customs', 0 ),
			new ManualOrderCost( FeeType::OTHER, Money::from_decimal_string( '3.00', 'EUR' ), 'insurance', 1 ),
		);

		$costs = $this->resolver->resolve( $this->context( '100.00' ), array(), $manual );

		$this->assertCount( 2, $costs );
		$this->assertNotSame( $costs[0]->source_reference, $costs[1]->source_reference );
	}

	// ------------------------------------------------------- serialisation.

	public function test_conditions_survive_a_round_trip_through_storage(): void {
		$original = new RuleConditions(
			gateway: 'paypal',
			country: 'DE',
			category_id: 42,
			coupon: 'SUMMER20',
			order_total_min: Money::from_decimal_string( '50.00', 'EUR' ),
			quantity_max_scaled: 30000
		);

		$restored = RuleConditions::from_array(
			(array) json_decode( (string) json_encode( $original->to_array() ), true )
		);

		$this->assertSame( 'paypal', $restored->gateway );
		$this->assertSame( 'DE', $restored->country );
		$this->assertSame( 42, $restored->category_id );
		$this->assertSame( 'SUMMER20', $restored->coupon );
		$this->assertSame( 5000, $restored->order_total_min?->minor() );
		$this->assertSame( 'EUR', $restored->order_total_min?->currency() );
		$this->assertSame( 30000, $restored->quantity_max_scaled );
		$this->assertSame( $original->specificity(), $restored->specificity() );
	}

	public function test_unset_conditions_are_not_stored_at_all(): void {
		$stored = ( new RuleConditions( gateway: 'stripe' ) )->to_array();

		$this->assertSame( array( 'gateway' => 'stripe' ), $stored );
	}

	public function test_unreadable_stored_conditions_restrict_nothing(): void {
		$restored = RuleConditions::from_array( array( 'gateway' => '', 'nonsense' => true ) );

		$this->assertTrue( $restored->is_unconditional() );
	}

	// ---------------------------------------------------- end to end (S01).

	public function test_s01_reproduced_through_the_rule_engine(): void {
		$context = $this->context( '100.00', gateway: 'stripe' );

		$rules = array(
			$this->rule( 1, FeeType::GATEWAY, 290, '0', FeeBase::ORDER_TOTAL ),
			$this->rule( 2, FeeType::SHIPPING, 0, '7.00', FeeBase::ORDER_TOTAL ),
		);

		$costs = $this->resolver->resolve( $context, $rules );

		$snapshot = new OrderSnapshot(
			4242,
			'EUR',
			'EUR',
			LedgerEvent::RATE_SCALE,
			'2026-08-11 09:00:00',
			'2026-08-11',
			array(
				new ItemSnapshot(
					1,
					101,
					0,
					0,
					10000,
					Money::from_decimal_string( '100.00', 'EUR' ),
					Money::from_decimal_string( '100.00', 'EUR' ),
					Money::from_decimal_string( '45.00', 'EUR' ),
					Money::from_decimal_string( '1.00', 'EUR' )
				),
			),
			Money::zero( 'EUR' ),
			$costs
		);

		$result = ( new ProfitEngine() )->calculate( $snapshot );

		// 100.00 − 45.00 − 1.00 − 7.00 − 2.90 = 44.10, the reference fixture.
		$this->assertSame( 4410, $result->contribution_profit()->minor() );
		$this->assertSame( 4410, $result->margin_bp() );
	}

	// -------------------------------------------------------------- helpers.

	/**
	 * Build a rule with sensible defaults.
	 *
	 * @param int                 $id            Identifier.
	 * @param FeeType             $type          Fee type.
	 * @param int                 $percentage_bp Rate in basis points.
	 * @param string              $fixed         Fixed part as a decimal string.
	 * @param FeeBase             $base          Percentage base.
	 * @param RuleConditions|null $conditions    Conditions, or none.
	 * @param int                 $priority      Priority.
	 * @param bool                $stackable     Whether it stacks.
	 * @param bool                $enabled       Whether it is active.
	 * @return FeeRule
	 */
	private function rule(
		int $id,
		FeeType $type,
		int $percentage_bp,
		string $fixed,
		FeeBase $base,
		?RuleConditions $conditions = null,
		int $priority = 10,
		bool $stackable = false,
		bool $enabled = true
	): FeeRule {
		return new FeeRule(
			$id,
			$type,
			'rule ' . $id,
			$percentage_bp,
			Money::from_decimal_string( $fixed, 'EUR' ),
			$base,
			$conditions ?? new RuleConditions(),
			$priority,
			$stackable,
			$enabled
		);
	}

	/**
	 * Build an order context.
	 *
	 * @param string      $net        Product revenue after discounts.
	 * @param string      $shipping   Shipping charged.
	 * @param string|null $gross      Product revenue before discounts, defaults to $net.
	 * @param string      $gateway    Payment method.
	 * @param string      $country    Country code.
	 * @param list<int>   $categories Categories in the order.
	 * @param string      $method     Shipping method.
	 * @param string|null $paid       Amount paid, tax included.
	 * @return OrderContext
	 */
	private function context(
		string $net,
		string $shipping = '0',
		?string $gross = null,
		string $gateway = '',
		string $country = '',
		array $categories = array(),
		string $method = 'flat_rate',
		?string $paid = null
	): OrderContext {
		return new OrderContext(
			'EUR',
			Money::from_decimal_string( $gross ?? $net, 'EUR' ),
			Money::from_decimal_string( $net, 'EUR' ),
			Money::from_decimal_string( $shipping, 'EUR' ),
			10000,
			$gateway,
			$method,
			$country,
			array(),
			array(),
			array(),
			array(),
			$categories,
			null === $paid ? null : Money::from_decimal_string( $paid, 'EUR' )
		);
	}
}
