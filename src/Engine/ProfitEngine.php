<?php
/**
 * Turns a snapshot into ledger events and profit figures.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Engine;

use Oxysoft\OxyProfit\Domain\Allocator;
use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\Flag;
use Oxysoft\OxyProfit\Domain\ItemProfit;
use Oxysoft\OxyProfit\Domain\ItemSnapshot;
use Oxysoft\OxyProfit\Domain\LedgerEvent;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\OrderSnapshot;
use Oxysoft\OxyProfit\Domain\ProfitBreakdown;
use Oxysoft\OxyProfit\Domain\ProfitResult;
use Oxysoft\OxyProfit\Domain\RefundItemSnapshot;
use Oxysoft\OxyProfit\Domain\RefundSnapshot;

/**
 * The deterministic heart of the plugin.
 *
 * Pure: it reads a snapshot and returns a result. It touches no database, no
 * WordPress function and no clock, so the same snapshot always produces the
 * same events, byte for byte (invariant A2/P5).
 *
 * See docs/profit-formulas.md sections 3 and 4.
 */
final class ProfitEngine {

	/**
	 * Version of the formulas this engine implements.
	 *
	 * Raised only when a change alters the numeric result of an existing
	 * scenario, so history never becomes ambiguous.
	 */
	public const CALCULATION_VERSION = 1;

	/**
	 * Source type recorded on the events this engine produces.
	 */
	private const SOURCE_TYPE = 'order';

	/**
	 * Source type recorded on the events a refund produces.
	 */
	private const SOURCE_TYPE_REFUND = 'refund';

	/**
	 * Compute an order's profit from its snapshot.
	 *
	 * @param OrderSnapshot $snapshot Frozen inputs.
	 * @return ProfitResult
	 */
	public function calculate( OrderSnapshot $snapshot ): ProfitResult {
		$flags = $snapshot->flags;

		/**
		 * Events belonging to a specific line, keyed by order item id.
		 *
		 * @var array<int, list<LedgerEvent>> $item_events
		 */
		$item_events = array();

		foreach ( $snapshot->items as $item ) {
			$events = $this->item_events( $snapshot, $item );

			$item_events[ $item->order_item_id ] = $events;

			if ( ! $item->has_cost() ) {
				$flags[] = Flag::MISSING_COST;
			}
		}

		$order_events = $this->order_level_events( $snapshot );

		foreach ( $snapshot->refunds as $refund ) {
			foreach ( $this->refund_events( $snapshot, $refund ) as $order_item_id => $events ) {
				if ( 0 === $order_item_id ) {
					array_push( $order_events, ...$events );

					continue;
				}

				$item_events[ $order_item_id ] = array_merge( $item_events[ $order_item_id ] ?? array(), $events );
			}
		}

		$all_events = $order_events;

		foreach ( $item_events as $events ) {
			array_push( $all_events, ...$events );
		}

		$breakdown = ProfitBreakdown::from_events( $snapshot->base_currency, $all_events );

		if ( $breakdown->net_revenue()->is_negative() ) {
			$flags[] = Flag::NEGATIVE_REVENUE;
		}

		$items = $this->item_profits( $snapshot, $item_events, $order_events );

		return new ProfitResult(
			$snapshot->order_id,
			$all_events,
			$breakdown,
			$items,
			$this->unique_flags( $flags ),
			$snapshot->calculation_version
		);
	}

	/**
	 * Deduplicate flags by value.
	 *
	 * Enum cases are not string-convertible, so array_unique() cannot be used.
	 *
	 * @param list<Flag> $flags Flags, possibly repeated.
	 * @return list<Flag>
	 */
	private function unique_flags( array $flags ): array {
		$unique = array();

		foreach ( $flags as $flag ) {
			$unique[ $flag->value ] = $flag;
		}

		ksort( $unique );

		return array_values( $unique );
	}

	/**
	 * The events one order line produces.
	 *
	 * @param OrderSnapshot $snapshot Order snapshot.
	 * @param ItemSnapshot  $item     Line snapshot.
	 * @return list<LedgerEvent>
	 */
	private function item_events( OrderSnapshot $snapshot, ItemSnapshot $item ): array {
		$events = array();

		$events[] = $this->make_event( $snapshot, EventType::SALE, $item->line_subtotal, $item );

		$discount = $item->discount();

		if ( ! $discount->is_zero() ) {
			$events[] = $this->make_event( $snapshot, EventType::DISCOUNT, $discount, $item );
		}

		// A replacement's costs belong to the sale it replaces, and are booked
		// there. Booking them here as well would count them twice and make the
		// replacement look like a free order that cost nothing.
		if ( $snapshot->is_replacement() ) {
			return $events;
		}

		$line_costs = array(
			EventType::COGS->value        => $item->line_cost( $item->unit_cogs ),
			EventType::PACKAGING->value   => $item->line_cost( $item->unit_packaging ),
			EventType::FULFILLMENT->value => $item->line_cost( $item->unit_fulfillment ),
			EventType::OTHER_COST->value  => $item->line_cost( $item->unit_other_cost ),
		);

		foreach ( $line_costs as $type_value => $cost ) {
			// A null cost is unknown, not zero: no event is written and the
			// order is flagged instead. A resolved cost of exactly zero is a
			// legitimate answer and is skipped only because it changes nothing.
			if ( null === $cost || $cost->is_zero() ) {
				continue;
			}

			$events[] = $this->make_event( $snapshot, EventType::from( $type_value ), $cost, $item );
		}

		return $events;
	}

	/**
	 * The events that belong to the order rather than to a line.
	 *
	 * @param OrderSnapshot $snapshot Order snapshot.
	 * @return list<LedgerEvent>
	 */
	private function order_level_events( OrderSnapshot $snapshot ): array {
		$events = array();

		if ( ! $snapshot->shipping_revenue->is_zero() ) {
			$events[] = $this->make_event(
				$snapshot,
				EventType::SHIPPING_REVENUE,
				$snapshot->shipping_revenue,
				null
			);
		}

		foreach ( $snapshot->order_level_costs as $cost ) {
			if ( $cost->magnitude->is_zero() || $snapshot->is_replacement() ) {
				continue;
			}

			$events[] = $this->make_event(
				$snapshot,
				$cost->type,
				$cost->magnitude,
				null,
				$cost->source_reference
			);
		}

		return $events;
	}

	/**
	 * The events one refund produces, grouped by the line they belong to.
	 *
	 * Key 0 holds the events that belong to the order rather than to a line:
	 * refunded shipping, the payment fee written back, the cost of the return
	 * itself.
	 *
	 * The dates come from the refund, not from the sale, so a June refund lands
	 * in June's figures rather than reopening March.
	 *
	 * @param OrderSnapshot  $snapshot Order snapshot.
	 * @param RefundSnapshot $refund   Refund snapshot.
	 * @return array<int, list<LedgerEvent>>
	 */
	private function refund_events( OrderSnapshot $snapshot, RefundSnapshot $refund ): array {
		$grouped = array( 0 => array() );

		foreach ( $refund->items as $item ) {
			$events = array();

			if ( ! $item->amount->is_zero() ) {
				$events[] = $this->refund_event(
					$snapshot,
					$refund,
					EventType::REFUND,
					$item->amount,
					$item,
					$refund->reference()
				);
			}

			$recovery = $item->cost_recovery( $snapshot->recover_cost_when_unknown );

			if ( null !== $recovery && ! $recovery->is_zero() ) {
				$events[] = $this->refund_event(
					$snapshot,
					$refund,
					EventType::COGS_RECOVERY,
					$recovery,
					$item,
					$refund->reference()
				);
			}

			if ( array() !== $events ) {
				$grouped[ $item->order_item_id ] = array_merge(
					$grouped[ $item->order_item_id ] ?? array(),
					$events
				);
			}
		}

		if ( ! $refund->shipping_amount->is_zero() ) {
			$grouped[0][] = $this->refund_event(
				$snapshot,
				$refund,
				EventType::REFUND,
				$refund->shipping_amount,
				null,
				$refund->reference() . ':shipping'
			);
		}

		if ( ! $refund->fee_reversal->is_zero() ) {
			$grouped[0][] = $this->refund_event(
				$snapshot,
				$refund,
				$refund->fee_event_type,
				$refund->fee_reversal,
				null,
				$refund->reference() . ':fee',
				true
			);
		}

		if ( ! $refund->return_cost->is_zero() ) {
			$grouped[0][] = $this->refund_event(
				$snapshot,
				$refund,
				EventType::RETURN_COST,
				$refund->return_cost,
				null,
				$refund->reference() . ':return'
			);
		}

		return $grouped;
	}

	/**
	 * Build one event belonging to a refund.
	 *
	 * @param OrderSnapshot           $snapshot         Order snapshot.
	 * @param RefundSnapshot          $refund           Refund snapshot.
	 * @param EventType               $type             Event type.
	 * @param Money                   $magnitude        Amount, sign supplied by the type.
	 * @param RefundItemSnapshot|null $item             Line the event belongs to, if any.
	 * @param string                  $source_reference Distinguishes repeated facts.
	 * @param bool                    $is_reversal      Whether it undoes an earlier event.
	 * @return LedgerEvent
	 */
	private function refund_event(
		OrderSnapshot $snapshot,
		RefundSnapshot $refund,
		EventType $type,
		Money $magnitude,
		?RefundItemSnapshot $item,
		string $source_reference,
		bool $is_reversal = false
	): LedgerEvent {
		return new LedgerEvent(
			$type,
			$magnitude,
			$snapshot->base_currency,
			$snapshot->rate_scaled,
			$snapshot->order_id,
			null === $item ? 0 : $item->order_item_id,
			null === $item ? 0 : $item->product_id,
			null === $item ? 0 : $item->variation_id,
			null === $item ? 0 : $item->quantity_scaled,
			self::SOURCE_TYPE_REFUND,
			$source_reference,
			$refund->event_at,
			$refund->event_date_local,
			$snapshot->calculation_version,
			$is_reversal
		);
	}

	/**
	 * Build one event, filling in everything that comes from the snapshot.
	 *
	 * @param OrderSnapshot     $snapshot         Order snapshot.
	 * @param EventType         $type             Event type.
	 * @param Money             $magnitude        Amount, sign supplied by the type.
	 * @param ItemSnapshot|null $item             Line the event belongs to, if any.
	 * @param string            $source_reference Distinguishes repeated facts.
	 * @return LedgerEvent
	 */
	private function make_event(
		OrderSnapshot $snapshot,
		EventType $type,
		Money $magnitude,
		?ItemSnapshot $item,
		string $source_reference = ''
	): LedgerEvent {
		return new LedgerEvent(
			$type,
			$magnitude,
			$snapshot->base_currency,
			$snapshot->rate_scaled,
			$snapshot->order_id,
			null === $item ? 0 : $item->order_item_id,
			null === $item ? 0 : $item->product_id,
			null === $item ? 0 : $item->variation_id,
			null === $item ? 0 : $item->quantity_scaled,
			self::SOURCE_TYPE,
			$source_reference,
			$snapshot->event_at,
			$snapshot->event_date_local,
			$snapshot->calculation_version
		);
	}

	/**
	 * Per-line profit, including each line's exact share of the order costs.
	 *
	 * @param OrderSnapshot                 $snapshot     Order snapshot.
	 * @param array<int, list<LedgerEvent>> $item_events  Events keyed by order item id.
	 * @param list<LedgerEvent>             $order_events Order-level events.
	 * @return list<ItemProfit>
	 */
	private function item_profits( OrderSnapshot $snapshot, array $item_events, array $order_events ): array {
		if ( array() === $snapshot->items ) {
			return array();
		}

		$breakdowns = array();

		foreach ( $snapshot->items as $item ) {
			$breakdowns[ $item->order_item_id ] = ProfitBreakdown::from_events(
				$snapshot->base_currency,
				$item_events[ $item->order_item_id ] ?? array()
			);
		}

		$weights = $this->allocation_weights( $snapshot );

		foreach ( $order_events as $event ) {
			$shares = Allocator::allocate( $event->base_amount->minor(), $weights );

			foreach ( $shares as $order_item_id => $share ) {
				$breakdowns[ $order_item_id ]->add(
					$event->type,
					Money::from_minor( $share, $snapshot->base_currency )
				);
			}
		}

		$profits = array();

		foreach ( $snapshot->items as $item ) {
			$profits[] = new ItemProfit(
				$item->order_item_id,
				$item->product_id,
				$item->variation_id,
				$item->primary_category_id,
				$item->quantity_scaled,
				$breakdowns[ $item->order_item_id ],
				$item->has_cost() ? array() : array( Flag::MISSING_COST )
			);
		}

		return $profits;
	}

	/**
	 * Weights used to push order-level costs down to the lines.
	 *
	 * Net revenue first, because a line that earns more should carry more of
	 * the gateway fee. Quantity is the fallback for a fully discounted order,
	 * and the allocator itself falls back to an equal split when even that is
	 * zero. See docs/profit-formulas.md section 1.3.
	 *
	 * @param OrderSnapshot $snapshot Order snapshot.
	 * @return array<int, int>
	 */
	private function allocation_weights( OrderSnapshot $snapshot ): array {
		$by_revenue = array();

		foreach ( $snapshot->items as $item ) {
			$by_revenue[ $item->order_item_id ] = max( 0, $item->line_total->minor() );
		}

		if ( array_sum( $by_revenue ) > 0 ) {
			return $by_revenue;
		}

		$by_quantity = array();

		foreach ( $snapshot->items as $item ) {
			$by_quantity[ $item->order_item_id ] = max( 0, $item->quantity_scaled );
		}

		return $by_quantity;
	}
}
