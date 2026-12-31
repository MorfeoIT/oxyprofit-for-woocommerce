<?php
/**
 * Append-only storage for ledger events.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Persistence;

/*
 * Table names cannot be bound as SQL placeholders, so every statement below
 * interpolates one. That value always comes from the Tables constants and can
 * never come from a request; every other value is bound through prepare().
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\LedgerEvent;
use Oxysoft\OxyProfit\Domain\LedgerReconciliation;
use Oxysoft\OxyProfit\Domain\Money;

/**
 * Writes events and never updates them.
 *
 * Duplicates are rejected by the unique index on `event_key` rather than by a
 * "does it exist already" check, so two hooks firing at the same moment cannot
 * both decide the row is missing and insert it.
 *
 * See docs/architecture.md section 5.
 */
final class LedgerRepository {

	/**
	 * Rows written per INSERT statement during bulk work.
	 */
	private const BATCH_SIZE = 200;

	/**
	 * The insert's columns and their prepare() formats, in order.
	 *
	 * The column list, the placeholder string and the value list are all derived
	 * from this one map. They used to be written out separately, and a single
	 * extra placeholder made every prepare() return null, so the ledger silently
	 * stayed empty while the reports showed figures. Deriving all three from one
	 * source makes that mismatch impossible rather than merely fixed.
	 *
	 * Amounts are %d because they are minor units; the exchange rate and the
	 * quantity are %s because they are fixed-point decimal strings, never floats.
	 *
	 * @var array<string, string>
	 */
	private const INSERT_COLUMNS = array(
		'event_key'           => '%s',
		'event_type'          => '%s',
		'order_id'            => '%d',
		'order_item_id'       => '%d',
		'product_id'          => '%d',
		'variation_id'        => '%d',
		'currency'            => '%s',
		'amount_minor'        => '%d',
		'exchange_rate'       => '%s',
		'base_currency'       => '%s',
		'base_amount_minor'   => '%d',
		'quantity'            => '%s',
		'event_at'            => '%s',
		'event_date_local'    => '%s',
		'source_type'         => '%s',
		'source_reference'    => '%s',
		'calculation_version' => '%d',
		'created_at'          => '%s',
		'created_by'          => '%d',
	);

	/**
	 * One event's values, in the order of INSERT_COLUMNS.
	 *
	 * Public and static so the unit suite can assert that it lines up with the
	 * column map without needing a database.
	 *
	 * @param LedgerEvent $event      Event to render.
	 * @param string      $created_at Write timestamp, "Y-m-d H:i:s" UTC.
	 * @param int         $user_id    Author, 0 for system.
	 * @return list<string|int>
	 */
	public static function row_values( LedgerEvent $event, string $created_at, int $user_id ): array {
		return array(
			$event->key(),
			$event->type->value,
			$event->order_id,
			$event->order_item_id,
			$event->product_id,
			$event->variation_id,
			$event->amount->currency(),
			$event->amount->minor(),
			self::decimal( $event->rate_scaled, 12 ),
			$event->base_amount->currency(),
			$event->base_amount->minor(),
			self::decimal( $event->quantity_scaled, 4 ),
			$event->event_at,
			$event->event_date_local,
			$event->source_type,
			$event->source_reference,
			$event->calculation_version,
			$created_at,
			$user_id,
		);
	}

	/**
	 * The insert's column names, in order.
	 *
	 * @return list<string>
	 */
	public static function insert_columns(): array {
		return array_keys( self::INSERT_COLUMNS );
	}

	/**
	 * Append events, ignoring any whose key is already present.
	 *
	 * @param list<LedgerEvent> $events  Events to store.
	 * @param int               $user_id Author, 0 for system.
	 * @return int Number of rows actually inserted.
	 */
	public function append( array $events, int $user_id = 0 ): int {
		if ( array() === $events ) {
			return 0;
		}

		global $wpdb;

		$table    = Tables::name( Tables::LEDGER );
		$now      = current_time( 'mysql', true );
		$inserted = 0;

		$row_placeholder = '(' . implode( ',', self::INSERT_COLUMNS ) . ')';
		$column_list     = implode( ', ', self::insert_columns() );

		foreach ( array_chunk( $events, self::BATCH_SIZE ) as $chunk ) {
			$placeholders = array();
			$values       = array();

			foreach ( $chunk as $event ) {
				$placeholders[] = $row_placeholder;

				array_push( $values, ...self::row_values( $event, $now, $user_id ) );
			}

			$sql = "INSERT IGNORE INTO {$table} ({$column_list}) VALUES " . implode( ',', $placeholders );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The ledger is a custom table with no core API; every value is bound through prepare() and only the table name, which comes from a constant, is interpolated.
			$result = $wpdb->query( $wpdb->prepare( $sql, $values ) );

			if ( false === $result ) {
				// A ledger write that fails silently would leave the reports
				// showing figures with nothing behind them, which is worse than
				// showing nothing at all. Say so loudly.
				$this->log_failure( $wpdb->last_error, count( $chunk ) );

				continue;
			}

			$inserted += (int) $result;
		}

		return $inserted;
	}

	/**
	 * Bring the ledger into line with a fresh calculation of one order.
	 *
	 * {@see self::append()} is the right thing the first time: the keys are
	 * deterministic, so firing a hook twice writes nothing twice. It is the wrong
	 * thing when an input has **changed** — a cost corrected months later, a rate
	 * fixed — because the key of an event does not include its amount. The insert
	 * is ignored as a duplicate, the ledger keeps the old figure, the order row is
	 * rewritten with the new one, and the two quietly stop agreeing. The integrity
	 * checker found exactly that, on its first full run.
	 *
	 * The ledger is append-only, so nothing is edited: a fact that is no longer
	 * true gets a compensating event of the opposite amount, and its replacement
	 * is appended next to it. Both carry `reverses_id`, so the three rows read as
	 * one chain and the order's history says what it used to say and when it
	 * changed.
	 *
	 * @param int               $order_id Order being recalculated.
	 * @param list<LedgerEvent> $events   What the calculation says now.
	 * @param int               $user_id  Author, 0 for system.
	 * @return int Rows written.
	 */
	public function reconcile( int $order_id, array $events, int $user_id = 0 ): int {
		$groups = $this->groups( $order_id );
		$wanted = array();

		foreach ( $events as $event ) {
			$wanted[ $event->key() ] = array(
				'amount' => $event->amount->minor(),
				'base'   => $event->base_amount->minor(),
				'event'  => $event,
			);
		}

		$plan = LedgerReconciliation::plan(
			array_map(
				static fn ( array $group ): array => array(
					'amount' => $group['amount'],
					'base'   => $group['base'],
				),
				$groups
			),
			array_map(
				static fn ( array $entry ): array => array(
					'amount' => $entry['amount'],
					'base'   => $entry['base'],
				),
				$wanted
			)
		);

		if ( LedgerReconciliation::is_settled( $plan ) ) {
			return 0;
		}

		$written = 0;
		$fresh   = array();
		$now     = current_time( 'mysql', true );

		foreach ( $plan as $key => $action ) {
			if ( LedgerReconciliation::ADD === $action ) {
				$fresh[] = $wanted[ $key ]['event'];

				continue;
			}

			if ( LedgerReconciliation::KEEP === $action ) {
				continue;
			}

			$group = $groups[ $key ];
			$chain = (int) $group['chain'];

			$written += $this->write_correction(
				$group['row'],
				array(
					'event_key'         => sha1( $key . '|rev|' . $chain ),
					'amount_minor'      => -$group['amount'],
					'base_amount_minor' => -$group['base'],
					'source_reference'  => $this->suffix( (string) $group['row']['source_reference'], 'rev' . $chain ),
					'reverses_id'       => (int) $group['row']['id'],
				),
				$now,
				$user_id
			);

			if ( LedgerReconciliation::REPLACE !== $action ) {
				continue;
			}

			$event = $wanted[ $key ]['event'];

			$written += $this->write_correction(
				$group['row'],
				array(
					'event_key'         => sha1( $key . '|v|' . ( $chain + 1 ) ),
					'event_type'        => $event->type->value,
					'amount_minor'      => $event->amount->minor(),
					'base_amount_minor' => $event->base_amount->minor(),
					'currency'          => $event->amount->currency(),
					'base_currency'     => $event->base_amount->currency(),
					'exchange_rate'     => self::decimal( $event->rate_scaled, 12 ),
					'quantity'          => self::decimal( $event->quantity_scaled, 4 ),
					'event_at'          => $event->event_at,
					'event_date_local'  => $event->event_date_local,
					'source_type'       => $event->source_type,
					'source_reference'  => $this->suffix( $event->source_reference, 'v' . ( $chain + 1 ) ),
					'reverses_id'       => (int) $group['row']['id'],
				),
				$now,
				$user_id
			);
		}

		return $written + $this->append( $fresh, $user_id );
	}

	/**
	 * What the ledger currently says about one order, summed per chain.
	 *
	 * A fact corrected once is three rows — the original, its reversal, its
	 * replacement — and what matters is what they now add up to. Every row in a
	 * chain points at the original through `reverses_id`, so the original's key
	 * names the group.
	 *
	 * @param int $order_id Order to read.
	 * @return array<string, array{row: array<string, mixed>, amount: int, base: int, chain: int}>
	 */
	private function groups( int $order_id ): array {
		global $wpdb;

		$table = Tables::name( Tables::LEDGER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, name from a constant, order id bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY id ASC", $order_id ),
			ARRAY_A
		);

		$by_id  = array();
		$groups = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by_id[ (int) $row['id'] ] = $row;
		}

		foreach ( $by_id as $row ) {
			$root  = $row;
			$depth = 0;

			// Follow the chain to the fact it all started from. The depth guard is
			// for a database that has been edited by hand into a loop.
			while ( null !== $root['reverses_id'] && isset( $by_id[ (int) $root['reverses_id'] ] ) && $depth < 50 ) {
				$root = $by_id[ (int) $root['reverses_id'] ];
				++$depth;
			}

			$key = (string) $root['event_key'];

			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'row'    => $root,
					'amount' => 0,
					'base'   => 0,
					'chain'  => 0,
				);
			}

			$groups[ $key ]['amount'] += (int) $row['amount_minor'];
			$groups[ $key ]['base']   += (int) $row['base_amount_minor'];
			++$groups[ $key ]['chain'];
		}

		// The chain count is how many rows follow the original, which is what the
		// correction keys are numbered by.
		foreach ( $groups as $key => $group ) {
			$groups[ $key ]['chain'] = $group['chain'] - 1;
		}

		return $groups;
	}

	/**
	 * Write one compensating or replacing row.
	 *
	 * @param array<string, mixed> $original   The row the chain started from.
	 * @param array<string, mixed> $overrides  What this row says instead.
	 * @param string               $created_at Write timestamp.
	 * @param int                  $user_id    Author.
	 * @return int Rows written.
	 */
	private function write_correction( array $original, array $overrides, string $created_at, int $user_id ): int {
		global $wpdb;

		$row = array(
			'event_key'           => '',
			'event_type'          => (string) $original['event_type'],
			'order_id'            => (int) $original['order_id'],
			'order_item_id'       => (int) $original['order_item_id'],
			'product_id'          => (int) $original['product_id'],
			'variation_id'        => (int) $original['variation_id'],
			'currency'            => (string) $original['currency'],
			'amount_minor'        => 0,
			'exchange_rate'       => (string) $original['exchange_rate'],
			'base_currency'       => (string) $original['base_currency'],
			'base_amount_minor'   => 0,
			'quantity'            => (string) $original['quantity'],
			'event_at'            => (string) $original['event_at'],
			'event_date_local'    => (string) $original['event_date_local'],
			'source_type'         => (string) $original['source_type'],
			'source_reference'    => (string) $original['source_reference'],
			'calculation_version' => (int) $original['calculation_version'],
			'reverses_id'         => null,
			'created_at'          => $created_at,
			'created_by'          => $user_id,
		);

		$row = array_merge( $row, $overrides );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
		$written = $wpdb->insert( Tables::name( Tables::LEDGER ), $row );

		if ( false === $written ) {
			$this->log_failure( $wpdb->last_error, 1 );

			return 0;
		}

		return 1;
	}

	/**
	 * Mark a reference as belonging to a correction, without losing the original.
	 *
	 * @param string $reference Original reference.
	 * @param string $suffix    What this row is.
	 * @return string
	 */
	private function suffix( string $reference, string $suffix ): string {
		return substr( $reference . '|' . $suffix, 0, 191 );
	}

	/**
	 * Report a failed ledger write.
	 *
	 * @param string $error      Database error, if any.
	 * @param int    $row_count  How many events were lost.
	 * @return void
	 */
	private function log_failure( string $error, int $row_count ): void {
		$message = sprintf(
			'Failed to write %d ledger events: %s',
			$row_count,
			'' === $error ? 'no database error reported' : $error
		);

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $message, array( 'source' => 'oxyprofit-calculation' ) );

			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last resort when WooCommerce's logger is unavailable; a lost ledger write must never be silent.
		error_log( '[oxyprofit] ' . $message );
	}

	/**
	 * Every event recorded for an order, oldest first.
	 *
	 * This is what makes a figure explainable: the order screen can show the
	 * exact facts a number was built from.
	 *
	 * @param int $order_id Order to read.
	 * @return list<array<string, mixed>> Raw rows.
	 */
	public function for_order( int $order_id ): array {
		global $wpdb;

		$table = Tables::name( Tables::LEDGER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, order id bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, event_key, event_type, order_item_id, product_id, variation_id,
					currency, amount_minor, base_currency, base_amount_minor, quantity,
					event_at, event_date_local, source_type, source_reference, calculation_version
				 FROM {$table}
				 WHERE order_id = %d
				 ORDER BY id ASC",
				$order_id
			),
			ARRAY_A
		);

		/**
		 * The result set is a plain list of associative rows.
		 *
		 * @var list<array<string, mixed>> $result
		 */
		$result = is_array( $rows ) ? array_values( $rows ) : array();

		return $result;
	}

	/**
	 * Total contribution profit for an order, straight from the events.
	 *
	 * Used by the integrity tools to prove the materialised row still matches
	 * the ledger it was derived from.
	 *
	 * @param int    $order_id      Order to total.
	 * @param string $base_currency Reporting currency.
	 * @return Money
	 */
	public function order_total( int $order_id, string $base_currency ): Money {
		global $wpdb;

		$table = Tables::name( Tables::LEDGER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, order id bound through prepare().
		$total = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(base_amount_minor), 0) FROM {$table} WHERE order_id = %d",
				$order_id
			)
		);

		return Money::from_minor( (int) $total, $base_currency );
	}

	/**
	 * Whether an event with this key has already been written.
	 *
	 * Only for diagnostics: the write path relies on the unique index, not on
	 * this check, because a check-then-insert races.
	 *
	 * @param string $event_key Key to look for.
	 * @return bool
	 */
	public function exists( string $event_key ): bool {
		global $wpdb;

		$table = Tables::name( Tables::LEDGER );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, key bound through prepare().
		$found = $wpdb->get_var(
			$wpdb->prepare( "SELECT 1 FROM {$table} WHERE event_key = %s LIMIT 1", $event_key )
		);

		return null !== $found;
	}

	/**
	 * Event types present for an order, for quick diagnostics.
	 *
	 * @param int $order_id Order to inspect.
	 * @return list<EventType>
	 */
	public function types_for_order( int $order_id ): array {
		$types = array();

		foreach ( $this->for_order( $order_id ) as $row ) {
			$type = EventType::tryFrom( (string) $row['event_type'] );

			if ( null !== $type ) {
				$types[] = $type;
			}
		}

		return $types;
	}

	/**
	 * Render a scaled integer as a fixed-point decimal string.
	 *
	 * Keeps exchange rates and quantities out of floating point on their way
	 * into the database.
	 *
	 * @param int $scaled   Value multiplied by 10^$decimals.
	 * @param int $decimals Number of decimal places.
	 * @return string
	 */
	private static function decimal( int $scaled, int $decimals ): string {
		$divisor = 10 ** $decimals;
		$sign    = $scaled < 0 ? '-' : '';
		$scaled  = abs( $scaled );

		return sprintf( '%s%d.%0' . $decimals . 'd', $sign, intdiv( $scaled, $divisor ), $scaled % $divisor );
	}
}
