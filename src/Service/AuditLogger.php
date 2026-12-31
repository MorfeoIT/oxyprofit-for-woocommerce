<?php
/**
 * Who changed what, and to what.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Service;

/*
 * Table names cannot be bound as SQL placeholders, so the statement below
 * interpolates one. That value always comes from the Tables constants and can
 * never come from a request; every other value is bound through prepare().
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

use Oxysoft\OxyProfit\Persistence\Tables;

/**
 * Every manual change to something economically relevant leaves a record.
 *
 * This is not paperwork. Six months from now the question will be "why did this
 * product's margin drop in April", and the answer is often "because someone
 * changed the cost on the twelfth". Without a record that question has no
 * answer, and the figures start being argued about instead of used.
 */
final class AuditLogger {

	public const PRODUCT_COST  = 'product_cost';
	public const COST_RULE     = 'cost_rule';
	public const ORDER_COST    = 'order_cost';
	public const ADJUSTMENT    = 'adjustment';
	public const SETTING       = 'setting';
	public const RECALCULATION = 'recalculation';

	/**
	 * Record a change.
	 *
	 * Failures here are swallowed on purpose: an audit row that cannot be
	 * written must not abort the change it was describing. It is logged
	 * instead, because a silently missing audit trail is its own problem.
	 *
	 * @param string     $object_type What kind of thing changed.
	 * @param string|int $object_id   Which one.
	 * @param string     $action      create, update, delete or run.
	 * @param mixed      $old_value   What it was, or null.
	 * @param mixed      $new_value   What it became, or null.
	 * @param string     $reason      Why, when the user gave one.
	 * @param int|null   $user_id     Who, defaulting to the current user.
	 * @return bool
	 */
	public function record(
		string $object_type,
		$object_id,
		string $action,
		$old_value = null,
		$new_value = null,
		string $reason = '',
		?int $user_id = null
	): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
		$written = $wpdb->insert(
			Tables::name( Tables::AUDIT_LOG ),
			array(
				'object_type' => $object_type,
				'object_id'   => (string) $object_id,
				'action'      => $action,
				'old_value'   => null === $old_value ? null : (string) wp_json_encode( $old_value ),
				'new_value'   => null === $new_value ? null : (string) wp_json_encode( $new_value ),
				'reason'      => '' === $reason ? null : $reason,
				'user_id'     => null === $user_id ? get_current_user_id() : $user_id,
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		if ( false === $written && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning(
				sprintf( 'Could not record an audit entry for %s %s.', $object_type, (string) $object_id ),
				array( 'source' => 'oxyprofit-error' )
			);
		}

		return false !== $written;
	}

	/**
	 * The most recent entries for one object.
	 *
	 * @param string     $object_type What kind of thing.
	 * @param string|int $object_id   Which one.
	 * @param int        $limit       How many entries.
	 * @return list<array<string, mixed>>
	 */
	public function history( string $object_type, $object_id, int $limit = 20 ): array {
		global $wpdb;

		$table = Tables::name( Tables::AUDIT_LOG );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table, table name from a constant, every value bound through prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, action, old_value, new_value, reason, user_id, created_at
				 FROM {$table}
				 WHERE object_type = %s AND object_id = %s
				 ORDER BY id DESC
				 LIMIT %d",
				$object_type,
				(string) $object_id,
				max( 1, min( 200, $limit ) )
			),
			ARRAY_A
		);

		/**
		 * A plain list of associative rows.
		 *
		 * @var list<array<string, mixed>> $result
		 */
		$result = is_array( $rows ) ? array_values( $rows ) : array();

		return $result;
	}
}
