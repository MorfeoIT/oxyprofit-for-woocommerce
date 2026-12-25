<?php
/**
 * Freezes an order's economic inputs.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Engine;

use Oxysoft\OxyProfit\Domain\CostType;
use Oxysoft\OxyProfit\Domain\Flag;
use Oxysoft\OxyProfit\Domain\ItemSnapshot;
use Oxysoft\OxyProfit\Domain\OrderInput;
use Oxysoft\OxyProfit\Domain\OrderSnapshot;

/**
 * Resolves the costs an order needs, once, and freezes them.
 *
 * Everything that could change later — a supplier price, a fee rule, an
 * exchange rate — is captured here. Recalculation reads the snapshot, so
 * changing a current cost cannot move a past order (invariant D1).
 */
final class SnapshotFactory {

	/**
	 * Take the cost engine the snapshots will be built with.
	 *
	 * The return policy is passed in rather than read from settings: this layer
	 * has no WordPress in it, which is what makes the economics testable without
	 * a database.
	 *
	 * @param CostEngine $cost_engine               Resolves per-unit costs.
	 * @param int        $calculation_version       Engine version to stamp on the snapshot.
	 * @param bool       $recover_cost_when_unknown Whether an unrecorded return writes the cost back.
	 */
	public function __construct(
		private readonly CostEngine $cost_engine,
		private readonly int $calculation_version = ProfitEngine::CALCULATION_VERSION,
		private readonly bool $recover_cost_when_unknown = false
	) {
	}

	/**
	 * Build the snapshot for an order.
	 *
	 * @param OrderInput $order Reading of the order.
	 * @return OrderSnapshot
	 */
	public function create( OrderInput $order ): OrderSnapshot {
		$items = array();
		$flags = array();

		foreach ( $order->items as $item ) {
			$costs = $this->cost_engine->resolve_all(
				$item->product_id,
				$item->variation_id,
				$order->cost_date,
				$order->currency,
				$item->primary_category_id,
				$order->base_currency,
				$order->base_to_order_rate_scaled
			);

			$cogs = $costs[ CostType::COGS->value ] ?? null;

			if ( null === $cogs ) {
				$flags[] = Flag::MISSING_COST;
			}

			$items[] = new ItemSnapshot(
				$item->order_item_id,
				$item->product_id,
				$item->variation_id,
				$item->primary_category_id,
				$item->quantity_scaled,
				$item->line_subtotal,
				$item->line_total,
				$cogs?->amount,
				( $costs[ CostType::PACKAGING->value ] ?? null )?->amount,
				( $costs[ CostType::FULFILLMENT->value ] ?? null )?->amount,
				( $costs[ CostType::OTHER->value ] ?? null )?->amount
			);
		}

		if ( null !== $order->replacement_of_order_id ) {
			$flags[] = Flag::REPLACEMENT;
		}

		// Refunded goods are worth what they cost when they were sold, so the
		// refunds take their unit costs from the sale's own snapshot rather
		// than being resolved again at refund time.
		$unit_costs = array();

		foreach ( $items as $item ) {
			$unit_costs[ $item->order_item_id ] = $item->unit_cogs;
		}

		$refunds = array();

		foreach ( $order->refunds as $refund ) {
			$refunds[] = $refund->with_costs( $unit_costs );
		}

		return new OrderSnapshot(
			$order->order_id,
			$order->currency,
			$order->base_currency,
			$order->rate_scaled,
			$order->event_at,
			$order->event_date_local,
			$items,
			$order->shipping_revenue,
			$order->order_level_costs,
			$this->calculation_version,
			$flags,
			$order->replacement_of_order_id,
			$refunds,
			$this->recover_cost_when_unknown
		);
	}
}
