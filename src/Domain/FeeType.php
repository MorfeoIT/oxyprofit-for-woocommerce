<?php
/**
 * The kinds of order-level cost a rule can produce.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Costs that belong to the order rather than to a unit sold.
 *
 * A payment fee is charged once on the order, not once per item, and modelling
 * it as an order-level fact keeps the ledger honest: one fee, one event.
 */
enum FeeType: string {

	case GATEWAY     = 'gateway';
	case MARKETPLACE = 'marketplace';
	case AFFILIATE   = 'affiliate';
	case SHIPPING    = 'shipping';
	case PACKAGING   = 'packaging';
	case FULFILLMENT = 'fulfillment';
	case CHARGEBACK  = 'chargeback';
	case OTHER       = 'other';

	/**
	 * The ledger event this fee becomes.
	 *
	 * @return EventType
	 */
	public function event_type(): EventType {
		return match ( $this ) {
			self::GATEWAY     => EventType::GATEWAY_FEE,
			self::MARKETPLACE => EventType::MARKETPLACE_FEE,
			self::AFFILIATE   => EventType::AFFILIATE_FEE,
			self::SHIPPING    => EventType::SHIPPING_COST,
			self::PACKAGING   => EventType::PACKAGING,
			self::FULFILLMENT => EventType::FULFILLMENT,
			// A chargeback is entered by hand, never by a rule: nobody can
			// predict one, and it arrives with the bank's own amount.
			self::CHARGEBACK  => EventType::CHARGEBACK,
			self::OTHER       => EventType::OTHER_COST,
		};
	}
}
