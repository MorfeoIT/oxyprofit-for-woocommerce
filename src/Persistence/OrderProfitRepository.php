<?php
/**
 * Materialised order and item profit.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Persistence;

/*
 * Table names cannot be bound as SQL placeholders, so the statements below
 * interpolate one. That value always comes from the Tables constants and can
 * never come from a request; every other value is bound through prepare().
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

use Oxysoft\OxyProfit\Domain\CustomerKey;
use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\FeeRule;
use Oxysoft\OxyProfit\Domain\Flag;
use Oxysoft\OxyProfit\Domain\ItemProfit;
use Oxysoft\OxyProfit\Domain\OrderSnapshot;
use Oxysoft\OxyProfit\Domain\ProfitBreakdown;
use Oxysoft\OxyProfit\Domain\ProfitResult;

/**
 * Writes the rows the reports read, and the snapshot that keeps them honest.
 *
 * The totals here are always rebuilt from the events rather than incremented,
 * so re-running a calculation converges instead of drifting.
 */
final class OrderProfitRepository {

	/**
	 * La tabella, costruita quando serve.
	 *
	 * Non e' una costante perche' non puo' esserlo prima di PHP 8.2: leggere
	 * `->value` di un caso di enum dentro un'espressione costante e' un errore
	 * fatale su 8.1, e 8.1 e' quello che questo plugin dichiara di sostenere.
	 *
	 * @return array<string, string>
	 */
	private static function columns(): array {
		return array(
			EventType::SALE->value             => 'gross_revenue_minor',
			EventType::DISCOUNT->value         => 'discount_total_minor',
			EventType::REFUND->value           => 'refund_total_minor',
			EventType::COGS->value             => 'product_cost_minor',
			EventType::PACKAGING->value        => 'packaging_cost_minor',
			EventType::FULFILLMENT->value      => 'fulfillment_cost_minor',
			EventType::SHIPPING_REVENUE->value => 'shipping_revenue_minor',
			EventType::SHIPPING_COST->value    => 'shipping_cost_minor',
			EventType::GATEWAY_FEE->value      => 'gateway_fee_minor',
			EventType::MARKETPLACE_FEE->value  => 'marketplace_fee_minor',
			EventType::AFFILIATE_FEE->value    => 'affiliate_fee_minor',
			EventType::ADVERTISING_COST->value => 'advertising_cost_minor',
			EventType::COGS_RECOVERY->value    => 'cogs_recovery_minor',
		);
	}

	/**
	 * Store an order's result together with the snapshot it came from.
	 *
	 * @param OrderSnapshot $snapshot        Frozen inputs.
	 * @param ProfitResult  $result          Calculated result.
	 * @param string        $status          Order status at calculation time.
	 * @param int           $customer_id     Customer, 0 for guests.
	 * @param string        $country         Two letter country code.
	 * @param string        $payment_method  Gateway id.
	 * @param string        $shipping_method Shipping method id.
	 * @param string        $customer_key    Identity customer reports group on.
	 * @param list<FeeRule> $fee_rules       Rules the order was priced with.
	 * @return bool
	 */
	public function save(
		OrderSnapshot $snapshot,
		ProfitResult $result,
		string $status = '',
		int $customer_id = 0,
		string $country = '',
		string $payment_method = '',
		string $shipping_method = '',
		string $customer_key = '',
		array $fee_rules = array()
	): bool {
		global $wpdb;

		$now = current_time( 'mysql', true );

		$row = array_merge(
			$this->totals( $result->breakdown ),
			array(
				'order_id'                  => $snapshot->order_id,
				'status'                    => $status,
				'currency'                  => $snapshot->currency,
				'base_currency'             => $snapshot->base_currency,
				'net_revenue_minor'         => $result->net_revenue()->minor(),
				'contribution_profit_minor' => $result->contribution_profit()->minor(),
				'margin_bp'                 => $result->margin_bp(),
				'flags'                     => Flag::to_string( $result->flags ),
				'snapshot'                  => (string) wp_json_encode( $this->snapshot_to_array( $snapshot, $fee_rules ) ),
				'snapshot_at'               => $now,
				'calculation_version'       => $result->calculation_version,
				'order_date_local'          => $snapshot->event_date_local,
				'customer_id'               => $customer_id,
				'customer_key'              => $this->keep_erasure( $snapshot->order_id, $customer_key ),
				'country'                   => '' === $country ? null : $country,
				'payment_method'            => $payment_method,
				'shipping_method'           => $shipping_method,
				'replacement_of_order_id'   => $snapshot->replacement_of_order_id,
				'calculated_at'             => $now,
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
		$wpdb->replace( Tables::name( Tables::ORDER_PROFIT ), $row );

		$this->save_items( $snapshot, $result->items );

		return true;
	}

	/**
	 * Keep an erased identity erased.
	 *
	 * A recalculation is bookkeeping; an erasure is a decision the shop made on
	 * someone's request. Bookkeeping must not undo a decision — and it would,
	 * because the order still carries the billing address the key was derived
	 * from, so every later recalculation would link the person back to their
	 * figures.
	 *
	 * @param int    $order_id Order being written.
	 * @param string $proposed Key the collector derived from the order.
	 * @return string
	 */
	private function keep_erasure( int $order_id, string $proposed ): string {
		global $wpdb;

		$table = Tables::name( Tables::ORDER_PROFIT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, order id bound through prepare().
		$stored = (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT customer_key FROM {$table} WHERE order_id = %d", $order_id )
		);

		$existing = CustomerKey::parse( $stored );

		return null !== $existing && $existing->is_erased() ? $stored : $proposed;
	}

	/**
	 * The stored profit row for an order, or null when it has none.
	 *
	 * @param int $order_id Order to read.
	 * @return array<string, mixed>|null
	 */
	public function find( int $order_id ): ?array {
		global $wpdb;

		$table = Tables::name( Tables::ORDER_PROFIT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, order id bound through prepare().
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d", $order_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The fee rules an order was priced with, or null when it never was.
	 *
	 * An empty list is an answer — the order was counted when there were no
	 * rules — and is not the same as null, which also covers the rows written
	 * before the rules were kept.
	 *
	 * @param int $order_id Order to read.
	 * @return list<FeeRule>|null
	 */
	public function fee_rules( int $order_id ): ?array {
		$row      = $this->find( $order_id );
		$snapshot = null === $row ? null : json_decode( (string) $row['snapshot'], true );

		if ( ! is_array( $snapshot ) || ! isset( $snapshot['fee_rules'] ) || ! is_array( $snapshot['fee_rules'] ) ) {
			return null;
		}

		$rules = array();

		foreach ( $snapshot['fee_rules'] as $stored ) {
			$rule = is_array( $stored ) ? FeeRule::from_array( $stored ) : null;

			if ( null !== $rule ) {
				$rules[] = $rule;
			}
		}

		return $rules;
	}

	/**
	 * Calculated orders from a date on, a page at a time.
	 *
	 * @param string $from  First order date, "Y-m-d".
	 * @param int    $after Only orders with a higher id than this.
	 * @param int    $limit How many at most.
	 * @return list<int>
	 */
	public function order_ids_from( string $from, int $after, int $limit ): array {
		global $wpdb;

		$table = Tables::name( Tables::ORDER_PROFIT );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, every value bound through prepare().
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT order_id FROM {$table} WHERE order_date_local >= %s AND order_id > %d ORDER BY order_id ASC LIMIT %d",
				$from,
				$after,
				$limit
			)
		);

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Forget an order entirely: its figure, its lines and its events.
	 *
	 * Called when WooCommerce deletes an order for good. Until this existed the
	 * rows survived the order, and a shop that deleted an order kept counting
	 * its revenue for ever, in the dashboard and in every report — with nothing
	 * left to click through to. It was found on a real shop, not in a test:
	 * six deleted orders were still in the totals.
	 *
	 * The ledger is append-only for CORRECTIONS, which is a different thing:
	 * a correction is part of the history of something that happened, while a
	 * deleted order is the shop saying it never did.
	 *
	 * The day is read before the rows go, and left dirty: the daily aggregates
	 * hold that order's contribution too, and nothing else would ever go back
	 * for it.
	 *
	 * @param int $order_id Order WooCommerce is deleting.
	 * @return string The day that needs rebuilding, empty if there was nothing.
	 */
	public function forget( int $order_id ): string {
		global $wpdb;

		$profit = Tables::name( Tables::ORDER_PROFIT );
		$items  = Tables::name( Tables::ITEM_PROFIT );
		$ledger = Tables::name( Tables::LEDGER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, order id bound through prepare().
		$day = (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT order_date_local FROM {$profit} WHERE order_id = %d", $order_id )
		);

		foreach ( array( $profit, $items, $ledger ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, order id bound through prepare().
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE order_id = %d", $order_id ) );
		}

		return $day;
	}

	/**
	 * Store the per-line rows.
	 *
	 * @param OrderSnapshot    $snapshot Frozen inputs.
	 * @param list<ItemProfit> $items    Calculated lines.
	 * @return void
	 */
	private function save_items( OrderSnapshot $snapshot, array $items ): void {
		global $wpdb;

		$unit_costs = array();

		foreach ( $snapshot->items as $item ) {
			$unit_costs[ $item->order_item_id ] = $item->unit_cogs?->minor();
		}

		foreach ( $items as $item ) {
			$row = array_merge(
				$this->totals( $item->breakdown ),
				array(
					'order_item_id'             => $item->order_item_id,
					'order_id'                  => $snapshot->order_id,
					'product_id'                => $item->product_id,
					'variation_id'              => $item->variation_id,
					'primary_category_id'       => $item->primary_category_id,
					'quantity'                  => $this->quantity( $item->quantity_scaled ),
					'net_revenue_minor'         => $item->breakdown->net_revenue()->minor(),
					'contribution_profit_minor' => $item->contribution_profit()->minor(),
					'unit_cost_minor'           => $unit_costs[ $item->order_item_id ] ?? null,
					'margin_bp'                 => $item->margin_bp(),
					'flags'                     => Flag::to_string( $item->flags ),
					'order_date_local'          => $snapshot->event_date_local,
				)
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
			$wpdb->replace( Tables::name( Tables::ITEM_PROFIT ), $row );
		}
	}

	/**
	 * Turn a breakdown into the table's cost columns, as positive magnitudes.
	 *
	 * @param ProfitBreakdown $breakdown Totals per event type.
	 * @return array<string, int>
	 */
	private function totals( ProfitBreakdown $breakdown ): array {
		$columns = array(
			'gross_revenue_minor'       => 0,
			'discount_total_minor'      => 0,
			'refund_total_minor'        => 0,
			'product_cost_minor'        => 0,
			'packaging_cost_minor'      => 0,
			'fulfillment_cost_minor'    => 0,
			'shipping_revenue_minor'    => 0,
			'shipping_cost_minor'       => 0,
			'gateway_fee_minor'         => 0,
			'marketplace_fee_minor'     => 0,
			'affiliate_fee_minor'       => 0,
			'advertising_cost_minor'    => 0,
			'other_variable_cost_minor' => 0,
			'cogs_recovery_minor'       => 0,
		);

		foreach ( $breakdown->types() as $type ) {
			$column = self::columns()[ $type->value ] ?? 'other_variable_cost_minor';

			$columns[ $column ] += $breakdown->magnitude_of( $type )->minor();
		}

		return $columns;
	}

	/**
	 * Render a scaled quantity as a decimal string.
	 *
	 * @param int $quantity_scaled Quantity multiplied by 10000.
	 * @return string
	 */
	private function quantity( int $quantity_scaled ): string {
		return sprintf( '%d.%04d', intdiv( $quantity_scaled, 10000 ), abs( $quantity_scaled % 10000 ) );
	}

	/**
	 * A JSON-safe rendering of the snapshot, for the audit trail and for the
	 * debug panel that explains where a number came from.
	 *
	 * @param OrderSnapshot $snapshot  Frozen inputs.
	 * @param list<FeeRule> $fee_rules Rules the order was priced with.
	 * @return array<string, mixed>
	 */
	private function snapshot_to_array( OrderSnapshot $snapshot, array $fee_rules ): array {
		$items = array();

		foreach ( $snapshot->items as $item ) {
			$items[] = array(
				'order_item_id'    => $item->order_item_id,
				'product_id'       => $item->product_id,
				'variation_id'     => $item->variation_id,
				'category_id'      => $item->primary_category_id,
				'quantity_scaled'  => $item->quantity_scaled,
				'line_subtotal'    => $item->line_subtotal->minor(),
				'line_total'       => $item->line_total->minor(),
				'unit_cogs'        => $item->unit_cogs?->minor(),
				'unit_packaging'   => $item->unit_packaging?->minor(),
				'unit_fulfillment' => $item->unit_fulfillment?->minor(),
				'unit_other'       => $item->unit_other_cost?->minor(),
			);
		}

		$costs = array();

		foreach ( $snapshot->order_level_costs as $cost ) {
			$costs[] = array(
				'type'      => $cost->type->value,
				'magnitude' => $cost->magnitude->minor(),
				'reference' => $cost->source_reference,
			);
		}

		return array(
			'version'           => $snapshot->calculation_version,
			'currency'          => $snapshot->currency,
			'base_currency'     => $snapshot->base_currency,
			'rate_scaled'       => $snapshot->rate_scaled,
			'event_at'          => $snapshot->event_at,
			'date_local'        => $snapshot->event_date_local,
			'shipping_revenue'  => $snapshot->shipping_revenue->minor(),
			'items'             => $items,
			'order_level_costs' => $costs,
			'flags'             => Flag::to_string( $snapshot->flags ),
			'fee_rules'         => array_map( static fn ( FeeRule $rule ): array => $rule->to_array(), $fee_rules ),
		);
	}
}
