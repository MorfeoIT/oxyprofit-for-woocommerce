<?php
/**
 * The kinds of per-unit cost a product can carry.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Per-unit costs, as opposed to the order-level fees handled by cost rules.
 */
enum CostType: string {

	case COGS        = 'cogs';
	case PACKAGING   = 'packaging';
	case FULFILLMENT = 'fulfillment';
	case OTHER       = 'other';

	/**
	 * The ledger event this cost becomes.
	 *
	 * @return EventType
	 */
	public function event_type(): EventType {
		return match ( $this ) {
			self::COGS        => EventType::COGS,
			self::PACKAGING   => EventType::PACKAGING,
			self::FULFILLMENT => EventType::FULFILLMENT,
			self::OTHER       => EventType::OTHER_COST,
		};
	}
}
