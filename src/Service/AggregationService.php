<?php
/**
 * Keeps the daily figures up to date.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Service;

use Oxysoft\OxyProfit\Persistence\AggregateRepository;
use Oxysoft\OxyProfit\Persistence\CustomerRepository;

/**
 * Recomputes only what has moved.
 *
 * An order changing status marks its dates dirty; this runs later and rebuilds
 * those days alone. A store with three years of history and one order today
 * recomputes one day, not a thousand.
 *
 * See docs/architecture.md section 9.
 */
final class AggregationService {

	/**
	 * How many days a scheduled run will take at once.
	 *
	 * Small on purpose: the job runs often, and a run that overruns its window
	 * is worse than one that leaves work for the next.
	 */
	public const BATCH = 25;

	/**
	 * Take the repositories that do the arithmetic.
	 *
	 * @param AggregateRepository     $aggregates Reads the ledger, writes the aggregates.
	 * @param CustomerRepository|null $customers  Rebuilds the per-customer roll-up.
	 */
	public function __construct(
		private readonly AggregateRepository $aggregates,
		private readonly ?CustomerRepository $customers = null
	) {
	}

	/**
	 * Recompute the days waiting, up to a batch.
	 *
	 * A day is cleared only after it has been rebuilt, so an interrupted run
	 * leaves the work to be picked up rather than losing it.
	 *
	 * @param int $limit How many days at most.
	 * @return list<string> The days actually rebuilt.
	 */
	public function run( int $limit = self::BATCH ): array {
		$days = $this->aggregates->dirty_days( $limit );

		foreach ( $days as $day ) {
			$this->rebuild_day( $day );
			$this->aggregates->clear_dirty( array( $day ) );
		}

		// The customers who bought on those days, all at once: one order changing
		// can change a customer's whole history, and two orders from the same
		// person on two rebuilt days should not rebuild them twice.
		$this->rebuild_customers( $days );

		return $days;
	}

	/**
	 * Recompute the customers who ordered on any of these days.
	 *
	 * @param list<string> $days Dates, "Y-m-d".
	 * @return int How many customers were rebuilt.
	 */
	public function rebuild_customers( array $days ): int {
		if ( array() === $days || ! $this->customers instanceof CustomerRepository ) {
			return 0;
		}

		return $this->customers->rebuild( $this->customers->keys_for_days( $days ) );
	}

	/**
	 * Rebuild one day across every aggregate.
	 *
	 * @param string $date Site-local date, "Y-m-d".
	 * @return void
	 */
	public function rebuild_day( string $date ): void {
		$this->aggregates->rebuild_daily_totals( $date );
		$this->aggregates->rebuild_product_daily( $date );
		$this->aggregates->rebuild_category_daily( $date );

		/**
		 * Fires after one day's aggregates have been rebuilt.
		 *
		 * @since 0.1.0
		 *
		 * @param string $date Site-local date.
		 */
		do_action( 'oxyprofit_day_aggregated', $date );
	}

	/**
	 * Queue every day that has events for a full rebuild.
	 *
	 * Marks rather than rebuilds: a store with three years of history would
	 * otherwise try to do a thousand days inside one request. The scheduled job
	 * then works through them a batch at a time, and can be interrupted.
	 *
	 * @return int How many days were queued.
	 */
	public function queue_full_rebuild(): int {
		$dates = $this->aggregates->dates_with_events();

		$this->aggregates->mark_dirty( $dates );

		return count( $dates );
	}

	/**
	 * How much work is waiting.
	 *
	 * @return int
	 */
	public function pending(): int {
		return $this->aggregates->dirty_count();
	}

	/**
	 * Rebuild every customer from scratch, a page at a time.
	 *
	 * Needed after an upgrade that changes how customers are identified, and
	 * cheap enough to offer as a button: it reads the order table, which is one
	 * row per order, not the ledger.
	 *
	 * @param int $batch How many customers per page.
	 * @return int How many were rebuilt.
	 */
	public function rebuild_all_customers( int $batch = 500 ): int {
		if ( ! $this->customers instanceof CustomerRepository ) {
			return 0;
		}

		$done   = 0;
		$offset = 0;

		while ( true ) {
			$keys = $this->customers->all_keys( $batch, $offset );

			if ( array() === $keys ) {
				break;
			}

			$done   += $this->customers->rebuild( $keys );
			$offset += count( $keys );
		}

		return $done;
	}
}
