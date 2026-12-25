<?php
/**
 * Deciding what a recalculation owes the ledger.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * What has to be written when an order is calculated again and disagrees with
 * the events already recorded for it.
 *
 * The ledger is append-only, so a figure is never edited: a fact that turned out
 * to be wrong is undone by a compensating event and replaced by a new one. This
 * class decides which facts those are, and nothing else — no database, no clock,
 * no WordPress.
 *
 * The comparison is by **group**, not by row. A fact that has already been
 * corrected once is a chain of rows — the original, its reversal, its
 * replacement — and what matters is what the chain now adds up to. Comparing row
 * by row would correct the same fact over and over, every time the order was
 * touched.
 *
 * See docs/architecture.md section 6.
 */
final class LedgerReconciliation {

	/**
	 * Nothing to do: the ledger already says this.
	 */
	public const KEEP = 'keep';

	/**
	 * A fact nobody recorded yet.
	 */
	public const ADD = 'add';

	/**
	 * A fact that is no longer true and has no successor.
	 */
	public const REVERSE = 'reverse';

	/**
	 * A fact that is no longer true and has one.
	 */
	public const REPLACE = 'replace';

	/**
	 * Work out what to write.
	 *
	 * @param array<string, array{amount: int, base: int}> $recorded What the ledger holds, summed per group, keyed by the group's event key.
	 * @param array<string, array{amount: int, base: int}> $wanted   What the calculation says now, keyed by event key.
	 * @return array<string, string> One action per key, keyed by event key.
	 */
	public static function plan( array $recorded, array $wanted ): array {
		$plan = array();

		foreach ( $wanted as $key => $amounts ) {
			if ( ! isset( $recorded[ $key ] ) ) {
				$plan[ $key ] = self::ADD;

				continue;
			}

			$plan[ $key ] = self::agrees( $recorded[ $key ], $amounts ) ? self::KEEP : self::REPLACE;
		}

		foreach ( $recorded as $key => $amounts ) {
			if ( isset( $wanted[ $key ] ) ) {
				continue;
			}

			// A group that has already been reversed down to nothing needs no
			// second reversal, or every recalculation would add another pair.
			$plan[ $key ] = self::is_nothing( $amounts ) ? self::KEEP : self::REVERSE;
		}

		return $plan;
	}

	/**
	 * Whether anything has to be written at all.
	 *
	 * @param array<string, string> $plan A plan.
	 * @return bool
	 */
	public static function is_settled( array $plan ): bool {
		foreach ( $plan as $action ) {
			if ( self::KEEP !== $action ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The keys a plan says something has to happen to.
	 *
	 * @param array<string, string> $plan   A plan.
	 * @param string                $action Which action.
	 * @return list<string>
	 */
	public static function keys_for( array $plan, string $action ): array {
		return array_keys( array_filter( $plan, static fn ( string $a ): bool => $a === $action ) );
	}

	/**
	 * Whether what is recorded already says what the calculation says.
	 *
	 * Both currencies, deliberately: an order billed in another currency has two
	 * amounts, and a correction that fixed one and not the other would leave the
	 * reporting total disagreeing with the order's own total.
	 *
	 * @param array{amount: int, base: int} $recorded What the ledger holds.
	 * @param array{amount: int, base: int} $wanted   What the calculation says.
	 * @return bool
	 */
	private static function agrees( array $recorded, array $wanted ): bool {
		return $recorded['amount'] === $wanted['amount'] && $recorded['base'] === $wanted['base'];
	}

	/**
	 * Whether a group has already been cancelled out.
	 *
	 * @param array{amount: int, base: int} $amounts Group sums.
	 * @return bool
	 */
	private static function is_nothing( array $amounts ): bool {
		return 0 === $amounts['amount'] && 0 === $amounts['base'];
	}
}
