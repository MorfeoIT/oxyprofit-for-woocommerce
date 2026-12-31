<?php
/**
 * Monetary value object.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The domain is framework-free: esc_html() does not exist here. These messages are for developers, and the one place that shows one to a user, the cost import report, escapes it on output.

/**
 * An amount of money, held as a signed integer number of minor units.
 *
 * No float ever enters or leaves this class. Every rounding decision goes
 * through {@see self::divide_round_half_up()}, which rounds half away from
 * zero, so results are identical on every platform and reproducible across
 * releases.
 *
 * See docs/profit-formulas.md section 1.
 */
final class Money {

	/**
	 * Amount in minor units. Signed: negative means a cost or an outflow.
	 *
	 * @var int
	 */
	private readonly int $minor;

	/**
	 * ISO 4217 currency code, upper case.
	 *
	 * @var string
	 */
	private readonly string $currency;

	/**
	 * Use the named constructors instead.
	 *
	 * @param int    $minor    Amount in minor units.
	 * @param string $currency ISO 4217 code.
	 */
	private function __construct( int $minor, string $currency ) {
		$this->minor    = $minor;
		$this->currency = Currency::normalise( $currency );
	}

	/**
	 * Build from a minor-unit integer.
	 *
	 * @param int    $minor    Amount in minor units.
	 * @param string $currency ISO 4217 code.
	 * @return self
	 */
	public static function from_minor( int $minor, string $currency ): self {
		return new self( $minor, $currency );
	}

	/**
	 * Zero in the given currency.
	 *
	 * @param string $currency ISO 4217 code.
	 * @return self
	 */
	public static function zero( string $currency ): self {
		return new self( 0, $currency );
	}

	/**
	 * Build from a decimal string such as "10.25" or "-1 234,50".
	 *
	 * Accepts an optional sign, thousands separators (space, thin space, comma
	 * or dot when unambiguous) and either separator as the decimal mark. Digits
	 * beyond the currency's precision are rounded half up rather than truncated.
	 *
	 * @param string $amount   Human or machine written amount.
	 * @param string $currency ISO 4217 code.
	 * @return self
	 * @throws InvalidArgumentException When the string is not a number.
	 */
	public static function from_decimal_string( string $amount, string $currency ): self {
		$currency = Currency::normalise( $currency );
		$exponent = Currency::exponent( $currency );

		$normalised = self::normalise_numeric_string( $amount );

		$pattern = '/^(?<sign>[+-]?)(?<int>\d+)(?:\.(?<frac>\d+))?$/';

		if ( 1 !== preg_match( $pattern, $normalised, $matches ) ) {
			throw new InvalidArgumentException(
				sprintf( 'Not a valid monetary amount: "%s".', $amount )
			);
		}

		$sign     = '-' === $matches['sign'] ? -1 : 1;
		$integer  = $matches['int'];
		$fraction = $matches['frac'] ?? '';

		// Keep one extra digit so the discarded remainder can be rounded, not dropped.
		$padded = str_pad( $fraction, $exponent + 1, '0' );
		$kept   = substr( $padded, 0, $exponent );
		$next   = (int) substr( $padded, $exponent, 1 );

		$minor = (int) ( $integer . $kept );

		// Half away from zero: the sign is applied afterwards, so >= 5 rounds up.
		if ( $next >= 5 ) {
			++$minor;
		}

		return new self( $sign * $minor, $currency );
	}

	/**
	 * Strip formatting and settle on "." as the decimal mark.
	 *
	 * @param string $amount Raw input.
	 * @return string
	 */
	private static function normalise_numeric_string( string $amount ): string {
		$value = trim( $amount );

		// Remove spaces of every kind, including non-breaking and thin spaces.
		$value = preg_replace( '/[\s\x{00A0}\x{202F}]/u', '', $value ) ?? '';

		$last_comma = strrpos( $value, ',' );
		$last_dot   = strrpos( $value, '.' );

		if ( false !== $last_comma && false !== $last_dot ) {
			// Both present: the rightmost one is the decimal mark.
			if ( $last_comma > $last_dot ) {
				$value = str_replace( '.', '', $value );
				$value = str_replace( ',', '.', $value );
			} else {
				$value = str_replace( ',', '', $value );
			}
		} elseif ( false !== $last_comma ) {
			// Only commas. Several of them means thousands separators.
			if ( substr_count( $value, ',' ) > 1 ) {
				$value = str_replace( ',', '', $value );
			} else {
				$value = str_replace( ',', '.', $value );
			}
		} elseif ( false !== $last_dot && substr_count( $value, '.' ) > 1 ) {
			$value = str_replace( '.', '', $value );
		}

		return $value;
	}

	/**
	 * Amount in minor units.
	 *
	 * @return int
	 */
	public function minor(): int {
		return $this->minor;
	}

	/**
	 * ISO 4217 currency code.
	 *
	 * @return string
	 */
	public function currency(): string {
		return $this->currency;
	}

	/**
	 * Decimal representation, for display and for export.
	 *
	 * Returns a plain string such as "-1234.50"; formatting for a locale is the
	 * presentation layer's job.
	 *
	 * @return string
	 */
	public function to_decimal_string(): string {
		$exponent = Currency::exponent( $this->currency );

		if ( 0 === $exponent ) {
			return (string) $this->minor;
		}

		$sign     = $this->minor < 0 ? '-' : '';
		$absolute = (string) abs( $this->minor );
		$absolute = str_pad( $absolute, $exponent + 1, '0', STR_PAD_LEFT );

		return $sign . substr( $absolute, 0, -$exponent ) . '.' . substr( $absolute, -$exponent );
	}

	/**
	 * Add another amount of the same currency.
	 *
	 * @param self $other Addend.
	 * @return self
	 */
	public function add( self $other ): self {
		$this->assert_same_currency( $other );

		return new self( $this->minor + $other->minor, $this->currency );
	}

	/**
	 * Subtract another amount of the same currency.
	 *
	 * @param self $other Subtrahend.
	 * @return self
	 */
	public function subtract( self $other ): self {
		$this->assert_same_currency( $other );

		return new self( $this->minor - $other->minor, $this->currency );
	}

	/**
	 * Flip the sign.
	 *
	 * @return self
	 */
	public function negate(): self {
		return new self( -$this->minor, $this->currency );
	}

	/**
	 * Absolute value.
	 *
	 * @return self
	 */
	public function absolute(): self {
		return new self( abs( $this->minor ), $this->currency );
	}

	/**
	 * Multiply by a whole number of units.
	 *
	 * @param int $factor Multiplier.
	 * @return self
	 */
	public function multiply( int $factor ): self {
		return new self( $this->minor * $factor, $this->currency );
	}

	/**
	 * Multiply by a possibly fractional quantity expressed in ten-thousandths.
	 *
	 * Quantities reach us as DECIMAL(14,4), so 1.5 arrives as 15000. Keeping the
	 * scaling explicit avoids a float multiplication.
	 *
	 * @param int $quantity_scaled Quantity multiplied by 10000.
	 * @return self
	 */
	public function multiply_by_scaled_quantity( int $quantity_scaled ): self {
		return new self(
			self::divide_round_half_up( $this->minor * $quantity_scaled, 10000 ),
			$this->currency
		);
	}

	/**
	 * A percentage of this amount, expressed in basis points.
	 *
	 * 1.5% is 150 basis points. Rounding happens once, here.
	 *
	 * @param int $basis_points Hundredths of a percent.
	 * @return self
	 */
	public function percentage( int $basis_points ): self {
		return new self(
			self::divide_round_half_up( $this->minor * $basis_points, 10000 ),
			$this->currency
		);
	}

	/**
	 * Convert to another currency at a given rate.
	 *
	 * The rate is passed scaled by 10^12, matching DECIMAL(24,12) in the ledger,
	 * so the caller never hands us a float. The exponent difference between the
	 * two currencies is applied in the same single rounding step.
	 *
	 * @param string $target_currency ISO 4217 code to convert into.
	 * @param int    $rate_scaled     Exchange rate multiplied by 10^12.
	 * @return self
	 */
	public function convert_to( string $target_currency, int $rate_scaled ): self {
		$target_currency = Currency::normalise( $target_currency );

		$exponent_delta = Currency::exponent( $target_currency ) - Currency::exponent( $this->currency );

		$numerator   = $this->minor * $rate_scaled;
		$denominator = 1000000000000;

		if ( $exponent_delta > 0 ) {
			$numerator *= 10 ** $exponent_delta;
		} elseif ( $exponent_delta < 0 ) {
			$denominator *= 10 ** -$exponent_delta;
		}

		return new self(
			self::divide_round_half_up( $numerator, $denominator ),
			$target_currency
		);
	}

	/**
	 * Whether the amount is exactly zero.
	 *
	 * @return bool
	 */
	public function is_zero(): bool {
		return 0 === $this->minor;
	}

	/**
	 * Whether the amount is below zero.
	 *
	 * @return bool
	 */
	public function is_negative(): bool {
		return $this->minor < 0;
	}

	/**
	 * Value equality, currency included.
	 *
	 * @param self $other Comparand.
	 * @return bool
	 */
	public function equals( self $other ): bool {
		return $this->minor === $other->minor && $this->currency === $other->currency;
	}

	/**
	 * Sum a list of amounts.
	 *
	 * @param string $currency   ISO 4217 code, needed for the empty case.
	 * @param self   ...$amounts Amounts to add.
	 * @return self
	 */
	public static function sum( string $currency, self ...$amounts ): self {
		$total = self::zero( $currency );

		foreach ( $amounts as $amount ) {
			$total = $total->add( $amount );
		}

		return $total;
	}

	/**
	 * Integer division rounding halves away from zero.
	 *
	 * This is the single rounding primitive of the whole plugin. Changing it
	 * changes every historical figure, so it is covered by its own tests and by
	 * the calculation version.
	 *
	 * @param int $numerator   Dividend.
	 * @param int $denominator Divisor, non-zero.
	 * @return int
	 * @throws InvalidArgumentException When the divisor is zero.
	 */
	public static function divide_round_half_up( int $numerator, int $denominator ): int {
		if ( 0 === $denominator ) {
			throw new InvalidArgumentException( 'Division by zero in monetary rounding.' );
		}

		$negative = ( $numerator < 0 ) !== ( $denominator < 0 );

		$abs_numerator   = abs( $numerator );
		$abs_denominator = abs( $denominator );

		$result = intdiv( 2 * $abs_numerator + $abs_denominator, 2 * $abs_denominator );

		return $negative ? -$result : $result;
	}

	/**
	 * Guard against arithmetic between different currencies.
	 *
	 * @param self $other Other operand.
	 * @return void
	 * @throws InvalidArgumentException When the currencies differ.
	 */
	private function assert_same_currency( self $other ): void {
		if ( $this->currency !== $other->currency ) {
			throw new InvalidArgumentException(
				sprintf(
					'Cannot combine %s and %s without an explicit conversion.',
					$this->currency,
					$other->currency
				)
			);
		}
	}
}
