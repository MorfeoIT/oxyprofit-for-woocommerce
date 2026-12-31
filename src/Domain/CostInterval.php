<?php
/**
 * One period during which a cost was in force.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The domain is framework-free: esc_html() does not exist here. These messages are for developers, and the one place that shows one to a user, the cost import report, escapes it on output.

/**
 * A cost with a validity range, half-open: `effective_from <= date < effective_to`.
 *
 * Half-open ranges are used so that consecutive intervals meet exactly, with no
 * gap and no overlapping day. An open end (`null`) means "still current".
 */
final class CostInterval {

	/**
	 * Define a cost and the period it applied to.
	 *
	 * @param Money       $cost           Cost per unit.
	 * @param string      $effective_from Inclusive start, "Y-m-d".
	 * @param string|null $effective_to   Exclusive end, "Y-m-d", or null when open.
	 * @param string      $source         Where the value came from.
	 * @throws InvalidArgumentException When the range ends before it starts.
	 */
	public function __construct(
		public readonly Money $cost,
		public readonly string $effective_from,
		public readonly ?string $effective_to = null,
		public readonly string $source = 'manual'
	) {
		if ( null !== $effective_to && $effective_to < $effective_from ) {
			throw new InvalidArgumentException(
				sprintf( 'Cost interval ends (%s) before it starts (%s).', $effective_to, $effective_from )
			);
		}
	}

	/**
	 * Whether a date falls inside this interval.
	 *
	 * @param string $date Date to test, "Y-m-d".
	 * @return bool
	 */
	public function covers( string $date ): bool {
		if ( $date < $this->effective_from ) {
			return false;
		}

		return null === $this->effective_to || $date < $this->effective_to;
	}

	/**
	 * Whether this interval overlaps another.
	 *
	 * @param self $other Interval to compare with.
	 * @return bool
	 */
	public function overlaps( self $other ): bool {
		$this_end  = $this->effective_to ?? '9999-12-31';
		$other_end = $other->effective_to ?? '9999-12-31';

		return $this->effective_from < $other_end && $other->effective_from < $this_end;
	}
}
