<?php
/**
 * The closed set of economic event types.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Every economic fact the plugin records is one of these.
 *
 * The sign is a property of the type, not of the caller: a COGS event is always
 * negative, so no code path can accidentally book a cost as income. Types that
 * can legitimately go either way are marked as signed by the caller.
 *
 * See docs/profit-formulas.md section 3.
 */
enum EventType: string {

	case SALE              = 'SALE';
	case DISCOUNT          = 'DISCOUNT';
	case SHIPPING_REVENUE  = 'SHIPPING_REVENUE';
	case COGS              = 'COGS';
	case PACKAGING         = 'PACKAGING';
	case FULFILLMENT       = 'FULFILLMENT';
	case SHIPPING_COST     = 'SHIPPING_COST';
	case GATEWAY_FEE       = 'GATEWAY_FEE';
	case MARKETPLACE_FEE   = 'MARKETPLACE_FEE';
	case AFFILIATE_FEE     = 'AFFILIATE_FEE';
	case ADVERTISING_COST  = 'ADVERTISING_COST';
	case REFUND            = 'REFUND';
	case COGS_RECOVERY     = 'COGS_RECOVERY';
	case RETURN_COST       = 'RETURN_COST';
	case REPLACEMENT_COST  = 'REPLACEMENT_COST';
	case CHARGEBACK        = 'CHARGEBACK';
	case OTHER_COST        = 'OTHER_COST';
	case MANUAL_ADJUSTMENT = 'MANUAL_ADJUSTMENT';

	/**
	 * The sign this type contributes to contribution profit.
	 *
	 * +1 increases profit, -1 decreases it, 0 means the caller decides because
	 * the type is genuinely bidirectional.
	 *
	 * @return int
	 */
	public function sign(): int {
		return match ( $this ) {
			self::SALE, self::SHIPPING_REVENUE, self::COGS_RECOVERY => 1,
			self::MANUAL_ADJUSTMENT => 0,
			default => -1,
		};
	}

	/**
	 * Whether the type belongs to the revenue side of the waterfall.
	 *
	 * @return bool
	 */
	public function is_revenue(): bool {
		return match ( $this ) {
			self::SALE, self::SHIPPING_REVENUE, self::DISCOUNT, self::REFUND => true,
			default => false,
		};
	}

	/**
	 * Whether the type is a cost of goods, as opposed to an operating cost.
	 *
	 * @return bool
	 */
	public function is_cost_of_goods(): bool {
		return self::COGS === $this || self::COGS_RECOVERY === $this;
	}

	/**
	 * Apply the type's sign to a magnitude.
	 *
	 * Callers pass the amount as a positive magnitude; the type decides the
	 * direction. For MANUAL_ADJUSTMENT the caller's sign is kept as given.
	 *
	 * @param Money $magnitude Amount, normally positive.
	 * @return Money
	 */
	public function signed( Money $magnitude ): Money {
		$sign = $this->sign();

		if ( 0 === $sign ) {
			return $magnitude;
		}

		$absolute = $magnitude->absolute();

		return 1 === $sign ? $absolute : $absolute->negate();
	}
}
