<?php
/**
 * What happened to goods that came back.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * The single fact that decides whether a refund costs the merchant the goods as
 * well as the money.
 *
 * Getting it wrong is not a small error: on a refunded order it is the whole
 * difference between losing the margin and losing the margin plus the cost.
 *
 * See docs/profit-formulas.md section 7.1.
 */
enum ReturnCondition: string {

	/**
	 * Back on the shelf and sellable. The cost of goods comes back with it.
	 */
	case RESTOCKED = 'restocked';

	/**
	 * Never arrived, or arrived unsellable. The goods are gone.
	 */
	case LOST = 'lost';

	/**
	 * Arrived broken. The goods are gone.
	 */
	case DAMAGED = 'damaged';

	/**
	 * Nobody recorded what happened.
	 */
	case UNKNOWN = 'unknown';

	/**
	 * Whether the cost of goods is written back.
	 *
	 * An unrecorded condition defaults to **not** recovered, because assuming
	 * recovery overstates profit, and a figure that flatters the merchant is
	 * the more dangerous of the two mistakes.
	 *
	 * @param bool $recover_when_unknown Store policy for unrecorded returns.
	 * @return bool
	 */
	public function recovers_cost( bool $recover_when_unknown = false ): bool {
		return match ( $this ) {
			self::RESTOCKED => true,
			self::LOST, self::DAMAGED => false,
			self::UNKNOWN => $recover_when_unknown,
		};
	}
}
