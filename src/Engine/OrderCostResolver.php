<?php
/**
 * Turns fee rules and manual entries into order-level costs.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Engine;

use Oxysoft\OxyProfit\Domain\FeeRule;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\OrderContext;
use Oxysoft\OxyProfit\Domain\OrderLevelCost;

/**
 * The bridge between "what does this store charge" and "what did this order
 * cost".
 *
 * Manual entries win over rules of the same type: someone who typed a real
 * shipping invoice into an order knows better than a rule that guessed at it.
 */
final class OrderCostResolver {

	/**
	 * Take the matcher that decides which rules apply.
	 *
	 * @param RuleMatcher $matcher Rule selection.
	 */
	public function __construct( private readonly RuleMatcher $matcher ) {
	}

	/**
	 * Resolve every order-level cost.
	 *
	 * @param OrderContext          $context The order being priced.
	 * @param list<FeeRule>         $rules   Rules configured for the store.
	 * @param list<ManualOrderCost> $manual  Costs entered on the order itself.
	 * @return list<OrderLevelCost>
	 */
	public function resolve( OrderContext $context, array $rules, array $manual = array() ): array {
		$costs     = array();
		$overruled = array();

		foreach ( $manual as $entry ) {
			if ( $entry->amount->is_zero() ) {
				continue;
			}

			$overruled[ $entry->type->value ] = true;

			$costs[] = new OrderLevelCost(
				$entry->type->event_type(),
				$entry->amount,
				$entry->reference()
			);
		}

		foreach ( $this->matcher->match( $rules, $context ) as $rule ) {
			// A figure typed onto the order replaces the rule's estimate for
			// that kind of cost; it does not add to it.
			if ( isset( $overruled[ $rule->type->value ] ) ) {
				continue;
			}

			$amount = $rule->amount( $context );

			if ( $amount->is_zero() ) {
				continue;
			}

			$costs[] = new OrderLevelCost( $rule->type->event_type(), $amount, $rule->reference() );
		}

		return $costs;
	}

	/**
	 * The sum of the costs, for a quick total.
	 *
	 * @param list<OrderLevelCost> $costs    Costs to add up.
	 * @param string               $currency Currency of the result.
	 * @return Money
	 */
	public function total( array $costs, string $currency ): Money {
		$total = Money::zero( $currency );

		foreach ( $costs as $cost ) {
			$total = $total->add( $cost->magnitude );
		}

		return $total;
	}
}
