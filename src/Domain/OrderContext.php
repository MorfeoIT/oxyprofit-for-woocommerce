<?php
/**
 * The facts a fee rule can be matched against.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * A flat reading of one order, for rule matching and fee calculation.
 *
 * Deliberately separate from OrderInput: rules ask different questions of an
 * order than the profit engine does, and keeping the two apart means a change
 * to matching cannot disturb the calculation.
 */
final class OrderContext {

	/**
	 * Describe an order for the rule engine.
	 *
	 * @param string       $currency               Order currency.
	 * @param Money        $product_revenue_gross  Goods at list price, before discounts.
	 * @param Money        $product_revenue_net    Goods after discounts.
	 * @param Money        $shipping_revenue       Shipping charged to the customer.
	 * @param int          $quantity_scaled        Total units, multiplied by 10000.
	 * @param string       $payment_method         Gateway id.
	 * @param string       $shipping_method        Shipping method id.
	 * @param string       $country                Two letter country code.
	 * @param list<string> $coupon_codes           Coupons applied.
	 * @param list<string> $customer_roles         Roles of the customer.
	 * @param list<int>    $product_ids            Products in the order.
	 * @param list<int>    $variation_ids          Variations in the order.
	 * @param list<int>    $category_ids           Categories represented in the order.
	 * @param Money|null   $amount_paid            What the customer paid, tax included. Null when unknown.
	 */
	public function __construct(
		public readonly string $currency,
		public readonly Money $product_revenue_gross,
		public readonly Money $product_revenue_net,
		public readonly Money $shipping_revenue,
		public readonly int $quantity_scaled = 0,
		public readonly string $payment_method = '',
		public readonly string $shipping_method = '',
		public readonly string $country = '',
		public readonly array $coupon_codes = array(),
		public readonly array $customer_roles = array(),
		public readonly array $product_ids = array(),
		public readonly array $variation_ids = array(),
		public readonly array $category_ids = array(),
		public readonly ?Money $amount_paid = null
	) {
	}

	/**
	 * The amount a percentage fee applies to.
	 *
	 * @param FeeBase $base Which base the rule declared.
	 * @return Money
	 */
	public function base( FeeBase $base ): Money {
		return match ( $base ) {
			FeeBase::PRODUCT_REVENUE_NET   => $this->product_revenue_net,
			FeeBase::PRODUCT_REVENUE_GROSS => $this->product_revenue_gross,
			FeeBase::ORDER_TOTAL           => $this->order_total(),
			FeeBase::AMOUNT_PAID           => $this->amount_paid(),
		};
	}

	/**
	 * What the customer paid, tax included.
	 *
	 * Falls back to the order total when the caller does not know: the two are
	 * the same figure on an order without tax.
	 *
	 * @return Money
	 */
	public function amount_paid(): Money {
		return $this->amount_paid ?? $this->order_total();
	}

	/**
	 * Goods after discounts plus shipping, as the reports count them.
	 *
	 * @return Money
	 */
	public function order_total(): Money {
		return $this->product_revenue_net->add( $this->shipping_revenue );
	}
}
