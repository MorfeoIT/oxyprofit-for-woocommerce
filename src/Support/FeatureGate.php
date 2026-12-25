<?php
/**
 * Which parts of the product this installation has.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Support;

/**
 * The one place that decides whether a feature is available.
 *
 * Two questions, always in this order and never merged: **does this installation
 * have the feature**, and **may this person use it**. A licence must never widen
 * what someone is allowed to see — a shop manager who was not trusted with costs
 * does not become trusted because the shop upgraded.
 *
 * Nothing here touches a calculation. The engine records everything on every
 * edition, so a licence that lapses hides screens and never changes a figure.
 */
final class FeatureGate {

	/**
	 * The provider answering for this installation.
	 *
	 * @var LicenseProvider|null
	 */
	private static ?LicenseProvider $provider = null;

	/**
	 * Whether this installation has a feature.
	 *
	 * @param Feature $feature Feature being asked about.
	 * @return bool
	 */
	public static function has( Feature $feature ): bool {
		return self::provider()->grants( $feature );
	}

	/**
	 * Whether this installation has the feature and this user may use it.
	 *
	 * @param Feature $feature    Feature being asked about.
	 * @param string  $capability Capability the user needs.
	 * @return bool
	 */
	public static function allows( Feature $feature, string $capability ): bool {
		return self::has( $feature ) && current_user_can( $capability );
	}

	/**
	 * The name of the edition in use.
	 *
	 * @return string
	 */
	public static function edition(): string {
		return self::provider()->edition();
	}

	/**
	 * Replace the provider, for the Pro plugin and for tests.
	 *
	 * @param LicenseProvider|null $provider Provider to use, or null to reset.
	 * @return void
	 */
	public static function set_provider( ?LicenseProvider $provider ): void {
		self::$provider = $provider;
	}

	/**
	 * The provider, asked for once per request.
	 *
	 * @return LicenseProvider
	 */
	private static function provider(): LicenseProvider {
		if ( self::$provider instanceof LicenseProvider ) {
			return self::$provider;
		}

		$default = new FreeLicense();

		/**
		 * Filters the provider that answers what this installation may do.
		 *
		 * This is how the Pro plugin adds itself: it returns its own provider,
		 * backed by the family's shared licence layer. Anything that is not a
		 * provider is ignored rather than trusted, so a broken filter degrades to
		 * the free edition instead of to an error.
		 *
		 * @since 0.1.0
		 *
		 * @param LicenseProvider $provider The default, free provider.
		 */
		$filtered = apply_filters( 'oxyprofit_license_provider', $default );

		self::$provider = $filtered instanceof LicenseProvider ? $filtered : $default;

		return self::$provider;
	}
}
