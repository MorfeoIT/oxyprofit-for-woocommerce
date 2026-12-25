<?php
/**
 * What an edition grants.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Support\Feature;
use Oxysoft\OxyProfit\Support\FreeLicense;
use Oxysoft\OxyProfit\Support\LicenseProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( FreeLicense::class )]
#[CoversClass( Feature::class )]
final class FeatureGateTest extends TestCase {

	public function test_the_free_edition_grants_the_reports_and_the_costs(): void {
		$free = new FreeLicense();

		$this->assertTrue( $free->grants( Feature::CORE_REPORTS ) );
		$this->assertTrue( $free->grants( Feature::COST_MANAGEMENT ) );
	}

	public function test_and_denies_what_is_paid_for(): void {
		$free = new FreeLicense();

		$this->assertFalse( $free->grants( Feature::PRICE_SIMULATOR ) );
		$this->assertFalse( $free->grants( Feature::CUSTOMER_ANALYSIS ) );
		$this->assertFalse( $free->grants( Feature::DIMENSION_REPORTS ) );
		$this->assertFalse( $free->grants( Feature::ADVANCED_INSIGHT ) );
	}

	public function test_every_feature_is_decided_one_way_or_the_other(): void {
		// A feature nobody thought about would otherwise be silently denied on
		// every edition, which is how a paid screen goes missing after a release.
		$free   = new FreeLicense();
		$listed = Feature::free();

		foreach ( Feature::cases() as $feature ) {
			$this->assertSame(
				in_array( $feature, $listed, true ),
				$free->grants( $feature ),
				$feature->value
			);
		}
	}

	public function test_the_free_list_holds_no_paid_feature_by_accident(): void {
		$this->assertSame(
			array( Feature::CORE_REPORTS, Feature::COST_MANAGEMENT ),
			Feature::free()
		);
	}

	public function test_the_edition_says_what_it_is(): void {
		$this->assertSame( 'free', ( new FreeLicense() )->edition() );
	}

	public function test_a_provider_is_all_it_takes_to_grant_more(): void {
		// What the Pro plugin will do: no key format, no expiry rule and no
		// network call anywhere in this codebase.
		$pro = new class() implements LicenseProvider {

			/**
			 * Everything, for the duration of this test.
			 *
			 * @param Feature $feature Feature being asked about.
			 * @return bool
			 */
			public function grants( Feature $feature ): bool {
				unset( $feature );

				return true;
			}

			/**
			 * The name of this edition.
			 *
			 * @return string
			 */
			public function edition(): string {
				return 'pro';
			}
		};

		$this->assertTrue( $pro->grants( Feature::PRICE_SIMULATOR ) );
		$this->assertSame( 'pro', $pro->edition() );
	}
}
