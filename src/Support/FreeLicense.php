<?php
/**
 * The edition the free plugin is on its own.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Support;

/**
 * Grants the free features and denies the rest, from a list.
 *
 * No option, no transient, no request, nothing to expire. An installation with
 * no Pro plugin behaves identically on its first day and its thousandth, and
 * works with the network unplugged.
 */
final class FreeLicense implements LicenseProvider {

	/**
	 * Whether this installation has a feature.
	 *
	 * @param Feature $feature Feature being asked about.
	 * @return bool
	 */
	public function grants( Feature $feature ): bool {
		return in_array( $feature, Feature::free(), true );
	}

	/**
	 * A name for the edition.
	 *
	 * @return string
	 */
	public function edition(): string {
		return 'free';
	}
}
