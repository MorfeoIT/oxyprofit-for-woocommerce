<?php
/**
 * When a fee rule applies.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * A set of conditions, all of which must hold.
 *
 * A null condition is not a condition: it does not restrict anything. The
 * number of conditions actually set is the rule's specificity, and that is what
 * settles ties between rules of equal priority — a rule about PayPal in Germany
 * beats a rule about PayPal anywhere.
 *
 * See docs/profit-formulas.md section 5.4.
 */
final class RuleConditions {

	/**
	 * Declare when a rule applies. Every argument is optional.
	 *
	 * @param string|null $gateway             Payment method id.
	 * @param string|null $shipping_method     Shipping method id.
	 * @param string|null $country             Two letter country code.
	 * @param int|null    $category_id         A category the order must contain.
	 * @param int|null    $product_id          A product the order must contain.
	 * @param int|null    $variation_id        A variation the order must contain.
	 * @param string|null $coupon              A coupon that must be applied.
	 * @param string|null $customer_role       A role the customer must have.
	 * @param Money|null  $order_total_min     Inclusive lower bound on the order total.
	 * @param Money|null  $order_total_max     Inclusive upper bound on the order total.
	 * @param int|null    $quantity_min_scaled Inclusive lower bound on units, × 10000.
	 * @param int|null    $quantity_max_scaled Inclusive upper bound on units, × 10000.
	 */
	public function __construct(
		public readonly ?string $gateway = null,
		public readonly ?string $shipping_method = null,
		public readonly ?string $country = null,
		public readonly ?int $category_id = null,
		public readonly ?int $product_id = null,
		public readonly ?int $variation_id = null,
		public readonly ?string $coupon = null,
		public readonly ?string $customer_role = null,
		public readonly ?Money $order_total_min = null,
		public readonly ?Money $order_total_max = null,
		public readonly ?int $quantity_min_scaled = null,
		public readonly ?int $quantity_max_scaled = null
	) {
	}

	/**
	 * Whether every declared condition holds for this order.
	 *
	 * @param OrderContext $context The order being priced.
	 * @return bool
	 */
	public function matches( OrderContext $context ): bool {
		if ( ! $this->same( $this->gateway, $context->payment_method ) ) {
			return false;
		}

		if ( ! $this->same( $this->shipping_method, $context->shipping_method ) ) {
			return false;
		}

		if ( ! $this->same( $this->country, $context->country ) ) {
			return false;
		}

		if ( null !== $this->category_id && ! in_array( $this->category_id, $context->category_ids, true ) ) {
			return false;
		}

		if ( null !== $this->product_id && ! in_array( $this->product_id, $context->product_ids, true ) ) {
			return false;
		}

		if ( null !== $this->variation_id && ! in_array( $this->variation_id, $context->variation_ids, true ) ) {
			return false;
		}

		if ( null !== $this->coupon && ! $this->contains( $this->coupon, $context->coupon_codes ) ) {
			return false;
		}

		if ( null !== $this->customer_role && ! $this->contains( $this->customer_role, $context->customer_roles ) ) {
			return false;
		}

		$total = $context->order_total();

		if ( null !== $this->order_total_min && $total->minor() < $this->order_total_min->minor() ) {
			return false;
		}

		if ( null !== $this->order_total_max && $total->minor() > $this->order_total_max->minor() ) {
			return false;
		}

		if ( null !== $this->quantity_min_scaled && $context->quantity_scaled < $this->quantity_min_scaled ) {
			return false;
		}

		if ( null !== $this->quantity_max_scaled && $context->quantity_scaled > $this->quantity_max_scaled ) {
			return false;
		}

		return true;
	}

	/**
	 * How many conditions are actually set.
	 *
	 * @return int
	 */
	public function specificity(): int {
		$set = 0;

		foreach ( get_object_vars( $this ) as $value ) {
			if ( null !== $value ) {
				++$set;
			}
		}

		return $set;
	}

	/**
	 * Whether any condition at all is set.
	 *
	 * @return bool
	 */
	public function is_unconditional(): bool {
		return 0 === $this->specificity();
	}

	/**
	 * Render for storage as JSON.
	 *
	 * Money is stored as minor units plus its currency, never as a decimal
	 * string, so a round trip through the database cannot lose a cent.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$data = array();

		foreach ( get_object_vars( $this ) as $name => $value ) {
			if ( null === $value ) {
				continue;
			}

			$data[ $name ] = $value instanceof Money
				? array(
					'minor'    => $value->minor(),
					'currency' => $value->currency(),
				)
				: $value;
		}

		return $data;
	}

	/**
	 * Rebuild from stored JSON.
	 *
	 * Unknown keys are ignored rather than trusted: the conditions column is
	 * data, and data from a database can be older than the code reading it.
	 *
	 * @param array<string, mixed> $data Stored conditions.
	 * @return self
	 */
	public static function from_array( array $data ): self {
		$money = static function ( $value ): ?Money {
			if ( ! is_array( $value ) || ! isset( $value['minor'], $value['currency'] ) ) {
				return null;
			}

			return Money::from_minor( (int) $value['minor'], (string) $value['currency'] );
		};

		$text = static function ( $value ): ?string {
			return is_string( $value ) && '' !== $value ? $value : null;
		};

		$number = static function ( $value ): ?int {
			return is_numeric( $value ) ? (int) $value : null;
		};

		return new self(
			$text( $data['gateway'] ?? null ),
			$text( $data['shipping_method'] ?? null ),
			$text( $data['country'] ?? null ),
			$number( $data['category_id'] ?? null ),
			$number( $data['product_id'] ?? null ),
			$number( $data['variation_id'] ?? null ),
			$text( $data['coupon'] ?? null ),
			$text( $data['customer_role'] ?? null ),
			$money( $data['order_total_min'] ?? null ),
			$money( $data['order_total_max'] ?? null ),
			$number( $data['quantity_min_scaled'] ?? null ),
			$number( $data['quantity_max_scaled'] ?? null )
		);
	}

	/**
	 * A condition holds when it is unset, or equal ignoring case.
	 *
	 * @param string|null $expected Condition value.
	 * @param string      $actual   Order value.
	 * @return bool
	 */
	private function same( ?string $expected, string $actual ): bool {
		return null === $expected || strcasecmp( $expected, $actual ) === 0;
	}

	/**
	 * Whether a list contains a value, ignoring case.
	 *
	 * @param string       $needle   Value to find.
	 * @param list<string> $haystack Values to search.
	 * @return bool
	 */
	private function contains( string $needle, array $haystack ): bool {
		foreach ( $haystack as $value ) {
			if ( strcasecmp( $needle, $value ) === 0 ) {
				return true;
			}
		}

		return false;
	}
}
