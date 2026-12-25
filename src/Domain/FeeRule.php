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
	 * Two things are settled here rather than left to the conditions, because
	 * no merchant would think of writing them down: an order that ships nothing
	 * has no shipping cost, and an order that costs nothing has no payment fee.
	 *
	 * @param OrderContext $context The order being priced.
	 * @return bool
	 */
	public function applies_to( OrderContext $context ): bool {
		if ( ! $this->enabled || ! $this->conditions->matches( $context ) ) {
			return false;
		}

		return match ( $this->type ) {
			FeeType::SHIPPING => '' !== $context->shipping_method,
			FeeType::GATEWAY  => ! $context->amount_paid()->is_zero(),
			default           => true,
		};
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
	 * The same rule with its fixed part expressed in another currency.
	 *
	 * A rule is written in the store's currency and an order can be in any
	 * other. The percentage needs no conversion; the fixed part does, and
	 * without one the two amounts cannot be added at all.
	 *
	 * @param string $currency    Currency of the order.
	 * @param int    $rate_scaled Rate from the rule's currency to it, multiplied by 10^12.
	 * @return self
	 */
	public function in_currency( string $currency, int $rate_scaled ): self {
		if ( $this->fixed->currency() === $currency ) {
			return $this;
		}

		return new self(
			$this->id,
			$this->type,
			$this->label,
			$this->percentage_bp,
			$this->fixed->convert_to( $currency, $rate_scaled ),
			$this->base,
			$this->conditions,
			$this->priority,
			$this->stackable,
			$this->enabled
		);
	}

	/**
	 * Render for storage next to an order it applied to.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'            => $this->id,
			'type'          => $this->type->value,
			'label'         => $this->label,
			'percentage_bp' => $this->percentage_bp,
			'fixed_minor'   => $this->fixed->minor(),
			'currency'      => $this->fixed->currency(),
			'base'          => $this->base->value,
			'conditions'    => $this->conditions->to_array(),
			'priority'      => $this->priority,
			'stackable'     => $this->stackable,
		);
	}

	/**
	 * Rebuild from what to_array() stored, or null when it cannot be read.
	 *
	 * An unknown type or base is refused rather than guessed at: a fee applied
	 * on the wrong base is wrong silently.
	 *
	 * @param array<string, mixed> $data Stored rule.
	 * @return self|null
	 */
	public static function from_array( array $data ): ?self {
		$type = FeeType::tryFrom( (string) ( $data['type'] ?? '' ) );
		$base = FeeBase::tryFrom( (string) ( $data['base'] ?? '' ) );

		if ( null === $type || null === $base || ! isset( $data['currency'] ) ) {
			return null;
		}

		$conditions = $data['conditions'] ?? array();

		return new self(
			(int) ( $data['id'] ?? 0 ),
			$type,
			(string) ( $data['label'] ?? '' ),
			(int) ( $data['percentage_bp'] ?? 0 ),
			Money::from_minor( (int) ( $data['fixed_minor'] ?? 0 ), (string) $data['currency'] ),
			$base,
			RuleConditions::from_array( is_array( $conditions ) ? $conditions : array() ),
			(int) ( $data['priority'] ?? 10 ),
			(bool) ( $data['stackable'] ?? false )
		);
	}

	/**
	 * Read a percentage a person typed into basis points.
	 *
	 * "1.5", "1,5" and "1,5 %" are all 150. More than two decimals is refused
	 * instead of rounded: the rule would otherwise charge a rate nobody wrote.
	 *
	 * @param string $typed What was typed; empty means no percentage.
	 * @return int
	 * @throws \InvalidArgumentException When it is not a percentage from 0 to 100.
	 */
	public static function percentage_from_string( string $typed ): int {
		$value = preg_replace( '/[\s\x{00A0}\x{202F}%]/u', '', $typed ) ?? '';

		if ( '' === $value ) {
			return 0;
		}

		if ( 1 !== preg_match( '/^(\d{1,3})(?:[.,](\d{1,2}))?$/', $value, $matches ) ) {
			throw new \InvalidArgumentException( 'Not a percentage with at most two decimals.' );
		}

		$basis_points = (int) $matches[1] * 100 + (int) str_pad( $matches[2] ?? '', 2, '0' );

		if ( $basis_points > 10000 ) {
			throw new \InvalidArgumentException( 'A percentage cannot be more than 100.' );
		}

		return $basis_points;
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
