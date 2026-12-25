<?php
/**
 * Grouping customers without storing who they are.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Domain\CustomerKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass( CustomerKey::class )]
final class CustomerKeyTest extends TestCase {

	private const SALT = 'a-site-owned-salt';

	public function test_a_registered_customer_is_their_user_id(): void {
		$key = CustomerKey::for_user( 42 );

		$this->assertSame( 'u:42', $key->value );
		$this->assertTrue( $key->is_user() );
		$this->assertFalse( $key->is_guest() );
		$this->assertSame( 42, $key->user_id() );
	}

	public function test_two_guest_orders_from_the_same_address_are_one_customer(): void {
		$first  = CustomerKey::for_guest( 'anna@example.com', self::SALT );
		$second = CustomerKey::for_guest( 'anna@example.com', self::SALT );

		$this->assertNotNull( $first );
		$this->assertNotNull( $second );
		$this->assertTrue( $first->equals( $second ) );
	}

	#[DataProvider( 'same_person' )]
	public function test_an_address_is_read_the_way_a_person_would( string $written ): void {
		$canonical = CustomerKey::for_guest( 'anna@example.com', self::SALT );
		$actual    = CustomerKey::for_guest( $written, self::SALT );

		$this->assertNotNull( $actual );
		$this->assertTrue( $canonical?->equals( $actual ), $written . ' is the same person' );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function same_person(): array {
		return array(
			'upper case'      => array( 'Anna@Example.com' ),
			'leading space'   => array( '  anna@example.com' ),
			'trailing space'  => array( "anna@example.com\n" ),
			'shouted'         => array( 'ANNA@EXAMPLE.COM' ),
		);
	}

	public function test_two_different_people_are_two_customers(): void {
		$anna = CustomerKey::for_guest( 'anna@example.com', self::SALT );
		$bob  = CustomerKey::for_guest( 'bob@example.com', self::SALT );

		$this->assertFalse( $anna?->equals( $bob ) );
	}

	public function test_the_key_never_contains_the_address(): void {
		$key = CustomerKey::for_guest( 'anna@example.com', self::SALT );

		$this->assertStringNotContainsString( 'anna', $key->value );
		$this->assertStringNotContainsString( 'example.com', $key->value );
		$this->assertStringNotContainsString( '@', $key->value );
	}

	public function test_the_same_address_on_two_stores_gives_two_keys(): void {
		// Without a site-owned salt, two shops could compare their customer lists
		// by comparing hashes.
		$here      = CustomerKey::for_guest( 'anna@example.com', self::SALT );
		$elsewhere = CustomerKey::for_guest( 'anna@example.com', 'another-site' );

		$this->assertFalse( $here?->equals( $elsewhere ) );
	}

	public function test_an_order_with_no_address_is_its_own_customer(): void {
		$one = CustomerKey::for_anonymous_order( 10 );
		$two = CustomerKey::for_anonymous_order( 11 );

		$this->assertFalse( $one->equals( $two ), 'merging them would invent a repeat buyer' );
		$this->assertTrue( $one->is_guest() );
	}

	public function test_there_is_no_guest_key_without_an_address_or_a_salt(): void {
		$this->assertNull( CustomerKey::for_guest( '', self::SALT ) );
		$this->assertNull( CustomerKey::for_guest( '   ', self::SALT ) );
		$this->assertNull( CustomerKey::for_guest( 'anna@example.com', '' ) );
	}

	public function test_a_key_fits_the_column_it_is_stored_in(): void {
		$key = CustomerKey::for_guest( 'a-very-long-address@a-very-long-domain.example', self::SALT );

		$this->assertLessThanOrEqual( CustomerKey::MAX_LENGTH, strlen( (string) $key?->value ) );
		$this->assertLessThanOrEqual( CustomerKey::MAX_LENGTH, strlen( CustomerKey::for_user( PHP_INT_MAX )->value ) );
	}

	public function test_an_erased_customer_keeps_their_figures_but_loses_their_identity(): void {
		$guest  = CustomerKey::for_guest( 'anna@example.com', self::SALT );
		$erased = CustomerKey::erased( (string) $guest?->value );

		$this->assertTrue( $erased->is_erased() );
		$this->assertFalse( $erased->is_guest() );
		$this->assertStringNotContainsString( (string) $guest?->value, $erased->value );
	}

	public function test_erasing_the_same_customer_twice_lands_on_the_same_key(): void {
		$guest = (string) CustomerKey::for_guest( 'anna@example.com', self::SALT )?->value;

		$this->assertSame( CustomerKey::erased( $guest )->value, CustomerKey::erased( $guest )->value );
	}

	#[DataProvider( 'stored_values' )]
	public function test_a_stored_key_is_read_back_only_when_it_is_one( string $value, bool $valid ): void {
		$this->assertSame( $valid, null !== CustomerKey::parse( $value ), $value );
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function stored_values(): array {
		return array(
			'a user'          => array( 'u:7', true ),
			'a guest'         => array( 'g:' . str_repeat( 'a', 64 ), true ),
			'an unnamed one'  => array( 'g:order-31', true ),
			'an erased one'   => array( 'x:' . str_repeat( 'b', 32 ), true ),
			'empty'           => array( '', false ),
			'an email'        => array( 'g:anna@example.com', false ),
			'a short hash'    => array( 'g:abc', false ),
			'sql'             => array( "u:1' OR '1'='1", false ),
			'unknown prefix'  => array( 'z:1', false ),
		);
	}
}
