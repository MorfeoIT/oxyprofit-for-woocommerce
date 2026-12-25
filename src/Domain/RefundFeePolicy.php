<?php
/**
 * What happens to the payment fee when money goes back.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Processors differ, and the merchant knows which one they are on.
 *
 * Most keep the whole fee on a refund; some return the percentage but keep the
 * fixed part; a few return everything. The default assumes the least generous,
 * because a fee wrongly assumed refunded shows a profit that was never there.
 *
 * See docs/profit-formulas.md section 7.2.
 */
enum RefundFeePolicy: string {

	/**
	 * The processor keeps everything. The default.
	 */
	case RETAINED = 'retained';

	/**
	 * The percentage part comes back pro rata; the fixed part is kept.
	 */
	case PERCENTAGE_RETURNED = 'percentage_returned';

	/**
	 * Everything comes back pro rata.
	 */
	case FULLY_RETURNED = 'fully_returned';

	/**
	 * How much of the original fee is written back for a given refund.
	 *
	 * Pro rata on the refunded share of the order: refund half the order and
	 * half the returnable fee comes back. The result is rounded once, here.
	 *
	 * @param Money $percentage_part Percentage component of the original fee, positive.
	 * @param Money $fixed_part      Fixed component of the original fee, positive.
	 * @param Money $refunded        Revenue being returned, positive.
	 * @param Money $original_total  What the fee was originally charged on, positive.
	 * @return Money Amount written back, never more than the original fee.
	 */
	public function reversal( Money $percentage_part, Money $fixed_part, Money $refunded, Money $original_total ): Money {
		$currency = $percentage_part->currency();

		if ( self::RETAINED === $this || $original_total->minor() <= 0 || $refunded->minor() <= 0 ) {
			return Money::zero( $currency );
		}

		$returnable = self::FULLY_RETURNED === $this
			? $percentage_part->add( $fixed_part )
			: $percentage_part;

		if ( $returnable->minor() <= 0 ) {
			return Money::zero( $currency );
		}

		// A refund cannot return more of the fee than was charged, however the
		// amounts were rounded on the way in.
		$share = min( $refunded->minor(), $original_total->minor() );

		return Money::from_minor(
			Money::divide_round_half_up( $returnable->minor() * $share, $original_total->minor() ),
			$currency
		);
	}
}
