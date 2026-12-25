<?php
/**
 * Quality flags carried by a calculated order.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Reasons a calculated figure should not be trusted at face value.
 *
 * Flags exist so the plugin can refuse to invent a number instead of quietly
 * substituting zero. See docs/profit-formulas.md section 11.
 */
enum Flag: string {

	/**
	 * At least one item had no resolvable cost. The cost was left out rather
	 * than treated as zero, so the profit shown is an upper bound.
	 */
	case MISSING_COST = 'MISSING_COST';

	/**
	 * Net revenue is below zero, usually refunds exceeding revenue. Margin is
	 * not meaningful against a negative denominator.
	 */
	case NEGATIVE_REVENUE = 'NEGATIVE_REVENUE';

	/**
	 * The order is a free replacement; its costs belong to the original sale.
	 */
	case REPLACEMENT = 'REPLACEMENT';

	/**
	 * A foreign-currency order without a usable exchange rate.
	 */
	case MISSING_RATE = 'MISSING_RATE';

	/**
	 * Render a set of flags for the `flags` column.
	 *
	 * @param list<self> $flags Flags to render.
	 * @return string Comma separated, sorted, no duplicates.
	 */
	public static function to_string( array $flags ): string {
		$values = array_values( array_unique( array_map( static fn ( self $f ): string => $f->value, $flags ) ) );
		sort( $values );

		return implode( ',', $values );
	}

	/**
	 * Parse a stored flag list.
	 *
	 * @param string $stored Comma separated flag values.
	 * @return list<self>
	 */
	public static function from_string( string $stored ): array {
		$flags = array();

		foreach ( explode( ',', $stored ) as $value ) {
			$flag = self::tryFrom( trim( $value ) );

			if ( null !== $flag ) {
				$flags[] = $flag;
			}
		}

		return $flags;
	}
}
