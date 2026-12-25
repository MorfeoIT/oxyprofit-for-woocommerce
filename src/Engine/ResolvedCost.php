<?php
/**
 * A cost together with where it came from.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Engine;

use Oxysoft\OxyProfit\Domain\Money;

/**
 * Carrying the provenance alongside the number is what lets the order screen
 * answer "where did this 45.00 come from" months later.
 */
final class ResolvedCost {

	/**
	 * Record a cost together with its provenance.
	 *
	 * @param Money  $amount     Cost per unit.
	 * @param string $source     Name of the source that answered.
	 * @param bool   $from_parent Whether the parent product answered for a variation.
	 */
	public function __construct(
		public readonly Money $amount,
		public readonly string $source,
		public readonly bool $from_parent = false
	) {
	}
}
