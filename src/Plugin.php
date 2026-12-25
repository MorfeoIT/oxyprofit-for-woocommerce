<?php
/**
 * Wiring.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit;

use Oxysoft\OxyProfit\Admin\CostRules;
use Oxysoft\OxyProfit\Admin\Costs;
use Oxysoft\OxyProfit\Admin\Dashboard;
use Oxysoft\OxyProfit\Admin\Health;
use Oxysoft\OxyProfit\Admin\OrderProfitMetabox;
use Oxysoft\OxyProfit\Admin\Reports;
use Oxysoft\OxyProfit\Export\CsvExporter;
use Oxysoft\OxyProfit\Engine\CostEngine;
use Oxysoft\OxyProfit\Engine\CostSource;
use Oxysoft\OxyProfit\Engine\OrderCostResolver;
use Oxysoft\OxyProfit\Engine\RuleMatcher;
use Oxysoft\OxyProfit\Persistence\CostRuleRepository;
use Oxysoft\OxyProfit\Support\Capabilities;
use Oxysoft\OxyProfit\Support\Settings;
use Oxysoft\OxyProfit\Engine\ProfitEngine;
use Oxysoft\OxyProfit\Engine\SnapshotFactory;
use Oxysoft\OxyProfit\Integration\OrderCollector;
use Oxysoft\OxyProfit\Integration\OrderHooks;
use Oxysoft\OxyProfit\Integration\PrivacyEraser;
use Oxysoft\OxyProfit\Integration\Scheduler;
use Oxysoft\OxyProfit\Persistence\AggregateRepository;
use Oxysoft\OxyProfit\Persistence\CatalogueRepository;
use Oxysoft\OxyProfit\Persistence\CustomerRepository;
use Oxysoft\OxyProfit\Rest\ReportsController;
use Oxysoft\OxyProfit\Service\CostImportService;
use Oxysoft\OxyProfit\Service\IntegrityChecker;
use Oxysoft\OxyProfit\Persistence\CostHistoryRepository;
use Oxysoft\OxyProfit\Persistence\LedgerRepository;
use Oxysoft\OxyProfit\Persistence\Migrator;
use Oxysoft\OxyProfit\Persistence\OrderProfitRepository;
use Oxysoft\OxyProfit\Persistence\ReportRepository;
use Oxysoft\OxyProfit\Service\AggregationService;
use Oxysoft\OxyProfit\Service\OrderCalculator;
use Oxysoft\OxyProfit\Service\RuleBackfill;

/**
 * Builds the object graph and registers the hooks.
 *
 * Deliberately plain: a container would add a dependency to solve a problem
 * this plugin does not have.
 */
final class Plugin {

	/**
	 * Start the plugin.
	 *
	 * @return void
	 */
	public function boot(): void {
		$migrator = new Migrator();

		if ( $migrator->needs_migration() ) {
			$migrator->migrate();
		}

		Capabilities::ensure_granted();

		$cost_engine = new CostEngine( $this->cost_sources() );
		$profits     = new OrderProfitRepository();
		$ledger      = new LedgerRepository();
		$aggregates  = new AggregateRepository();

		$calculator = new OrderCalculator(
			new OrderCollector(
				new OrderCostResolver( new RuleMatcher() ),
				new CostRuleRepository()
			),
			new SnapshotFactory(
				$cost_engine,
				ProfitEngine::CALCULATION_VERSION,
				(bool) Settings::get( 'recover_cost_when_unknown' )
			),
			new ProfitEngine(),
			$ledger,
			$profits,
			$aggregates
		);

		$customers   = new CustomerRepository();
		$aggregation = new AggregationService( $aggregates, $customers );
		$integrity   = new IntegrityChecker();
		$reports     = new ReportRepository();

		( new OrderHooks( $calculator, $profits, $aggregates ) )->register();
		( new Scheduler( $aggregation ) )->register();

		// Outside is_admin(): the work happens in a background request.
		$backfill = new RuleBackfill( $calculator, $profits, new CostRuleRepository() );
		$backfill->register();

		( new PrivacyEraser( $customers ) )->register();

		// Outside is_admin(): a REST request is not an admin request.
		( new ReportsController( $reports, $profits, $ledger, $integrity ) )->register();

		if ( is_admin() ) {
			$catalogue = new CatalogueRepository();
			$history   = new CostHistoryRepository();

			( new OrderProfitMetabox( $profits, $ledger ) )->register();
			( new Dashboard( $reports ) )->register();
			( new Reports( $reports ) )->register();

			$cost_rules = new CostRules( new CostRuleRepository(), $backfill );
			$cost_rules->register();

			( new Costs( $catalogue, $history, new CostImportService( $history ), $cost_rules ) )->register();
			( new Health( $integrity, $calculator, $aggregation ) )->register();
			( new CsvExporter( $reports, $catalogue ) )->register();
		}
	}

	/**
	 * Run on activation, before anything else exists.
	 *
	 * @return void
	 */
	public static function activate(): void {
		( new Migrator() )->migrate();

		Capabilities::ensure_granted();
	}

	/**
	 * The cost sources, most authoritative first.
	 *
	 * @return list<\Oxysoft\OxyProfit\Engine\CostSource>
	 */
	private function cost_sources(): array {
		$sources = array( new CostHistoryRepository() );

		/**
		 * Filters the cost sources the engine consults, in priority order.
		 *
		 * Adding a source here is how an integration teaches the plugin where
		 * its costs live, without touching the engine.
		 *
		 * @since 0.1.0
		 *
		 * @param list<\Oxysoft\OxyProfit\Engine\CostSource> $sources Sources in priority order.
		 */
		$filtered = (array) apply_filters( 'oxyprofit_cost_sources', $sources );

		// A filter that returns something else must not be able to break the
		// engine: anything that is not a cost source is dropped, not trusted.
		return array_values(
			array_filter(
				$filtered,
				static fn ( $source ): bool => $source instanceof CostSource
			)
		);
	}
}
