<?php
/**
 * What WooCommerce tells us about an order.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * A plain reading of an order, with no costs resolved yet.
 *
 * This is the boundary between WooCommerce and the engine: the collector builds
 * one of these through the CRUD API, and everything downstream is pure PHP that
 * can be constructed in a test without a database.
 */
final class OrderInput {

	/**
	 * Read an order's figures as WooCommerce reports them.
	 *
	 * @param int                  $order_id                Order id.
	 * @param string               $currency                Order currency.
	 * @param string               $base_currency           Store reporting currency.
	 * @param int                  $rate_scaled             Rate multiplied by LedgerEvent::RATE_SCALE.
	 * @param string               $event_at                UTC timestamp, "Y-m-d H:i:s".
	 * @param string               $event_date_local        Site-local date, "Y-m-d".
	 * @param string               $cost_date               Date used to look up costs, "Y-m-d".
	 * @param list<OrderItemInput> $items                   Order lines.
	 * @param Money                $shipping_revenue        Shipping charged to the customer.
	 * @param list<OrderLevelCost> $order_level_costs       Costs already resolved elsewhere.
	 * @param int                  $customer_id             Customer, 0 for guests.
	 * @param string               $country                 Two letter country code.
	 * @param string               $payment_method          Gateway id.
	 * @param string               $shipping_method         Shipping method id.
	 * @param string               $status                  Order status at collection time.
	 * @param int|null             $replacement_of_order_id Original order, when this is a replacement.
	 * @param int                  $base_to_order_rate_scaled Rate converting base-currency costs into the order currency.
	 * @param list<RefundSnapshot> $refunds                 Refunds read from WooCommerce, without unit costs yet.
	 * @param string               $customer_key            Identity customer reports group on; see CustomerKey.
	 * @param list<FeeRule>        $fee_rules               Rules this order was priced with, to be kept with it.
	 */
	public function __construct(
		public readonly int $order_id,
		public readonly string $currency,
		public readonly string $base_currency,
		public readonly int $rate_scaled,
		public readonly string $event_at,
		public readonly string $event_date_local,
		public readonly string $cost_date,
		public readonly array $items,
		public readonly Money $shipping_revenue,
		public readonly array $order_level_costs = array(),
		public readonly int $customer_id = 0,
		public readonly string $country = '',
		public readonly string $payment_method = '',
		public readonly string $shipping_method = '',
		public readonly string $status = '',
		public readonly ?int $replacement_of_order_id = null,
		public readonly int $base_to_order_rate_scaled = 1000000000000,
		public readonly array $refunds = array(),
		public readonly string $customer_key = '',
		public readonly array $fee_rules = array()
	) {
	}
}
