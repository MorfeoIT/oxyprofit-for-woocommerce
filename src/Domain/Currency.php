<?php
/**
 * ISO 4217 currency metadata.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The domain is framework-free: esc_html() does not exist here. These messages are for developers, and the one place that shows one to a user, the cost import report, escapes it on output.

/**
 * Knows how many minor units make one unit of a currency.
 *
 * This is deliberately independent of `wc_get_price_decimals()`: that setting
 * controls *display*, and a store may show zero decimals while transacting in
 * cents. Storage precision must follow the currency, not the theme.
 *
 * See docs/profit-formulas.md section 1.1.
 */
final class Currency {

	/**
	 * Currencies with no minor unit.
	 *
	 * @var array<string, true>
	 */
	private const EXPONENT_0 = array(
		'BIF' => true,
		'CLP' => true,
		'DJF' => true,
		'GNF' => true,
		'ISK' => true,
		'JPY' => true,
		'KMF' => true,
		'KRW' => true,
		'PYG' => true,
		'RWF' => true,
		'UGX' => true,
		'UYI' => true,
		'VND' => true,
		'VUV' => true,
		'XAF' => true,
		'XOF' => true,
		'XPF' => true,
	);

	/**
	 * Currencies with three decimal digits.
	 *
	 * @var array<string, true>
	 */
	private const EXPONENT_3 = array(
		'BHD' => true,
		'IQD' => true,
		'JOD' => true,
		'KWD' => true,
		'LYD' => true,
		'OMR' => true,
		'TND' => true,
	);

	/**
	 * Number of decimal digits used by a currency.
	 *
	 * Unknown codes fall back to 2, which is correct for the large majority of
	 * currencies and never loses precision for the ones that use fewer digits.
	 *
	 * @param string $code ISO 4217 alphabetic code.
	 * @return int
	 */
	public static function exponent( string $code ): int {
		$code = self::normalise( $code );

		if ( isset( self::EXPONENT_0[ $code ] ) ) {
			return 0;
		}

		if ( isset( self::EXPONENT_3[ $code ] ) ) {
			return 3;
		}

		return 2;
	}

	/**
	 * Number of minor units in one major unit.
	 *
	 * @param string $code ISO 4217 alphabetic code.
	 * @return int
	 */
	public static function subunits( string $code ): int {
		return 10 ** self::exponent( $code );
	}

	/**
	 * Validate and upper-case a currency code.
	 *
	 * @param string $code Candidate code.
	 * @return string
	 * @throws InvalidArgumentException When the code is not three letters.
	 */
	public static function normalise( string $code ): string {
		$code = strtoupper( trim( $code ) );

		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $code ) ) {
			throw new InvalidArgumentException(
				sprintf( 'Invalid currency code: "%s".', $code )
			);
		}

		return $code;
	}
}
