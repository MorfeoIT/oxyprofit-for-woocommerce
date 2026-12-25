<?php
/**
 * The waterfall from revenue to contribution profit.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Totals per event type, and the figures derived from them.
 *
 * Every getter is a sum over ledger events, which is what makes invariant B1
 * structural: there is no code path that can produce a profit figure not backed
 * by events.
 *
 * See docs/profit-formulas.md sections 3 and 4.
 */
final class ProfitBreakdown {

	/**
	 * Signed totals in the reporting currency, keyed by event type value.
	 *
	 * @var array<string, Money>
	 */
	private array $totals = array();

	/**
	 * Reporting currency.
	 *
	 * @var string
	 */
	private readonly string $currency;

	/**
	 * Start an empty breakdown in a currency.
	 *
	 * @param string $currency Reporting currency.
	 */
	public function __construct( string $currency ) {
		$this->currency = Currency::normalise( $currency );
	}

	/**
	 * Build from a list of events, using their base-currency amounts.
	 *
	 * @param string            $currency Reporting currency.
	 * @param list<LedgerEvent> $events   Events to total.
	 * @return self
	 */
	public static function from_events( string $currency, array $events ): self {
		$breakdown = new self( $currency );

		foreach ( $events as $event ) {
			$breakdown->add( $event->type, $event->base_amount );
		}

		return $breakdown;
	}

	/**
	 * Add a signed amount to a type's total.
	 *
	 * @param EventType $type   Event type.
	 * @param Money     $signed Signed amount in the reporting currency.
	 * @return void
	 */
	public function add( EventType $type, Money $signed ): void {
		$key = $type->value;

		$this->totals[ $key ] = isset( $this->totals[ $key ] )
			? $this->totals[ $key ]->add( $signed )
			: $signed;
	}

	/**
	 * Merge another breakdown into this one.
	 *
	 * @param self $other Breakdown to absorb.
	 * @return void
	 */
	public function merge( self $other ): void {
		foreach ( $other->totals as $key => $amount ) {
			$type = EventType::from( $key );
			$this->add( $type, $amount );
		}
	}

	/**
	 * Signed total for one event type.
	 *
	 * @param EventType $type Event type.
	 * @return Money
	 */
	public function of( EventType $type ): Money {
		return $this->totals[ $type->value ] ?? Money::zero( $this->currency );
	}

	/**
	 * Magnitude of a cost type, as a positive number for display.
	 *
	 * @param EventType $type Event type.
	 * @return Money
	 */
	public function magnitude_of( EventType $type ): Money {
		return $this->of( $type )->absolute();
	}

	/**
	 * Reporting currency.
	 *
	 * @return string
	 */
	public function currency(): string {
		return $this->currency;
	}

	/**
	 * Sum of the revenue-side types: sales, shipping revenue, discounts, refunds.
	 *
	 * @return Money
	 */
	public function net_revenue(): Money {
		$total = Money::zero( $this->currency );

		foreach ( $this->totals as $key => $amount ) {
			if ( EventType::from( $key )->is_revenue() ) {
				$total = $total->add( $amount );
			}
		}

		return $total;
	}

	/**
	 * Sum of everything that is not revenue, as a positive magnitude.
	 *
	 * A positive manual adjustment reduces this total, which is correct: it is
	 * a cost that turned out to be smaller than booked.
	 *
	 * @return Money
	 */
	public function variable_cost(): Money {
		$total = Money::zero( $this->currency );

		foreach ( $this->totals as $key => $amount ) {
			if ( ! EventType::from( $key )->is_revenue() ) {
				$total = $total->add( $amount );
			}
		}

		return $total->negate();
	}

	/**
	 * Net revenue minus variable cost, which is the sum of every event.
	 *
	 * @return Money
	 */
	public function contribution_profit(): Money {
		$total = Money::zero( $this->currency );

		foreach ( $this->totals as $amount ) {
			$total = $total->add( $amount );
		}

		return $total;
	}

	/**
	 * Margin in basis points, or null when it is not defined.
	 *
	 * Undefined means exactly that: zero or negative net revenue produces no
	 * margin at all, never 0% and never a ratio against a negative denominator.
	 *
	 * @return int|null
	 */
	public function margin_bp(): ?int {
		$revenue = $this->net_revenue();

		if ( $revenue->minor() <= 0 ) {
			return null;
		}

		return Money::divide_round_half_up(
			$this->contribution_profit()->minor() * 10000,
			$revenue->minor()
		);
	}

	/**
	 * Event types present in this breakdown, in a stable order.
	 *
	 * @return list<EventType>
	 */
	public function types(): array {
		$keys = array_keys( $this->totals );
		sort( $keys );

		return array_map( static fn ( string $key ): EventType => EventType::from( $key ), $keys );
	}
}
