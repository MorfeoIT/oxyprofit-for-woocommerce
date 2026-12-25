<?php
/**
 * WooCommerce order hooks.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Integration;

use Oxysoft\OxyProfit\Domain\ReturnCondition;
use Oxysoft\OxyProfit\Persistence\AggregateRepository;
use Oxysoft\OxyProfit\Persistence\OrderProfitRepository;
use Oxysoft\OxyProfit\Service\OrderCalculator;
use Oxysoft\OxyProfit\Support\Settings;
use WC_Order_Refund;

/**
 * Collects events; decides nothing economic.
 *
 * A status hook can fire several times for the same order -- bulk actions,
 * REST, CLI and other plugins re-saving all reach it. That is fine: the
 * calculation is idempotent by construction, so this class does not try to
 * guess whether it has run before.
 */
final class OrderHooks {

	/**
	 * Take the calculator these hooks will drive.
	 *
	 * @param OrderCalculator            $calculator Does the actual work.
	 * @param OrderProfitRepository|null $profits    Rows to forget when an order goes.
	 * @param AggregateRepository|null   $aggregates Days to mark for rebuilding.
	 */
	public function __construct(
		private readonly OrderCalculator $calculator,
		private readonly ?OrderProfitRepository $profits = null,
		private readonly ?AggregateRepository $aggregates = null
	) {
	}

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 20, 4 );
		add_action( 'woocommerce_refund_created', array( $this, 'on_refund_created' ), 20, 2 );
		add_action( 'woocommerce_order_refunded', array( $this, 'on_order_refunded' ), 20, 2 );

		// Twice, because an order can be deleted in two ways: HPOS has its own
		// event, and an installation still on posts goes through the other. With
		// only one of them, whoever is not on HPOS keeps the defect.
		add_action( 'woocommerce_delete_order', array( $this, 'on_deleted' ), 20 );
		add_action( 'before_delete_post', array( $this, 'on_post_deleted' ), 20 );
	}

	/**
	 * An order was deleted for good: forget it.
	 *
	 * This is not housekeeping. Until it existed the profit row outlived the
	 * order and that revenue kept counting for ever — in the dashboard, in
	 * every report, in the daily totals — with nothing left to open by
	 * clicking it. Found on a real shop, not in a test.
	 *
	 * Trashing is not deleting: a trashed order can be restored, and its
	 * figures have to be able to come back as they were.
	 *
	 * @param int $order_id Order being deleted.
	 * @return void
	 */
	public function on_deleted( $order_id ): void {
		if ( null === $this->profits ) {
			return;
		}

		$day = $this->profits->forget( (int) $order_id );

		// The day is left dirty: the aggregates hold that order's contribution
		// too, and nothing else would ever go back to rebuild it.
		if ( '' !== $day && null !== $this->aggregates ) {
			$this->aggregates->mark_dirty( array( $day ) );
		}
	}

	/**
	 * The same, for installations without HPOS.
	 *
	 * @param int $post_id Post being deleted.
	 * @return void
	 */
	public function on_post_deleted( $post_id ): void {
		if ( 'shop_order' !== get_post_type( (int) $post_id ) ) {
			return;
		}

		$this->on_deleted( (int) $post_id );
	}

	/**
	 * Record what happened to the goods, while WooCommerce still knows.
	 *
	 * The restock choice is only available in the arguments of the request that
	 * created the refund. Read later it is gone, and the plugin would have to
	 * guess at the single fact that decides whether the merchant lost the
	 * margin or the margin plus the goods.
	 *
	 * @param int                  $refund_id Refund just created.
	 * @param array<string, mixed> $args      Arguments it was created with.
	 * @return void
	 */
	public function on_refund_created( $refund_id, $args = array() ): void {
		$refund = wc_get_order( (int) $refund_id );

		if ( ! $refund instanceof WC_Order_Refund ) {
			return;
		}

		$restocked = is_array( $args ) && ! empty( $args['restock_items'] );

		$refund->update_meta_data(
			OrderCollector::RETURN_CONDITION_META,
			$restocked ? ReturnCondition::RESTOCKED->value : ReturnCondition::UNKNOWN->value
		);
		$refund->save();
	}

	/**
	 * Recalculate the order a refund was made against.
	 *
	 * @param int $order_id  Order refunded.
	 * @param int $refund_id Refund created, unused.
	 * @return void
	 */
	public function on_order_refunded( $order_id, $refund_id = 0 ): void {
		unset( $refund_id );

		$this->calculator->calculate( (int) $order_id );
	}

	/**
	 * Recalculate when an order enters or leaves an economically relevant status.
	 *
	 * @param int    $order_id   Order that changed.
	 * @param string $old_status Status before the change.
	 * @param string $new_status Status after the change.
	 * @param mixed  $order      Order object, unused.
	 * @return void
	 */
	public function on_status_changed( $order_id, $old_status, $new_status, $order = null ): void {
		unset( $order );

		$relevant = Settings::relevant_statuses();

		$was_relevant = in_array( (string) $old_status, $relevant, true );
		$is_relevant  = in_array( (string) $new_status, $relevant, true );

		if ( ! $was_relevant && ! $is_relevant ) {
			return;
		}

		$this->calculator->calculate( (int) $order_id );
	}
}
