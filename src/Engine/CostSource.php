<?php
/**
 * Somewhere a product cost can come from.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Engine;

use Oxysoft\OxyProfit\Domain\Money;

/**
 * One place the cost engine will ask, in order.
 *
 * Implementations must return null rather than zero when they do not know: a
 * cost of zero is an answer, absence is not, and conflating them overstates
 * profit.
 */
interface CostSource {

	/**
	 * The unit cost this source knows about, or null.
	 *
	 * @param CostQuery $query What is being asked.
	 * @return Money|null
	 */
	public function unit_cost( CostQuery $query ): ?Money;

	/**
	 * Short identifier recorded on the snapshot, for explainability.
	 *
	 * @return string
	 */
	public function name(): string;
}
