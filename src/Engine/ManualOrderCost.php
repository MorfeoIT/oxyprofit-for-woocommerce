<?php
/**
 * A cost typed onto a single order.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Engine;

use Oxysoft\OxyProfit\Domain\FeeType;
use Oxysoft\OxyProfit\Domain\Money;

/**
 * The escape hatch from the rules: a real carrier invoice, an unusual fee, a
 * one-off expense.
 *
 * It carries a note because a number nobody can explain six months later is
 * worse than no number, and the note is what the order screen shows next to it.
 */
final class ManualOrderCost {

	/**
	 * Record a cost entered by hand.
	 *
	 * @param FeeType $type     What kind of cost it is.
	 * @param Money   $amount   How much, as a positive magnitude.
	 * @param string  $note     Why it exists.
	 * @param int     $sequence Distinguishes several entries of the same type.
	 */
	public function __construct(
		public readonly FeeType $type,
		public readonly Money $amount,
		public readonly string $note = '',
		public readonly int $sequence = 0
	) {
	}

	/**
	 * Reference recorded on the ledger event.
	 *
	 * @return string
	 */
	public function reference(): string {
		return 'manual:' . $this->type->value . ':' . $this->sequence;
	}
}
