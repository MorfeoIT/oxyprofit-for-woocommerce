<?php
/**
 * Storage for fee rules.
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

use Oxysoft\OxyProfit\Domain\FeeBase;
use Oxysoft\OxyProfit\Domain\FeeRule;
use Oxysoft\OxyProfit\Domain\FeeType;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Domain\RuleConditions;
use Oxysoft\OxyProfit\Service\AuditLogger;

/**
 * Reads and writes the rules that produce order-level costs.
 *
 * Rules are few and read on every calculated order, so the whole enabled set is
 * loaded once per request and kept in memory. There is no point paginating a
 * handful of rows, and no point querying them once per order during an import.
 */
final class CostRuleRepository {

	/**
	 * Enabled rules, loaded once per request.
	 *
	 * Static, and therefore shared by every instance. Anything else goes stale
	 * in a long-running process: a batch import holds one collector for
	 * thousands of orders, and an instance-local cache would keep pricing them
	 * with the rules that existed when it started.
	 *
	 * @var list<FeeRule>|null
	 */
	private static ?array $cache = null;

	/**
	 * Take the audit logger, or make one.
	 *
	 * @param AuditLogger|null $audit Records who changed a rule.
	 */
	public function __construct( private ?AuditLogger $audit = null ) {
		$this->audit = $audit ?? new AuditLogger();
	}

	/**
	 * Every enabled rule, in no particular order.
	 *
	 * Ordering is the matcher's business, not the database's: a rule set whose
	 * outcome depended on row order would not be reproducible.
	 *
	 * @return list<FeeRule>
	 */
	public function enabled(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		self::$cache = array_values(
			array_filter( $this->all(), static fn ( FeeRule $rule ): bool => $rule->enabled )
		);

		return self::$cache;
	}

	/**
	 * Every rule, the ones switched off included, oldest first.
	 *
	 * @return list<FeeRule>
	 */
	public function all(): array {
		global $wpdb;

		$table = Tables::name( Tables::COST_RULES );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table with no core API; the table name comes from a constant and the query takes no input.
		$rows = $wpdb->get_results(
			"SELECT id, rule_type, label, percentage_bp, fixed_minor, currency, fee_base,
				conditions, priority, stackable, enabled
			 FROM {$table}
			 ORDER BY id ASC",
			ARRAY_A
		);

		$rules = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$rule = $this->hydrate( $row );

			if ( null !== $rule ) {
				$rules[] = $rule;
			}
		}

		return $rules;
	}

	/**
	 * One rule, or null when there is none with that id.
	 *
	 * @param int $rule_id Rule to read.
	 * @return FeeRule|null
	 */
	public function find( int $rule_id ): ?FeeRule {
		foreach ( $this->all() as $rule ) {
			if ( $rule->id === $rule_id ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * Store a rule, inserting or updating by id.
	 *
	 * @param FeeRule $rule    Rule to store.
	 * @param int     $user_id Author of the change.
	 * @return int The rule's id, 0 on failure.
	 */
	public function save( FeeRule $rule, int $user_id = 0 ): int {
		global $wpdb;

		self::$cache = null;

		$before = $rule->id > 0 ? $this->find( $rule->id ) : null;

		$now = current_time( 'mysql', true );

		$data = array(
			'rule_type'     => $rule->type->value,
			'label'         => $rule->label,
			'percentage_bp' => $rule->percentage_bp,
			'fixed_minor'   => $rule->fixed->minor(),
			'currency'      => $rule->fixed->currency(),
			'fee_base'      => $rule->base->value,
			'conditions'    => (string) wp_json_encode( $rule->conditions->to_array() ),
			'priority'      => $rule->priority,
			'stackable'     => $rule->stackable ? 1 : 0,
			'enabled'       => $rule->enabled ? 1 : 0,
			'updated_at'    => $now,
		);

		$formats = array( '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s' );

		$table = Tables::name( Tables::COST_RULES );

		if ( $rule->id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
			$updated = $wpdb->update( $table, $data, array( 'id' => $rule->id ), $formats, array( '%d' ) );

			if ( false === $updated ) {
				return 0;
			}

			$this->audit?->record( AuditLogger::COST_RULE, $rule->id, 'update', $before?->to_array(), $data, '', $user_id );

			return $rule->id;
		}

		$data['created_at'] = $now;
		$formats[]          = '%s';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
		$inserted = $wpdb->insert( $table, $data, $formats );

		if ( false === $inserted ) {
			return 0;
		}

		$new_id = (int) $wpdb->insert_id;

		$this->audit?->record( AuditLogger::COST_RULE, $new_id, 'create', null, $data, '', $user_id );

		return $new_id;
	}

	/**
	 * Remove a rule.
	 *
	 * Deleting a rule does not touch the orders it already priced: those carry
	 * their own snapshot, and the events name the rule that produced them.
	 *
	 * @param int $rule_id Rule to remove.
	 * @return bool
	 */
	public function delete( int $rule_id ): bool {
		global $wpdb;

		self::$cache = null;

		$before = $this->find( $rule_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table with no core API.
		$deleted = $wpdb->delete( Tables::name( Tables::COST_RULES ), array( 'id' => $rule_id ), array( '%d' ) );

		if ( false === $deleted ) {
			return false;
		}

		$this->audit?->record( AuditLogger::COST_RULE, $rule_id, 'delete', $before?->to_array() );

		return true;
	}

	/**
	 * Forget the cached rule set, after a write or in tests.
	 *
	 * @return void
	 */
	public function flush(): void {
		self::$cache = null;
	}

	/**
	 * Build a rule from a database row, or null when the row is unusable.
	 *
	 * A row with an unknown type or base is skipped rather than guessed at: a
	 * fee applied on the wrong base is worse than a fee not applied, because it
	 * is wrong silently.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return FeeRule|null
	 */
	private function hydrate( array $row ): ?FeeRule {
		$type = FeeType::tryFrom( (string) $row['rule_type'] );
		$base = FeeBase::tryFrom( (string) $row['fee_base'] );

		if ( null === $type || null === $base ) {
			return null;
		}

		$conditions = json_decode( (string) $row['conditions'], true );

		return new FeeRule(
			(int) $row['id'],
			$type,
			(string) $row['label'],
			(int) $row['percentage_bp'],
			Money::from_minor( (int) $row['fixed_minor'], (string) $row['currency'] ),
			$base,
			RuleConditions::from_array( is_array( $conditions ) ? $conditions : array() ),
			(int) $row['priority'],
			1 === (int) $row['stackable'],
			1 === (int) $row['enabled']
		);
	}
}
