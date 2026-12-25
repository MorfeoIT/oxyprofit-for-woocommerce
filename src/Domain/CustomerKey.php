<?php
/**
 * Who bought, without saying who.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * The identity a customer report groups on.
 *
 * A registered customer is their user id. A guest has no id at all — WooCommerce
 * files every guest order under customer 0 — so grouping on the user id would
 * merge every guest in the store into one enormous customer whose "lifetime
 * profit" means nothing.
 *
 * Guests are therefore grouped by a **hash of the billing email**, never by the
 * email itself: the plugin needs to know that two orders came from the same
 * person, and never needs to know who that person is. The hash is keyed with a
 * salt that belongs to the site, so the same address on two different stores
 * does not produce the same key.
 *
 * See docs/security.md section 6 and docs/profit-formulas.md section 14.
 */
final class CustomerKey {

	/**
	 * Prefix for a registered customer.
	 */
	public const USER = 'u';

	/**
	 * Prefix for a guest.
	 */
	public const GUEST = 'g';

	/**
	 * Prefix for a customer whose identity has been erased on request.
	 */
	public const ERASED = 'x';

	/**
	 * Longest a key can be: prefix, colon, and a sha256 in hex.
	 */
	public const MAX_LENGTH = 66;

	/**
	 * Build from the stored string.
	 *
	 * @param string $value Key as stored.
	 */
	private function __construct( public readonly string $value ) {
	}

	/**
	 * The key of a registered customer.
	 *
	 * @param int $user_id WordPress user id.
	 * @return self
	 */
	public static function for_user( int $user_id ): self {
		return new self( self::USER . ':' . max( 0, $user_id ) );
	}

	/**
	 * The key of a guest, from the address they typed.
	 *
	 * Case and surrounding space are removed first: `Anna@Example.com ` and
	 * `anna@example.com` are one person placing two orders, and a report that
	 * says otherwise is worse than no report.
	 *
	 * @param string $email Billing email.
	 * @param string $salt  Site-owned salt.
	 * @return self|null Null when there is no address to group on.
	 */
	public static function for_guest( string $email, string $salt ): ?self {
		$normalised = strtolower( trim( $email ) );

		if ( '' === $normalised || '' === $salt ) {
			return null;
		}

		return new self( self::GUEST . ':' . hash_hmac( 'sha256', $normalised, $salt ) );
	}

	/**
	 * The key an order gets when nothing identifies its buyer.
	 *
	 * Each such order is its own customer. That is the conservative reading:
	 * merging them would invent a repeat buyer who never existed, while keeping
	 * them apart only understates loyalty.
	 *
	 * @param int $order_id Order id.
	 * @return self
	 */
	public static function for_anonymous_order( int $order_id ): self {
		return new self( self::GUEST . ':order-' . max( 0, $order_id ) );
	}

	/**
	 * The key that replaces a guest's when their data is erased.
	 *
	 * The figures survive — they are financial records — but they stop pointing
	 * at a person. Erasure is not deletion of the accounts.
	 *
	 * @param string $previous Key being replaced.
	 * @return self
	 */
	public static function erased( string $previous ): self {
		return new self( self::ERASED . ':' . substr( hash( 'sha256', $previous ), 0, 32 ) );
	}

	/**
	 * Read a stored key back, or null when it is not one.
	 *
	 * @param string $value Stored value.
	 * @return self|null
	 */
	public static function parse( string $value ): ?self {
		if ( 1 !== preg_match( '/^(u:\d+|g:[0-9a-f]{64}|g:order-\d+|x:[0-9a-f]{32})$/', $value ) ) {
			return null;
		}

		return new self( $value );
	}

	/**
	 * Whether this is a registered customer.
	 *
	 * @return bool
	 */
	public function is_user(): bool {
		return str_starts_with( $this->value, self::USER . ':' );
	}

	/**
	 * Whether this is a guest.
	 *
	 * @return bool
	 */
	public function is_guest(): bool {
		return str_starts_with( $this->value, self::GUEST . ':' );
	}

	/**
	 * Whether this identity has been erased.
	 *
	 * @return bool
	 */
	public function is_erased(): bool {
		return str_starts_with( $this->value, self::ERASED . ':' );
	}

	/**
	 * The user id behind a registered key, or 0.
	 *
	 * @return int
	 */
	public function user_id(): int {
		return $this->is_user() ? (int) substr( $this->value, 2 ) : 0;
	}

	/**
	 * Value equality.
	 *
	 * @param self $other Comparand.
	 * @return bool
	 */
	public function equals( self $other ): bool {
		return $this->value === $other->value;
	}
}
