<?php
/**
 * A rule that produces an order-level cost.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * A percentage, a fixed amount, or both, applied when its conditions hold.
 *
 * The shape covers what payment processors actually charge: "1.5% + €0.25",
 * "3.4% + €0.35 outside the EU", "€0.30 flat". Marketplaces, affiliate schemes
 * and flat shipping costs use the same shape.
 *
 * See docs/profit-formulas.md section 5.3.
 */
final class FeeRule {

	/**
	 * Define a fee.
	 *
	 * @param int            $id            Identifier, used to break ties and to trace the event.
	 * @param FeeType        $type          What kind of cost this produces.
	 * @param string         $label         Human-readable name, shown in the breakdown.
	 * @param int            $percentage_bp Rate in basis points; 150 is 1.5%.
	 * @param Money          $fixed         Fixed component, may be zero.
	 * @param FeeBase        $base          What the percentage applies to.
	 * @param RuleConditions $conditions    When the rule applies.
	 * @param int            $priority      Higher wins. Ties fall to specificity, then to id.
	 * @param bool           $stackable     Whether this applies on top of the winning rule.
	 * @param bool           $enabled       Whether the rule is considered at all.
	 */
	public function __construct(
		public readonly int $id,
		public readonly FeeType $type,
		public readonly string $label,
		public readonly int $percentage_bp,
		public readonly Money $fixed,
		public readonly FeeBase $base,
		public readonly RuleConditions $conditions,
		public readonly int $priority = 10,
		public readonly bool $stackable = false,
		public readonly bool $enabled = true
	) {
	}

	/**
	 * Whether this rule applies to an order.
	 *
	 * @param OrderContext $context The order being priced.
	 * @return bool
	 */
	public function applies_to( OrderContext $context ): bool {
		return $this->enabled && $this->conditions->matches( $context );
	}

	/**
	 * What this rule costs on a given order.
	 *
	 * The percentage and the fixed part are added after the percentage has been
	 * rounded once, which is what processors do and what the worked examples in
	 * the formulas document assume.
	 *
	 * @param OrderContext $context The order being priced.
	 * @return Money
	 */
	public function amount( OrderContext $context ): Money {
		$base = $context->base( $this->base );

		return $base->percentage( $this->percentage_bp )->add( $this->fixed );
	}

	/**
	 * How specific this rule is, for tie-breaking.
	 *
	 * @return int
	 */
	public function specificity(): int {
		return $this->conditions->specificity();
	}

	/**
	 * Reference recorded on the ledger event, so a figure can be traced back to
	 * the rule that produced it.
	 *
	 * @return string
	 */
	public function reference(): string {
		return 'rule:' . $this->id;
	}
}
