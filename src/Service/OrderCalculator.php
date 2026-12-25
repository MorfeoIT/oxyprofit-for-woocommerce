<?php
/**
 * Calculates and stores one order's profit.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Service;

use Oxysoft\OxyProfit\Domain\OrderSnapshot;
use Oxysoft\OxyProfit\Domain\ProfitResult;
use Oxysoft\OxyProfit\Engine\ProfitEngine;
use Oxysoft\OxyProfit\Engine\SnapshotFactory;
use Oxysoft\OxyProfit\Integration\OrderCollector;
use Oxysoft\OxyProfit\Persistence\AggregateRepository;
use Oxysoft\OxyProfit\Persistence\LedgerRepository;
use Oxysoft\OxyProfit\Persistence\OrderProfitRepository;
use WC_Order;

/**
 * The one path from a WooCommerce order to stored profit.
 *
 * Order of operations matters: the snapshot is written with the result, so a
 * later recalculation can reproduce the figures even if every current cost has
 * changed since.
 */
final class OrderCalculator {

	/**
	 * Orders currently being calculated, keyed by id.
	 *
	 * @var array<int, true>
	 */
	private static array $in_progress = array();

	/**
	 * Wire the collaborators the calculation needs.
	 *
	 * @param OrderCollector        $collector  Reads the order.
	 * @param SnapshotFactory       $factory    Freezes its costs.
	 * @param ProfitEngine          $engine     Computes the events.
	 * @param LedgerRepository      $ledger     Stores the events.
	 * @param OrderProfitRepository $repository Stores the totals.
	 * @param AggregateRepository   $aggregates Notes which days need recomputing.
	 */
	public function __construct(
		private readonly OrderCollector $collector,
		private readonly SnapshotFactory $factory,
		private readonly ProfitEngine $engine,
		private readonly LedgerRepository $ledger,
		private readonly OrderProfitRepository $repository,
		private readonly AggregateRepository $aggregates
	) {
	}

	/**
	 * Calculate an order and store the outcome.
	 *
	 * Safe to call repeatedly: the ledger rejects events it already holds, and
	 * the totals are rebuilt rather than incremented.
	 *
	 * The fee rules are the ones the order was first priced with: a rule written
	 * today says nothing about a sale made last month, and an old order passes
	 * through here every time its status changes. Only a merchant asking for it
	 * reprices the past; see RuleBackfill.
	 *
	 * @param int  $order_id    Order to calculate.
	 * @param bool $todays_rules Whether to price it with today's rules instead of its own.
	 * @return ProfitResult|null Null when the order cannot be read.
	 */
	public function calculate( int $order_id, bool $todays_rules = false ): ?ProfitResult {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		// Two orders naming each other as replacements would otherwise
		// recalculate one another forever.
		if ( isset( self::$in_progress[ $order_id ] ) ) {
			return null;
		}

		self::$in_progress[ $order_id ] = true;

		try {
			$frozen   = $todays_rules ? null : $this->repository->fee_rules( $order_id );
			$input    = $this->collector->collect( $order, $frozen );
			$snapshot = $this->factory->create( $input );
			$result   = $this->engine->calculate( $snapshot );

			// Not append(): an order calculated again after a cost was corrected
			// must have its old events compensated, or the profit row and the
			// events behind it stop agreeing. The first calculation of an order
			// goes through the same path and simply has nothing to compensate.
			$this->ledger->reconcile( $order_id, $result->events );

			// The days these events landed on now disagree with the stored
			// aggregates. Marking is all that happens here: recomputing inside
			// the request that saved an order would make saving an order slow
			// for no reason a merchant would accept.
			$dates = array();

			foreach ( $result->events as $event ) {
				$dates[] = $event->event_date_local;
			}

			$this->aggregates->mark_dirty( $dates );

			$this->repository->save(
				$snapshot,
				$result,
				$input->status,
				$input->customer_id,
				$input->country,
				$input->payment_method,
				$input->shipping_method,
				$input->customer_key,
				$input->fee_rules
			);

			$this->attribute_replacement( $order, $snapshot );
		} finally {
			unset( self::$in_progress[ $order_id ] );
		}

		/**
		 * Fires after an order's profit has been calculated and stored.
		 *
		 * @since 0.1.0
		 *
		 * @param ProfitResult $result   What was calculated.
		 * @param WC_Order     $order    The order it came from.
		 */
		do_action( 'oxyprofit_order_profit_calculated', $result, $order );

		return $result;
	}

	/**
	 * Push a replacement's cost onto the sale it makes good.
	 *
	 * The replacement records what it cost, then the original is recalculated
	 * so that cost appears in its figures. Storing the amount rather than
	 * recomputing it on the original's side keeps the original's collection to
	 * one meta read per linked order.
	 *
	 * @param WC_Order      $order    The order just calculated.
	 * @param OrderSnapshot $snapshot Its snapshot.
	 * @return void
	 */
	private function attribute_replacement( WC_Order $order, OrderSnapshot $snapshot ): void {
		if ( ! $snapshot->is_replacement() ) {
			return;
		}

		$cost = $snapshot->replacement_cost();

		$order->update_meta_data( OrderCollector::REPLACEMENT_COST_META, (string) $cost->minor() );
		$order->save();

		$this->calculate( (int) $snapshot->replacement_of_order_id );
	}
}
