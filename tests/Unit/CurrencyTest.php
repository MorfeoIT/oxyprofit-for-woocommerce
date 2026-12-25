<?php
/**
 * Currency metadata tests.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use InvalidArgumentException;
use Oxysoft\OxyProfit\Domain\Currency;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass( Currency::class )]
final class CurrencyTest extends TestCase {

	/**
	 * @param string $code     Currency code.
	 * @param int    $expected Expected exponent.
	 */
	#[DataProvider( 'exponents' )]
	public function test_it_knows_currency_exponents( string $code, int $expected ): void {
		$this->assertSame( $expected, Currency::exponent( $code ) );
	}

	/**
	 * @return array<string, array{string, int}>
	 */
	public static function exponents(): array {
		return array(
			'EUR' => array( 'EUR', 2 ),
			'USD' => array( 'USD', 2 ),
			'GBP' => array( 'GBP', 2 ),
			'JPY' => array( 'JPY', 0 ),
			'KRW' => array( 'KRW', 0 ),
			'BHD' => array( 'BHD', 3 ),
			'TND' => array( 'TND', 3 ),
			'lower case input'          => array( 'jpy', 0 ),
			'unknown falls back to two' => array( 'ZZZ', 2 ),
		);
	}

	public function test_subunits_follow_the_exponent(): void {
		$this->assertSame( 100, Currency::subunits( 'EUR' ) );
		$this->assertSame( 1, Currency::subunits( 'JPY' ) );
		$this->assertSame( 1000, Currency::subunits( 'KWD' ) );
	}

	public function test_it_rejects_a_malformed_code(): void {
		$this->expectException( InvalidArgumentException::class );

		Currency::normalise( 'EURO' );
	}
}
