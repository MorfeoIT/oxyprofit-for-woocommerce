<?php
/**
 * A cost that belongs to the order rather than to one of its lines.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Shipping, gateway fees, marketplace commissions and manual expenses.
 *
 * These stay single events on the order: one gateway fee is one fact. They are
 * only split across items when item-level profit is computed, and that split is
 * exact (invariant C1).
 */
final class OrderLevelCost {

	/**
	 * Record a cost that belongs to the whole order.
	 *
	 * @param EventType $type             Kind of cost.
	 * @param Money     $magnitude        Amount, sign supplied by the type.
	 * @param string    $source_reference Distinguishes several costs of one type.
	 */
	public function __construct(
		public readonly EventType $type,
		public readonly Money $magnitude,
		public readonly string $source_reference = ''
	) {
	}
}
