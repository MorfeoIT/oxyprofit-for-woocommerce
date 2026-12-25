<?php
/**
 * Reprices orders already counted with today's fee rules.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Service;

use Oxysoft\OxyProfit\Persistence\CostRuleRepository;
use Oxysoft\OxyProfit\Persistence\OrderProfitRepository;

/**
 * The one way a fee rule reaches the past, and only because somebody asked.
 *
 * An order keeps the rules it was first priced with. That is right for a rule
 * that changed and wrong for one that was simply missing: a shop that writes
 * down its card fees a month after installing the plugin has a month of orders
 * without them. So the merchant can apply today's rules from a date on, it is
 * recorded who did, and the ledger keeps both the old figures and the new.
 *
 * It runs in the background, a batch at a time, because "from January" can be
 * a hundred thousand orders.
 */
final class RuleBackfill {

	/**
	 * The background action.
	 */
	public const HOOK = 'oxyprofit_apply_rules';

	/**
	 * Group shown in WooCommerce's scheduled actions screen.
	 */
	public const GROUP = 'oxyprofit';

	/**
	 * Orders repriced per run.
	 */
	public const BATCH = 100;

	/**
	 * Take what reads the orders and what prices them.
	 *
	 * @param OrderCalculator       $calculator Prices one order.
	 * @param OrderProfitRepository $profits    Knows which orders were counted.
	 * @param CostRuleRepository    $rules      Today's rules.
	 * @param AuditLogger|null      $audit      Records who asked.
	 */
	public function __construct(
		private readonly OrderCalculator $calculator,
		private readonly OrderProfitRepository $profits,
		private readonly CostRuleRepository $rules,
		private ?AuditLogger $audit = null
	) {
		$this->audit = $audit ?? new AuditLogger();
	}

	/**
	 * Register the background action.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ), 10, 2 );
	}

	/**
	 * Start repricing from a date.
	 *
	 * A second request replaces the first: both would end in the same place,
	 * and two of them running side by side would only do the work twice.
	 *
	 * @param string $from    First order date, "Y-m-d".
	 * @param int    $user_id Who asked.
	 * @return void
	 */
	public function start( string $from, int $user_id ): void {
		$this->audit?->record( AuditLogger::RECALCULATION, 'fee_rules', 'run', null, array( 'from' => $from ), '', $user_id );

		self::unschedule();
		$this->next( $from, 0 );
	}

	/**
	 * Reprice one batch, then queue the next.
	 *
	 * @param string $from  First order date, "Y-m-d".
	 * @param int    $after Last order already done.
	 * @return int How many orders were repriced.
	 */
	public function run( $from, $after = 0 ): int {
		// A long-lived worker may have read the rules before they were changed.
		$this->rules->flush();

		$ids  = $this->profits->order_ids_from( (string) $from, (int) $after, self::BATCH );
		$done = 0;

		foreach ( $ids as $order_id ) {
			if ( null !== $this->calculator->calculate( $order_id, true ) ) {
				++$done;
			}
		}

		if ( count( $ids ) === self::BATCH ) {
			$this->next( (string) $from, (int) end( $ids ) );
		}

		return $done;
	}

	/**
	 * Whether a request is still being worked through.
	 *
	 * @return bool
	 */
	public function is_running(): bool {
		return function_exists( 'as_has_scheduled_action' )
			&& as_has_scheduled_action( self::HOOK, null, self::GROUP );
	}

	/**
	 * Drop whatever is still queued. Called when the plugin is deactivated.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			// By hook alone: with a group it would only match batches queued with
			// no arguments, and every batch has some.
			as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * Queue a batch.
	 *
	 * @param string $from  First order date, "Y-m-d".
	 * @param int    $after Last order already done.
	 * @return void
	 */
	private function next( string $from, int $after ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( $from, $after ), self::GROUP );
		}
	}
}
