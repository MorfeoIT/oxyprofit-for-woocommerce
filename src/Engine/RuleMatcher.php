<?php
/**
 * Decides which fee rules apply to an order.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Engine;

use Oxysoft\OxyProfit\Domain\FeeRule;
use Oxysoft\OxyProfit\Domain\FeeType;
use Oxysoft\OxyProfit\Domain\OrderContext;

/**
 * One winner per fee type, plus anything explicitly marked stackable.
 *
 * Rules not stacking by default is the safer error: a store that writes two
 * overlapping gateway rules gets charged once, not twice. Stacking has to be
 * asked for.
 *
 * See docs/profit-formulas.md section 5.4.
 */
final class RuleMatcher {

	/**
	 * The rules that apply to an order, in a stable order.
	 *
	 * Within a fee type: every matching stackable rule applies, plus the single
	 * best non-stackable one. "Best" is highest priority, then most specific,
	 * then lowest id — so the outcome never depends on the order rows came back
	 * from the database in.
	 *
	 * @param list<FeeRule> $rules   Rules to consider.
	 * @param OrderContext  $context The order being priced.
	 * @return list<FeeRule>
	 */
	public function match( array $rules, OrderContext $context ): array {
		$applicable = array();

		foreach ( $rules as $rule ) {
			if ( $rule->applies_to( $context ) ) {
				$applicable[] = $rule;
			}
		}

		usort( $applicable, array( $this, 'compare' ) );

		$selected = array();
		$claimed  = array();

		foreach ( $applicable as $rule ) {
			if ( $rule->stackable ) {
				$selected[] = $rule;

				continue;
			}

			$type = $rule->type->value;

			if ( isset( $claimed[ $type ] ) ) {
				continue;
			}

			$claimed[ $type ] = true;
			$selected[]       = $rule;
		}

		return $selected;
	}

	/**
	 * The winning rule for one fee type, or null.
	 *
	 * @param list<FeeRule> $rules   Rules to consider.
	 * @param OrderContext  $context The order being priced.
	 * @param FeeType       $type    Fee type wanted.
	 * @return FeeRule|null
	 */
	public function best_for( array $rules, OrderContext $context, FeeType $type ): ?FeeRule {
		foreach ( $this->match( $rules, $context ) as $rule ) {
			if ( $rule->type === $type && ! $rule->stackable ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * Ordering: priority, then specificity, then id. All descending but the id.
	 *
	 * @param FeeRule $left  First rule.
	 * @param FeeRule $right Second rule.
	 * @return int
	 */
	private function compare( FeeRule $left, FeeRule $right ): int {
		if ( $left->priority !== $right->priority ) {
			return $right->priority <=> $left->priority;
		}

		if ( $left->specificity() !== $right->specificity() ) {
			return $right->specificity() <=> $left->specificity();
		}

		return $left->id <=> $right->id;
	}
}
