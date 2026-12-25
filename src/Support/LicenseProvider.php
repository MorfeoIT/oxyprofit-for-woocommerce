<?php
/**
 * What an edition is allowed to do.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Support;

/**
 * The one thing the free plugin needs to know about licensing.
 *
 * Deliberately this small. The free plugin ships the whole engine and must never
 * contain a licence server, a key format or an expiry rule: it asks a provider
 * whether a feature is granted, and the default provider answers from a list
 * with no network call and no stored state.
 *
 * The Pro plugin replaces the provider through the `oxyprofit_license_provider`
 * filter, satisfying it from the family's shared licence layer. Nothing else in
 * this codebase knows how a licence works.
 */
interface LicenseProvider {

	/**
	 * Whether this installation has a feature.
	 *
	 * Must not perform a network request. Whatever the answer depends on has to
	 * be resolved before it is asked — a screen that renders at the speed of a
	 * remote server is a screen nobody keeps.
	 *
	 * @param Feature $feature Feature being asked about.
	 * @return bool
	 */
	public function grants( Feature $feature ): bool;

	/**
	 * A name for the edition, for the health screen and support requests.
	 *
	 * @return string
	 */
	public function edition(): string;
}
