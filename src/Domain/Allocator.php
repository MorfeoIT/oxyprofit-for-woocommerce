<?php
/**
 * Distribution of an order-level amount over its items.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The domain is framework-free: esc_html() does not exist here. These messages are for developers, and the one place that shows one to a user, the cost import report, escapes it on output.

/**
 * Splits an amount across weighted buckets without losing or inventing a cent.
 *
 * Uses the largest remainder method: every bucket gets the floor of its exact
 * share, then the units left over go one at a time to the buckets with the
 * largest discarded fraction. Ties are broken by ascending key so the result is
 * deterministic and reproducible.
 *
 * See docs/profit-formulas.md section 1.3, invariant A1.
 */
final class Allocator {

	/**
	 * Distribute an integer total over weighted buckets.
	 *
	 * The returned array has the same keys as $weights, in the same order, and
	 * its values always sum to exactly $total.
	 *
	 * @param int                   $total   Amount to distribute, in minor units. May be negative.
	 * @param array<array-key, int> $weights Non-negative weights, keyed by bucket.
	 * @return array<array-key, int>
	 * @throws InvalidArgumentException When a weight is negative or the bucket list is empty.
	 */
	public static function allocate( int $total, array $weights ): array {
		if ( array() === $weights ) {
			throw new InvalidArgumentException( 'Cannot allocate over an empty set of buckets.' );
		}

		foreach ( $weights as $key => $weight ) {
			if ( $weight < 0 ) {
				throw new InvalidArgumentException(
					sprintf( 'Allocation weight for "%s" is negative.', (string) $key )
				);
			}
		}

		$weight_sum = array_sum( $weights );

		// No usable weights: fall back to an equal split, which is still exact.
		if ( 0 === $weight_sum ) {
			$weights    = array_fill_keys( array_keys( $weights ), 1 );
			$weight_sum = count( $weights );
		}

		$negative = $total < 0;
		$absolute = abs( $total );

		$shares     = array();
		$remainders = array();

		foreach ( $weights as $key => $weight ) {
			$numerator          = $absolute * $weight;
			$shares[ $key ]     = intdiv( $numerator, $weight_sum );
			$remainders[ $key ] = $numerator - ( $shares[ $key ] * $weight_sum );
		}

		$left_over = $absolute - array_sum( $shares );

		if ( $left_over > 0 ) {
			$order = array_keys( $remainders );

			usort(
				$order,
				static function ( $left, $right ) use ( $remainders ) {
					if ( $remainders[ $left ] === $remainders[ $right ] ) {
						return $left <=> $right;
					}

					return $remainders[ $right ] <=> $remainders[ $left ];
				}
			);

			foreach ( array_slice( $order, 0, $left_over ) as $key ) {
				++$shares[ $key ];
			}
		}

		if ( $negative ) {
			foreach ( $shares as $key => $share ) {
				$shares[ $key ] = -$share;
			}
		}

		return $shares;
	}

	/**
	 * Distribute a Money amount, preserving its currency.
	 *
	 * @param Money                 $total   Amount to distribute.
	 * @param array<array-key, int> $weights Non-negative weights, keyed by bucket.
	 * @return array<array-key, Money>
	 */
	public static function allocate_money( Money $total, array $weights ): array {
		$currency = $total->currency();
		$shares   = self::allocate( $total->minor(), $weights );

		return array_map(
			static fn ( int $minor ): Money => Money::from_minor( $minor, $currency ),
			$shares
		);
	}
}
