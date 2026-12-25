<?php
/**
 * Reads a WooCommerce order into a plain input object.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Integration;

use Oxysoft\OxyProfit\Domain\CustomerKey;
use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\FeeBase;
use Oxysoft\OxyProfit\Domain\FeeRule;
use Oxysoft\OxyProfit\Domain\FeeType;
use Oxysoft\OxyProfit\Domain\LedgerEvent;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\OrderContext;
use Oxysoft\OxyProfit\Domain\OrderInput;
use Oxysoft\OxyProfit\Domain\OrderItemInput;
use Oxysoft\OxyProfit\Domain\OrderLevelCost;
use Oxysoft\OxyProfit\Domain\RefundFeePolicy;
use Oxysoft\OxyProfit\Domain\RefundItemSnapshot;
use Oxysoft\OxyProfit\Domain\RefundSnapshot;
use Oxysoft\OxyProfit\Domain\ReturnCondition;
use Oxysoft\OxyProfit\Engine\ManualOrderCost;
use Oxysoft\OxyProfit\Engine\OrderCostResolver;
use Oxysoft\OxyProfit\Engine\RuleMatcher;
use Oxysoft\OxyProfit\Persistence\CostRuleRepository;
use Oxysoft\OxyProfit\Support\CustomerSalt;
use Oxysoft\OxyProfit\Support\Settings;
use WC_Order;
use WC_Order_Item_Product;

/**
 * The only class that knows what a WooCommerce order looks like.
 *
 * Everything is read through the CRUD API, never from wp_posts or wp_postmeta,
 * because with HPOS an order is not a post. Nothing economic happens here: the
 * collector reads, the engine decides.
 */
final class OrderCollector {

	/**
	 * Order meta holding costs typed onto the order by hand.
	 */
	public const MANUAL_COSTS_META = '_oxyprofit_manual_costs';

	/**
	 * Refund meta recording what happened to the goods.
	 */
	public const RETURN_CONDITION_META = '_oxyprofit_return_condition';

	/**
	 * Refund meta holding what taking the goods back cost.
	 */
	public const RETURN_COST_META = '_oxyprofit_return_cost';

	/**
	 * Order meta linking a replacement to the sale it makes good.
	 */
	public const REPLACEMENT_OF_META = '_oxyprofit_replacement_of';

	/**
	 * Order meta holding a replacement's own cost, in minor units.
	 */
	public const REPLACEMENT_COST_META = '_oxyprofit_replacement_cost_minor';

	/**
	 * Take the collaborators that price the order's own costs.
	 *
	 * @param OrderCostResolver  $resolver Turns rules and manual entries into costs.
	 * @param CostRuleRepository $rules    The store's fee rules.
	 */
	public function __construct(
		private readonly OrderCostResolver $resolver,
		private readonly CostRuleRepository $rules
	) {
	}

	/**
	 * Build the engine's input from an order.
	 *
	 * @param WC_Order           $order  Order to read.
	 * @param list<FeeRule>|null $frozen Rules the order was first priced with, or null to use today's.
	 * @return OrderInput
	 */
	public function collect( WC_Order $order, ?array $frozen = null ): OrderInput {
		$currency      = $order->get_currency();
		$base_currency = get_woocommerce_currency();
		$includes_tax  = Settings::includes_tax();

		$created = $order->get_date_created();
		$paid    = $order->get_date_paid();

		$event_at   = null === $created ? gmdate( 'Y-m-d H:i:s' ) : gmdate( 'Y-m-d H:i:s', $created->getTimestamp() );
		$date_local = null === $created ? current_time( 'Y-m-d' ) : $created->date( 'Y-m-d' );

		$cost_date = $this->cost_date( $date_local, $paid, $order );

		$items = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$subtotal = (float) $item->get_subtotal() + ( $includes_tax ? (float) $item->get_subtotal_tax() : 0.0 );
			$total    = (float) $item->get_total() + ( $includes_tax ? (float) $item->get_total_tax() : 0.0 );

			$items[] = new OrderItemInput(
				(int) $item_id,
				(int) $item->get_product_id(),
				(int) $item->get_variation_id(),
				$this->primary_category_id( (int) $item->get_product_id() ),
				(int) round( (float) $item->get_quantity() * 10000 ),
				$this->money( $subtotal, $currency ),
				$this->money( $total, $currency )
			);
		}

		$shipping_revenue = $this->money(
			(float) $order->get_shipping_total() + ( $includes_tax ? (float) $order->get_shipping_tax() : 0.0 ),
			$currency
		);

		$context  = $this->context( $order, $items, $shipping_revenue, $currency );
		$to_order = $this->base_to_order_rate( $order, $currency, $base_currency );
		$in_force = $frozen ?? $this->rules->enabled();
		$rules    = array_map(
			static fn ( FeeRule $rule ): FeeRule => $rule->in_currency( $currency, $to_order ),
			$in_force
		);

		$order_level_costs = array_merge(
			$this->resolver->resolve( $context, $rules, $this->manual_costs( $order, $currency ) ),
			$this->replacement_costs( $order, $currency )
		);

		return new OrderInput(
			$order->get_id(),
			$currency,
			$base_currency,
			$this->exchange_rate( $order, $currency, $base_currency ),
			$event_at,
			$date_local,
			$cost_date,
			$items,
			$shipping_revenue,
			$order_level_costs,
			(int) $order->get_customer_id(),
			$this->country( $order ),
			(string) $order->get_payment_method(),
			$this->shipping_method( $order ),
			$order->get_status(),
			$this->replacement_of( $order ),
			$to_order,
			$this->refunds( $order, $context, $rules, $currency ),
			$this->customer_key( $order ),
			$in_force
		);
	}

	/**
	 * The identity customer reports group this order under.
	 *
	 * A registered buyer is their user id. A guest is a hash of their billing
	 * address, so that two orders from the same person are one customer without
	 * the plugin ever storing the address. An order with neither is its own
	 * customer, which understates loyalty rather than inventing it.
	 *
	 * @param WC_Order $order Order being read.
	 * @return string
	 */
	private function customer_key( WC_Order $order ): string {
		$user_id = (int) $order->get_customer_id();

		if ( $user_id > 0 ) {
			return CustomerKey::for_user( $user_id )->value;
		}

		$guest = CustomerKey::for_guest( (string) $order->get_billing_email(), CustomerSalt::get() );

		return ( $guest ?? CustomerKey::for_anonymous_order( (int) $order->get_id() ) )->value;
	}

	/**
	 * The refunds recorded against this order.
	 *
	 * WooCommerce stores a refund as an order of its own with negative
	 * quantities and totals; the magnitudes are what the ledger wants.
	 *
	 * Unit costs are deliberately absent: this class reads WooCommerce and knows
	 * nothing about costs. The snapshot factory attaches them.
	 *
	 * @param WC_Order      $order    Order being read.
	 * @param OrderContext  $context  The order, for the fee reversal.
	 * @param list<FeeRule> $rules    Rules in force.
	 * @param string        $currency Order currency.
	 * @return list<RefundSnapshot>
	 */
	private function refunds( WC_Order $order, OrderContext $context, array $rules, string $currency ): array {
		$includes_tax = Settings::includes_tax();
		$default      = ReturnCondition::tryFrom( (string) Settings::get( 'return_condition_default' ) )
			?? ReturnCondition::UNKNOWN;

		$snapshots = array();

		foreach ( $order->get_refunds() as $refund ) {
			$condition = ReturnCondition::tryFrom( (string) $refund->get_meta( self::RETURN_CONDITION_META ) )
				?? $default;

			$lines = array();

			foreach ( $refund->get_items() as $line ) {
				if ( ! $line instanceof WC_Order_Item_Product ) {
					continue;
				}

				$amount = abs( (float) $line->get_total() )
					+ ( $includes_tax ? abs( (float) $line->get_total_tax() ) : 0.0 );

				$lines[] = new RefundItemSnapshot(
					(int) $line->get_meta( '_refunded_item_id' ),
					(int) $line->get_product_id(),
					(int) $line->get_variation_id(),
					(int) round( abs( (float) $line->get_quantity() ) * 10000 ),
					$this->money( $amount, $currency ),
					$condition
				);
			}

			$shipping = abs( (float) $refund->get_shipping_total() )
				+ ( $includes_tax ? abs( (float) $refund->get_shipping_tax() ) : 0.0 );

			$created = $refund->get_date_created();

			$snapshots[] = new RefundSnapshot(
				$refund->get_id(),
				null === $created ? gmdate( 'Y-m-d H:i:s' ) : gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ),
				null === $created ? current_time( 'Y-m-d' ) : $created->date( 'Y-m-d' ),
				$lines,
				$this->money( $shipping, $currency ),
				$this->fee_reversal(
					$context,
					$rules,
					$lines,
					$this->money( $shipping, $currency ),
					$this->money( abs( (float) $refund->get_total() ), $currency ),
					$currency
				),
				$this->money( abs( (float) $refund->get_meta( self::RETURN_COST_META ) ), $currency )
			);
		}

		return $snapshots;
	}

	/**
	 * How much of the payment fee comes back with a refund.
	 *
	 * Recomputed from the rule that priced the order rather than stored, so the
	 * percentage and fixed parts stay distinguishable: most processors return
	 * one and keep the other.
	 *
	 * @param OrderContext             $context  The order.
	 * @param list<FeeRule>            $rules    Rules in force.
	 * @param list<RefundItemSnapshot> $lines    Lines being refunded.
	 * @param Money                    $shipping Shipping being refunded.
	 * @param Money                    $returned Everything given back, tax included.
	 * @param string                   $currency Order currency.
	 * @return Money
	 */
	private function fee_reversal( OrderContext $context, array $rules, array $lines, Money $shipping, Money $returned, string $currency ): Money {
		$policy = RefundFeePolicy::tryFrom( (string) Settings::get( 'refund_fee_policy' ) )
			?? RefundFeePolicy::RETAINED;

		if ( RefundFeePolicy::RETAINED === $policy ) {
			return Money::zero( $currency );
		}

		$rule = ( new RuleMatcher() )->best_for( $rules, $context, FeeType::GATEWAY );

		if ( null === $rule ) {
			return Money::zero( $currency );
		}

		$refunded = $shipping;

		foreach ( $lines as $line ) {
			$refunded = $refunded->add( $line->amount );
		}

		// Like against like: a fee taken on the money that moved is given back
		// on the money that moved, tax included.
		if ( FeeBase::AMOUNT_PAID === $rule->base ) {
			$refunded = $returned;
		}

		$base = $context->base( $rule->base );

		return $policy->reversal( $base->percentage( $rule->percentage_bp ), $rule->fixed, $refunded, $base );
	}

	/**
	 * What the replacements of this order have cost, if any.
	 *
	 * Each replacement records its own cost when it is calculated, so this is a
	 * meta read per linked order rather than a second calculation.
	 *
	 * @param WC_Order $order    Order being read.
	 * @param string   $currency Order currency.
	 * @return list<OrderLevelCost>
	 */
	private function replacement_costs( WC_Order $order, string $currency ): array {
		$replacements = wc_get_orders(
			array(
				'limit'      => 20,
				'return'     => 'ids',
				'meta_key'   => self::REPLACEMENT_OF_META,   // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => (string) $order->get_id(),   // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		$costs = array();

		foreach ( is_array( $replacements ) ? $replacements : array() as $replacement_id ) {
			$replacement = wc_get_order( $replacement_id );

			if ( ! $replacement instanceof WC_Order ) {
				continue;
			}

			$minor = (int) $replacement->get_meta( self::REPLACEMENT_COST_META );

			if ( 0 === $minor ) {
				continue;
			}

			$costs[] = new OrderLevelCost(
				EventType::REPLACEMENT_COST,
				Money::from_minor( $minor, $currency ),
				'replacement:' . $replacement_id
			);
		}

		return $costs;
	}

	/**
	 * Describe the order for the rule engine.
	 *
	 * @param WC_Order             $order            Order being read.
	 * @param list<OrderItemInput> $items            Lines already collected.
	 * @param Money                $shipping_revenue Shipping charged to the customer.
	 * @param string               $currency         Order currency.
	 * @return OrderContext
	 */
	private function context( WC_Order $order, array $items, Money $shipping_revenue, string $currency ): OrderContext {
		$gross    = Money::zero( $currency );
		$net      = Money::zero( $currency );
		$quantity = 0;

		$product_ids   = array();
		$variation_ids = array();
		$category_ids  = array();

		foreach ( $items as $item ) {
			$gross     = $gross->add( $item->line_subtotal );
			$net       = $net->add( $item->line_total );
			$quantity += $item->quantity_scaled;

			$product_ids[] = $item->product_id;

			if ( 0 !== $item->variation_id ) {
				$variation_ids[] = $item->variation_id;
			}

			foreach ( $this->category_ids( $item->product_id ) as $category_id ) {
				$category_ids[] = $category_id;
			}
		}

		return new OrderContext(
			$currency,
			$gross,
			$net,
			$shipping_revenue,
			$quantity,
			(string) $order->get_payment_method(),
			$this->shipping_method( $order ),
			$this->country( $order ),
			array_values( array_map( 'strval', $order->get_coupon_codes() ) ),
			$this->customer_roles( (int) $order->get_customer_id() ),
			array_values( array_unique( $product_ids ) ),
			array_values( array_unique( $variation_ids ) ),
			array_values( array_unique( $category_ids ) ),
			$this->money( (float) $order->get_total(), $currency )
		);
	}

	/**
	 * Every category a product belongs to, for rule matching.
	 *
	 * Distinct from the single attribution category used for reporting: a rule
	 * asking "does this order contain anything from Furniture" should say yes
	 * even when Furniture is not the product's primary category.
	 *
	 * @param int $product_id Product to inspect.
	 * @return list<int>
	 */
	private function category_ids( int $product_id ): array {
		$terms = get_the_terms( $product_id, 'product_cat' );

		if ( ! is_array( $terms ) ) {
			return array();
		}

		return array_values( array_map( static fn ( $term ): int => (int) $term->term_id, $terms ) );
	}

	/**
	 * The roles of the customer who placed the order.
	 *
	 * @param int $customer_id User id, 0 for a guest.
	 * @return list<string>
	 */
	private function customer_roles( int $customer_id ): array {
		if ( 0 === $customer_id ) {
			return array( 'guest' );
		}

		$user = get_userdata( $customer_id );

		if ( false === $user ) {
			return array( 'guest' );
		}

		return array_values( array_map( 'strval', $user->roles ) );
	}

	/**
	 * Costs typed onto this order by hand.
	 *
	 * Stored as order meta rather than in a table: they belong to the order,
	 * there are a handful at most, and they are never queried analytically.
	 * Anything unreadable is skipped, not guessed at.
	 *
	 * @param WC_Order $order    Order being read.
	 * @param string   $currency Order currency.
	 * @return list<ManualOrderCost>
	 */
	private function manual_costs( WC_Order $order, string $currency ): array {
		$stored = $order->get_meta( self::MANUAL_COSTS_META );

		if ( is_string( $stored ) ) {
			$stored = json_decode( $stored, true );
		}

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$costs    = array();
		$sequence = 0;

		foreach ( $stored as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['type'], $entry['minor'] ) ) {
				continue;
			}

			$type = FeeType::tryFrom( (string) $entry['type'] );

			if ( null === $type ) {
				continue;
			}

			$costs[] = new ManualOrderCost(
				$type,
				Money::from_minor( (int) $entry['minor'], (string) ( $entry['currency'] ?? $currency ) ),
				isset( $entry['note'] ) ? (string) $entry['note'] : '',
				$sequence++
			);
		}

		return $costs;
	}

	/**
	 * The date used to look up historical costs.
	 *
	 * @param string            $created_local Site-local creation date.
	 * @param \WC_DateTime|null $paid          Payment date, if any.
	 * @param WC_Order          $order         Order being read.
	 * @return string
	 */
	private function cost_date( string $created_local, $paid, WC_Order $order ): string {
		$basis = (string) Settings::get( 'cost_date_basis' );

		if ( 'order_paid' === $basis && null !== $paid ) {
			return $paid->date( 'Y-m-d' );
		}

		if ( 'order_completed' === $basis ) {
			$completed = $order->get_date_completed();

			if ( null !== $completed ) {
				return $completed->date( 'Y-m-d' );
			}
		}

		return $created_local;
	}

	/**
	 * Exchange rate from the order currency to the reporting currency.
	 *
	 * WooCommerce core does not record one, so multi-currency plugins supply it
	 * through the filter. A missing rate is not guessed: the order is stored at
	 * parity and flagged, rather than silently converted with a made-up number.
	 *
	 * @param WC_Order $order         Order being read.
	 * @param string   $currency      Order currency.
	 * @param string   $base_currency Reporting currency.
	 * @return int
	 */
	private function exchange_rate( WC_Order $order, string $currency, string $base_currency ): int {
		if ( $currency === $base_currency ) {
			return LedgerEvent::RATE_SCALE;
		}

		/**
		 * Filters the exchange rate used to convert an order into the store's
		 * reporting currency.
		 *
		 * @since 0.1.0
		 *
		 * @param int      $rate_scaled Rate multiplied by LedgerEvent::RATE_SCALE.
		 * @param WC_Order $order       Order being converted.
		 * @param string   $currency    Order currency.
		 * @param string   $base        Reporting currency.
		 */
		$rate = apply_filters( 'oxyprofit_exchange_rate', LedgerEvent::RATE_SCALE, $order, $currency, $base_currency );

		return max( 1, (int) $rate );
	}

	/**
	 * Rate converting base-currency costs into the order currency.
	 *
	 * @param WC_Order $order         Order being read.
	 * @param string   $currency      Order currency.
	 * @param string   $base_currency Reporting currency.
	 * @return int
	 */
	private function base_to_order_rate( WC_Order $order, string $currency, string $base_currency ): int {
		if ( $currency === $base_currency ) {
			return LedgerEvent::RATE_SCALE;
		}

		/**
		 * Filters the rate used to express a base-currency cost in the order's
		 * currency. Supplied separately from the order rate so that a currency
		 * plugin can give the exact inverse it uses, rather than a rounded one.
		 *
		 * @since 0.1.0
		 *
		 * @param int      $rate_scaled Rate multiplied by LedgerEvent::RATE_SCALE.
		 * @param WC_Order $order       Order being converted.
		 * @param string   $currency    Order currency.
		 * @param string   $base        Reporting currency.
		 */
		$rate = apply_filters( 'oxyprofit_base_to_order_rate', LedgerEvent::RATE_SCALE, $order, $currency, $base_currency );

		return max( 1, (int) $rate );
	}

	/**
	 * The category an item's revenue is attributed to.
	 *
	 * A product can sit in several categories; attributing revenue to all of
	 * them would multiply it. The lowest term id is used by default, and the
	 * choice is filterable. See docs/profit-formulas.md section 10.
	 *
	 * @param int $product_id Product to inspect.
	 * @return int
	 */
	private function primary_category_id( int $product_id ): int {
		$terms = get_the_terms( $product_id, 'product_cat' );

		$category_id = 0;

		if ( is_array( $terms ) && array() !== $terms ) {
			$ids         = array_map( static fn ( $term ): int => (int) $term->term_id, $terms );
			$category_id = min( $ids );
		}

		/**
		 * Filters the category an item's revenue is attributed to.
		 *
		 * @since 0.1.0
		 *
		 * @param int $category_id Chosen category, 0 when none.
		 * @param int $product_id  Product being attributed.
		 */
		return (int) apply_filters( 'oxyprofit_primary_category', $category_id, $product_id );
	}

	/**
	 * Country used for geographic reporting.
	 *
	 * @param WC_Order $order Order being read.
	 * @return string
	 */
	private function country( WC_Order $order ): string {
		$country = 'shipping' === Settings::get( 'country_basis' )
			? $order->get_shipping_country()
			: $order->get_billing_country();

		return strtoupper( substr( (string) $country, 0, 2 ) );
	}

	/**
	 * Identifier of the shipping method used.
	 *
	 * @param WC_Order $order Order being read.
	 * @return string
	 */
	private function shipping_method( WC_Order $order ): string {
		foreach ( $order->get_shipping_methods() as $method ) {
			return (string) $method->get_method_id();
		}

		return '';
	}

	/**
	 * The order this one replaces, if any.
	 *
	 * @param WC_Order $order Order being read.
	 * @return int|null
	 */
	private function replacement_of( WC_Order $order ): ?int {
		$original = (int) $order->get_meta( self::REPLACEMENT_OF_META );

		return $original > 0 ? $original : null;
	}

	/**
	 * Convert a WooCommerce float amount into exact minor units.
	 *
	 * WooCommerce hands out floats; this is the one place they are allowed, and
	 * they are turned into integers immediately. The string round-trip avoids
	 * the binary representation error that a direct cast would carry in.
	 *
	 * @param float  $amount   Amount as WooCommerce reports it.
	 * @param string $currency Currency of the amount.
	 * @return Money
	 */
	private function money( float $amount, string $currency ): Money {
		return Money::from_decimal_string( number_format( $amount, 6, '.', '' ), $currency );
	}
}
