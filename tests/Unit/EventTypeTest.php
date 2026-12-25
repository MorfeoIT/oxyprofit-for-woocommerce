<?php
/**
 * Event type tests: the sign belongs to the type, not to the caller.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\Money;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( EventType::class )]
final class EventTypeTest extends TestCase {

	public function test_revenue_types_are_positive(): void {
		$this->assertSame( 1, EventType::SALE->sign() );
		$this->assertSame( 1, EventType::SHIPPING_REVENUE->sign() );
		$this->assertSame( 1, EventType::COGS_RECOVERY->sign() );
	}

	public function test_cost_types_are_negative(): void {
		foreach (
			array(
				EventType::COGS,
				EventType::DISCOUNT,
				EventType::PACKAGING,
				EventType::FULFILLMENT,
				EventType::SHIPPING_COST,
				EventType::GATEWAY_FEE,
				EventType::MARKETPLACE_FEE,
				EventType::AFFILIATE_FEE,
				EventType::ADVERTISING_COST,
				EventType::REFUND,
				EventType::RETURN_COST,
				EventType::REPLACEMENT_COST,
				EventType::CHARGEBACK,
				EventType::OTHER_COST,
			) as $type
		) {
			$this->assertSame( -1, $type->sign(), $type->value . ' must reduce profit' );
		}
	}

	public function test_a_cost_booked_with_a_positive_magnitude_still_reduces_profit(): void {
		$signed = EventType::COGS->signed( Money::from_minor( 4500, 'EUR' ) );

		$this->assertSame( -4500, $signed->minor() );
	}

	public function test_a_cost_booked_with_a_negative_magnitude_is_not_flipped_twice(): void {
		$signed = EventType::COGS->signed( Money::from_minor( -4500, 'EUR' ) );

		$this->assertSame( -4500, $signed->minor() );
	}

	public function test_manual_adjustments_keep_the_sign_they_were_given(): void {
		$this->assertSame( 0, EventType::MANUAL_ADJUSTMENT->sign() );
		$this->assertSame(
			-250,
			EventType::MANUAL_ADJUSTMENT->signed( Money::from_minor( -250, 'EUR' ) )->minor()
		);
		$this->assertSame(
			250,
			EventType::MANUAL_ADJUSTMENT->signed( Money::from_minor( 250, 'EUR' ) )->minor()
		);
	}

	public function test_every_case_declares_a_sign(): void {
		foreach ( EventType::cases() as $type ) {
			$this->assertContains( $type->sign(), array( -1, 0, 1 ) );
		}
	}
}
