<?php
/**
 * The outcome of one profit calculation.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * Events, order totals and line totals, produced together and consistent by
 * construction.
 *
 * Nothing here is persisted yet: the result is a plain value that repositories
 * write and tests assert against.
 */
final class ProfitResult {

	/**
	 * Hold the outcome of one calculation.
	 *
	 * @param int               $order_id            Order the result belongs to.
	 * @param list<LedgerEvent> $events              Every event the calculation produced.
	 * @param ProfitBreakdown   $breakdown           Order totals.
	 * @param list<ItemProfit>  $items               Per-line results.
	 * @param list<Flag>        $flags               Quality flags.
	 * @param int               $calculation_version Engine version.
	 */
	public function __construct(
		public readonly int $order_id,
		public readonly array $events,
		public readonly ProfitBreakdown $breakdown,
		public readonly array $items,
		public readonly array $flags,
		public readonly int $calculation_version
	) {
	}

	/**
	 * Order contribution profit.
	 *
	 * @return Money
	 */
	public function contribution_profit(): Money {
		return $this->breakdown->contribution_profit();
	}

	/**
	 * Order net revenue.
	 *
	 * @return Money
	 */
	public function net_revenue(): Money {
		return $this->breakdown->net_revenue();
	}

	/**
	 * Order margin in basis points, or null when undefined.
	 *
	 * @return int|null
	 */
	public function margin_bp(): ?int {
		return $this->breakdown->margin_bp();
	}

	/**
	 * Whether a given flag was raised.
	 *
	 * @param Flag $flag Flag to look for.
	 * @return bool
	 */
	public function has_flag( Flag $flag ): bool {
		return in_array( $flag, $this->flags, true );
	}

	/**
	 * The idempotency keys of every event, for duplicate detection.
	 *
	 * @return list<string>
	 */
	public function event_keys(): array {
		return array_map( static fn ( LedgerEvent $event ): string => $event->key(), $this->events );
	}
}
