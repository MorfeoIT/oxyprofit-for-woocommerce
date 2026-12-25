<?php
/**
 * Answering an erasure request.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Integration;

use Oxysoft\OxyProfit\Domain\CustomerKey;
use Oxysoft\OxyProfit\Persistence\CustomerRepository;
use Oxysoft\OxyProfit\Support\CustomerSalt;

/**
 * Registers with WordPress's own erasure tool.
 *
 * What is erased is the **link to a person**, not the money. The figures a shop
 * has earned are its financial records: WooCommerce keeps the orders, and a
 * profit table that deleted its rows would stop adding up to the orders that
 * produced them — every invariant in this plugin would break, quietly, for one
 * customer at a time.
 *
 * So the customer key is replaced with an anonymous one. Afterwards nothing in
 * this plugin's tables can be traced back to the address that was erased, and
 * the totals are unchanged.
 *
 * See docs/security.md section 6.
 */
final class PrivacyEraser {

	/**
	 * Take the repository that holds the link.
	 *
	 * @param CustomerRepository $customers Per-customer roll-up.
	 */
	public function __construct( private readonly CustomerRepository $customers ) {
	}

	/**
	 * Register with the privacy tools.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
	}

	/**
	 * Add this plugin to the list of erasers.
	 *
	 * @param array<string, array<string, mixed>> $erasers Registered erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_eraser( $erasers ): array {
		$erasers = is_array( $erasers ) ? $erasers : array();

		$erasers['oxyprofit'] = array(
			'eraser_friendly_name' => __( 'OxyProfit customer figures', 'oxyprofit-for-woocommerce' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Unlink one address from its figures.
	 *
	 * @param string $email Address being erased.
	 * @param int    $page  Page of the erasure run, unused: there is one row to change.
	 * @return array<string, mixed>
	 */
	public function erase( $email, $page = 1 ): array {
		unset( $page );

		$messages = array();
		$removed  = false;

		$user = get_user_by( 'email', (string) $email );

		$keys = array();

		if ( $user instanceof \WP_User ) {
			$keys[] = CustomerKey::for_user( (int) $user->ID )->value;
		}

		$guest = CustomerKey::for_guest( (string) $email, CustomerSalt::get() );

		if ( null !== $guest ) {
			$keys[] = $guest->value;
		}

		foreach ( $keys as $key ) {
			if ( $this->customers->erase( $key ) > 0 ) {
				$removed = true;
			}
		}

		if ( $removed ) {
			$messages[] = __(
				'Profit figures for this customer were kept as financial records, but they are no longer linked to this person.',
				'oxyprofit-for-woocommerce'
			);
		}

		return array(
			'items_removed'  => false,
			'items_retained' => $removed,
			'messages'       => $messages,
			'done'           => true,
		);
	}
}
