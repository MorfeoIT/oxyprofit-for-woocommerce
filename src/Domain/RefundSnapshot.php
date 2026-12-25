<?php
/**
 * One refund, frozen.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * A refund is a set of economic facts, not a subtraction from a total.
 *
 * Money going back, goods possibly coming back, a fee possibly written back,
 * and a return that may itself have cost something. Treating it as
 * `profit = total − refunded` loses all four distinctions.
 *
 * See docs/profit-formulas.md section 7.
 */
final class RefundSnapshot {

	/**
	 * Freeze one refund.
	 *
	 * @param int                      $refund_id        WooCommerce refund id.
	 * @param string                   $event_at         UTC timestamp, "Y-m-d H:i:s".
	 * @param string                   $event_date_local Site-local date, "Y-m-d".
	 * @param list<RefundItemSnapshot> $items            Lines refunded.
	 * @param Money                    $shipping_amount  Shipping returned, positive.
	 * @param Money                    $fee_reversal     Payment fee written back, positive.
	 * @param Money                    $return_cost      Return shipping or restocking, positive.
	 * @param EventType                $fee_event_type   Which fee the reversal belongs to.
	 */
	public function __construct(
		public readonly int $refund_id,
		public readonly string $event_at,
		public readonly string $event_date_local,
		public readonly array $items,
		public readonly Money $shipping_amount,
		public readonly Money $fee_reversal,
		public readonly Money $return_cost,
		public readonly EventType $fee_event_type = EventType::GATEWAY_FEE
	) {
	}

	/**
	 * The same refund with the original sale's unit costs attached.
	 *
	 * The collector reads WooCommerce and knows nothing about costs; the
	 * snapshot factory resolves them once for the order and hands them down
	 * here. Refunded goods are worth what they cost when they were sold, so the
	 * costs come from the sale's own snapshot and are never looked up again.
	 *
	 * @param array<int, Money|null> $unit_costs Unit cost keyed by order item id.
	 * @return self
	 */
	public function with_costs( array $unit_costs ): self {
		$items = array();

		foreach ( $this->items as $item ) {
			$items[] = new RefundItemSnapshot(
				$item->order_item_id,
				$item->product_id,
				$item->variation_id,
				$item->quantity_scaled,
				$item->amount,
				$item->condition,
				$unit_costs[ $item->order_item_id ] ?? null
			);
		}

		return new self(
			$this->refund_id,
			$this->event_at,
			$this->event_date_local,
			$items,
			$this->shipping_amount,
			$this->fee_reversal,
			$this->return_cost,
			$this->fee_event_type
		);
	}

	/**
	 * Everything returned to the customer: goods plus shipping.
	 *
	 * @return Money
	 */
	public function total(): Money {
		$total = $this->shipping_amount;

		foreach ( $this->items as $item ) {
			$total = $total->add( $item->amount );
		}

		return $total;
	}

	/**
	 * Reference recorded on every event this refund produces.
	 *
	 * @return string
	 */
	public function reference(): string {
		return 'refund:' . $this->refund_id;
	}
}
