<?php
/**
 * The site's own salt for customer hashes.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Support;

/**
 * One secret, made once, that keys every guest hash on this site.
 *
 * It cannot be WordPress's own salts: those are rotated, and a rotated salt
 * would silently turn every returning guest into a new customer — the history
 * would not break loudly, it would just quietly stop being true. So the value is
 * made once, stored, and left alone.
 *
 * It is site-owned rather than universal so that two shops holding the same
 * customer cannot discover the fact by comparing hashes.
 *
 * See docs/security.md section 6.
 */
final class CustomerSalt {

	/**
	 * Option holding the salt.
	 */
	public const OPTION = 'oxyprofit_customer_salt';

	/**
	 * The salt, made on first use.
	 *
	 * @return string
	 */
	public static function get(): string {
		$salt = (string) get_option( self::OPTION, '' );

		if ( '' !== $salt ) {
			return $salt;
		}

		$salt = wp_generate_password( 64, true, true );

		// Autoloaded: it is read while calculating an order, which is the one
		// path that must not pay for an extra query.
		add_option( self::OPTION, $salt, '', true );

		// Re-read rather than trusting the value just generated: if two requests
		// raced, the loser must use the winner's salt, not its own.
		return (string) get_option( self::OPTION, $salt );
	}
}
