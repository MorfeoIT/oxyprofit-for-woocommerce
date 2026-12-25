<?php
/**
 * Money value object tests.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use InvalidArgumentException;
use Oxysoft\OxyProfit\Domain\Money;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass( Money::class )]
final class MoneyTest extends TestCase {

	public function test_it_keeps_minor_units_exactly(): void {
		$money = Money::from_minor( 1025, 'EUR' );

		$this->assertSame( 1025, $money->minor() );
		$this->assertSame( 'EUR', $money->currency() );
		$this->assertSame( '10.25', $money->to_decimal_string() );
	}

	/**
	 * @param string $input    Amount as written by a human or a CSV.
	 * @param string $currency ISO 4217 code.
	 * @param int    $expected Expected minor units.
	 */
	#[DataProvider( 'decimal_strings' )]
	public function test_it_parses_decimal_strings( string $input, string $currency, int $expected ): void {
		$this->assertSame( $expected, Money::from_decimal_string( $input, $currency )->minor() );
	}

	/**
	 * @return array<string, array{string, string, int}>
	 */
	public static function decimal_strings(): array {
		return array(
			'plain'                   => array( '10.25', 'EUR', 1025 ),
			'integer'                 => array( '10', 'EUR', 1000 ),
			'negative'                => array( '-3.50', 'EUR', -350 ),
			'explicit plus'           => array( '+3.50', 'EUR', 350 ),
			'italian decimal comma'   => array( '1.234,50', 'EUR', 123450 ),
			'english thousands'       => array( '1,234.50', 'EUR', 123450 ),
			'space thousands'         => array( '1 234,50', 'EUR', 123450 ),
			'single comma decimal'    => array( '38,22', 'EUR', 3822 ),
			'zero decimal currency'   => array( '1025', 'JPY', 1025 ),
			'three decimal currency'  => array( '10.250', 'BHD', 10250 ),
			'extra digits round up'   => array( '10.255', 'EUR', 1026 ),
			'extra digits round down' => array( '10.254', 'EUR', 1025 ),
			'half rounds away'        => array( '0.005', 'EUR', 1 ),
			'negative half away'      => array( '-0.005', 'EUR', -1 ),
		);
	}

	public function test_it_rejects_a_non_numeric_amount(): void {
		$this->expectException( InvalidArgumentException::class );

		Money::from_decimal_string( 'about ten euros', 'EUR' );
	}

	public function test_it_refuses_arithmetic_across_currencies(): void {
		$this->expectException( InvalidArgumentException::class );

		Money::from_minor( 100, 'EUR' )->add( Money::from_minor( 100, 'USD' ) );
	}

	/**
	 * The single rounding primitive of the plugin: half away from zero.
	 *
	 * @param int $numerator   Dividend.
	 * @param int $denominator Divisor.
	 * @param int $expected    Expected quotient.
	 */
	#[DataProvider( 'rounding_cases' )]
	public function test_it_rounds_half_away_from_zero( int $numerator, int $denominator, int $expected ): void {
		$this->assertSame( $expected, Money::divide_round_half_up( $numerator, $denominator ) );
	}

	/**
	 * @return array<string, array{int, int, int}>
	 */
	public static function rounding_cases(): array {
		return array(
			'exact'                 => array( 100, 10, 10 ),
			'below half'            => array( 104, 10, 10 ),
			'exactly half up'       => array( 105, 10, 11 ),
			'above half'            => array( 106, 10, 11 ),
			'negative below half'   => array( -104, 10, -10 ),
			'negative exactly half' => array( -105, 10, -11 ),
			'negative above half'   => array( -106, 10, -11 ),
			'negative divisor'      => array( 105, -10, -11 ),
		);
	}

	public function test_it_refuses_division_by_zero(): void {
		$this->expectException( InvalidArgumentException::class );

		Money::divide_round_half_up( 100, 0 );
	}

	/**
	 * Percentage fees are the most common source of off-by-one cent bugs.
	 * These are the exact figures from docs/test-plan.md.
	 *
	 * @param int $base_minor   Fee base in minor units.
	 * @param int $basis_points Rate in basis points.
	 * @param int $expected     Expected fee in minor units.
	 */
	#[DataProvider( 'percentage_cases' )]
	public function test_it_computes_percentages_from_the_test_plan( int $base_minor, int $basis_points, int $expected ): void {
		$this->assertSame(
			$expected,
			Money::from_minor( $base_minor, 'EUR' )->percentage( $basis_points )->minor()
		);
	}

	/**
	 * @return array<string, array{int, int, int}>
	 */
	public static function percentage_cases(): array {
		return array(
			// S03: 80.00 at 2.9% = 2.32 exactly.
			'S03 2.9 percent of 80.00'   => array( 8000, 290, 232 ),
			// S05: 59.90 at 3.4% = 2.0366 -> 2.04.
			'S05 3.4 percent of 59.90'   => array( 5990, 340, 204 ),
			// S11: 105.00 at 1.5% = 1.575 -> 1.58, the exact-half case.
			'S11 1.5 percent of 105.00'  => array( 10500, 150, 158 ),
			// SIM01 verification: 39.36 at 2.9% = 1.14144 -> 1.14.
			'SIM01 2.9 percent of 39.36' => array( 3936, 290, 114 ),
			// SIM02: the naive break-even price still carries a fee.
			'SIM02 2.9 percent of 38.22' => array( 3822, 290, 111 ),
			'zero rate'                  => array( 5990, 0, 0 ),
			'negative base'              => array( -5990, 340, -204 ),
		);
	}

	public function test_it_multiplies_by_a_fractional_quantity(): void {
		// 1.5 units of 10.33 = 15.495 -> 15.50.
		$this->assertSame(
			1550,
			Money::from_minor( 1033, 'EUR' )->multiply_by_scaled_quantity( 15000 )->minor()
		);
	}

	public function test_it_converts_currency_with_a_scaled_rate(): void {
		// S23: 120.00 USD at 0.92 = 110.40 EUR.
		$converted = Money::from_minor( 12000, 'USD' )->convert_to( 'EUR', 920000000000 );

		$this->assertSame( 11040, $converted->minor() );
		$this->assertSame( 'EUR', $converted->currency() );
	}

	public function test_it_converts_between_different_exponents(): void {
		// 10.00 EUR at 160.00 JPY per EUR = 1600 JPY, not 160000.
		$converted = Money::from_minor( 1000, 'EUR' )->convert_to( 'JPY', 160000000000000 );

		$this->assertSame( 1600, $converted->minor() );
	}

	public function test_sum_of_an_empty_list_is_zero(): void {
		$this->assertTrue( Money::sum( 'EUR' )->is_zero() );
	}

	public function test_it_renders_negative_amounts_below_one_unit(): void {
		$this->assertSame( '-0.05', Money::from_minor( -5, 'EUR' )->to_decimal_string() );
	}
}
