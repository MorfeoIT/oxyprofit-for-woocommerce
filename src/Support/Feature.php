<?php
/**
 * The features an edition can grant.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Support;

/**
 * Every gated capability of the product, named once.
 *
 * These are **features**, not permissions: a capability answers "may this person
 * see it", a feature answers "does this installation have it". Both have to say
 * yes, and they are checked in that order — a Pro licence never grants sight of
 * costs to someone the shop did not trust with them.
 *
 * What is deliberately absent from this list is any calculation. No figure is
 * ever behind a licence check: a store whose licence lapses keeps every number
 * it had, correct and complete, and loses only the screens that interpret them.
 * A plugin that started reporting different profit because a payment failed
 * would deserve the review it got.
 *
 * The paid cases are names and nothing more: the screens behind them are not in
 * this plugin, they are in the add-on that grants them.
 *
 * See docs/architecture.md section 7.
 */
enum Feature: string {

	/**
	 * How much did I earn: the dashboard, the order screen, products and
	 * categories, the CSV export, the read API.
	 */
	case CORE_REPORTS = 'core_reports';

	/**
	 * Costs: the screen, the history, the bulk import.
	 */
	case COST_MANAGEMENT = 'cost_management';

	/**
	 * Comparative reports: payment methods, shipping methods, countries.
	 */
	case DIMENSION_REPORTS = 'dimension_reports';

	/**
	 * Who the profit came from: customers, cohorts.
	 */
	case CUSTOMER_ANALYSIS = 'customer_analysis';

	/**
	 * What to charge: the price simulator.
	 */
	case PRICE_SIMULATOR = 'price_simulator';

	/**
	 * What changed and why: leak detection, alerts, scheduled reports.
	 */
	case ADVANCED_INSIGHT = 'advanced_insight';

	/**
	 * The features the free plugin grants on its own, with no licence and no
	 * network call.
	 *
	 * @return list<self>
	 */
	public static function free(): array {
		return array( self::CORE_REPORTS, self::COST_MANAGEMENT );
	}
}
