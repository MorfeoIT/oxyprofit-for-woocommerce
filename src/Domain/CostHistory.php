<?php
/**
 * The cost of one product over time.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The domain is framework-free: esc_html() does not exist here. These messages are for developers, and the one place that shows one to a user, the cost import report, escapes it on output.

/**
 * A non-overlapping series of cost intervals.
 *
 * This is the mechanism behind invariant D1: an order asks what the cost was on
 * its own date, so changing today's cost cannot move last quarter's profit.
 *
 * See docs/profit-formulas.md section 6.
 */
final class CostHistory {

	/**
	 * Intervals, sorted by start date.
	 *
	 * @var list<CostInterval>
	 */
	private array $intervals;

	/**
	 * Build a series from its intervals.
	 *
	 * @param list<CostInterval> $intervals Intervals in any order.
	 * @throws InvalidArgumentException When two intervals overlap.
	 */
	public function __construct( array $intervals = array() ) {
		usort(
			$intervals,
			static fn ( CostInterval $a, CostInterval $b ): int => $a->effective_from <=> $b->effective_from
		);

		$count = count( $intervals );

		for ( $i = 1; $i < $count; $i++ ) {
			if ( $intervals[ $i - 1 ]->overlaps( $intervals[ $i ] ) ) {
				throw new InvalidArgumentException(
					sprintf(
						'Overlapping cost intervals starting %s and %s.',
						$intervals[ $i - 1 ]->effective_from,
						$intervals[ $i ]->effective_from
					)
				);
			}
		}

		$this->intervals = $intervals;
	}

	/**
	 * The cost in force on a given date, or null when none was.
	 *
	 * @param string $date Date to look up, "Y-m-d".
	 * @return Money|null
	 */
	public function cost_at( string $date ): ?Money {
		return $this->interval_at( $date )?->cost;
	}

	/**
	 * The interval covering a date, or null.
	 *
	 * @param string $date Date to look up, "Y-m-d".
	 * @return CostInterval|null
	 */
	public function interval_at( string $date ): ?CostInterval {
		foreach ( $this->intervals as $interval ) {
			if ( $interval->covers( $date ) ) {
				return $interval;
			}
		}

		return null;
	}

	/**
	 * Add a cost taking effect on a date, closing whatever was open before it.
	 *
	 * Returns a new history: the existing one is left untouched, so a caller
	 * cannot accidentally rewrite the past in place.
	 *
	 * @param Money  $cost           New cost per unit.
	 * @param string $effective_from Date the new cost starts, "Y-m-d".
	 * @param string $source         Where the value came from.
	 * @return self
	 */
	public function with_cost_from( Money $cost, string $effective_from, string $source = 'manual' ): self {
		$intervals = array();

		foreach ( $this->intervals as $interval ) {
			if ( $interval->effective_from >= $effective_from ) {
				// A later interval is being superseded outright.
				continue;
			}

			$ends = null === $interval->effective_to
				? $effective_from
				: min( $interval->effective_to, $effective_from );

			$intervals[] = new CostInterval(
				$interval->cost,
				$interval->effective_from,
				$ends,
				$interval->source
			);
		}

		$intervals[] = new CostInterval( $cost, $effective_from, null, $source );

		return new self( $intervals );
	}

	/**
	 * All intervals, sorted by start date.
	 *
	 * @return list<CostInterval>
	 */
	public function intervals(): array {
		return $this->intervals;
	}

	/**
	 * Whether the history holds nothing at all.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->intervals;
	}
}
