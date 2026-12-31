<?php
/**
 * Products next to their costs.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Persistence;

/*
 * Table names cannot be bound as SQL placeholders, so the statements below
 * interpolate them. Those values come from the Tables constants and from
 * $wpdb's own properties, never from a request; every other value is bound
 * through prepare().
 */
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

use Oxysoft\OxyProfit\Domain\CostType;

/**
 * One query that answers "what do I sell, and what does it cost me".
 *
 * Doing this through the WooCommerce CRUD would mean loading every product on
 * the page as an object and asking the cost table once per row. On a catalogue
 * of ten thousand products the screen has to page and filter in SQL, so it does
 * — reading, never writing. Every write still goes through
 * {@see CostHistoryRepository}.
 *
 * The variation rule mirrors the engine: a variation's own cost wins, and
 * otherwise it inherits the parent's. See CostEngine::resolve().
 */
final class CatalogueRepository {

	/**
	 * Post statuses worth showing.
	 *
	 * A draft product has no sales yet but will have; a trashed one is on its
	 * way out and only clutters the screen.
	 *
	 * @var list<string>
	 */
	private const STATUSES = array( 'publish', 'private', 'draft', 'pending' );

	/**
	 * Which rows to show.
	 */
	public const ALL     = 'all';
	public const MISSING = 'missing';
	public const SET     = 'set';

	/**
	 * A page of the catalogue with the cost in force on a date.
	 *
	 * @param string   $date   Date the costs must be valid on, "Y-m-d".
	 * @param CostType $type   Which cost.
	 * @param string   $search Search term for name or SKU, empty for none.
	 * @param string   $filter One of ALL, MISSING, SET.
	 * @param int      $limit  Page size.
	 * @param int      $offset Rows to skip.
	 * @return list<array<string, mixed>>
	 */
	public function page(
		string $date,
		CostType $type,
		string $search = '',
		string $filter = self::ALL,
		int $limit = 50,
		int $offset = 0
	): array {
		global $wpdb;

		$sql = 'SELECT p.ID AS post_id, p.post_type, p.post_parent, p.post_title,
				l.sku, l.min_price,
				own.cost_minor AS own_cost, own.currency AS own_currency,
				own.effective_from AS own_from, own.source AS own_source,
				par.cost_minor AS parent_cost, par.currency AS parent_currency,
				par.effective_from AS parent_from
			' . $this->from( $date, $type ) . '
			' . $this->where( $search, $filter ) . '
			ORDER BY p.post_title ASC, p.ID ASC
			LIMIT %d OFFSET %d';

		$values   = $this->join_values( $date, $type );
		$values   = array_merge( $values, $this->where_values( $search, $filter ) );
		$values[] = max( 1, min( 5000, $limit ) );
		$values[] = max( 0, $offset );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names from constants, every value bound through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A );

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * How many rows the same filter matches.
	 *
	 * @param string   $date   Date the costs must be valid on.
	 * @param CostType $type   Which cost.
	 * @param string   $search Search term.
	 * @param string   $filter One of ALL, MISSING, SET.
	 * @return int
	 */
	public function count( string $date, CostType $type, string $search = '', string $filter = self::ALL ): int {
		global $wpdb;

		$sql = 'SELECT COUNT(*) ' . $this->from( $date, $type ) . ' ' . $this->where( $search, $filter );

		$values = array_merge(
			$this->join_values( $date, $type ),
			$this->where_values( $search, $filter )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names from constants, every value bound through prepare().
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $values ) );
	}

	/**
	 * How many sellable things have no cost at all on a date.
	 *
	 * The number the dashboard and the costs screen both want to shout about:
	 * every one of them is an order whose profit will be an upper bound.
	 *
	 * @param string   $date Date to check.
	 * @param CostType $type Which cost.
	 * @return int
	 */
	public function missing( string $date, CostType $type ): int {
		return $this->count( $date, $type, '', self::MISSING );
	}

	/**
	 * The FROM and its two joins.
	 *
	 * @param string   $date Date the costs must be valid on.
	 * @param CostType $type Which cost.
	 * @return string
	 */
	private function from( string $date, CostType $type ): string {
		global $wpdb;

		unset( $date, $type ); // Bound by join_values(); named here for the reader.

		$costs  = Tables::name( Tables::COST_HISTORY );
		$lookup = $wpdb->prefix . 'wc_product_meta_lookup';

		// The cost table keys on (parent, variation): a simple product is
		// (id, 0) and a variation is (parent, id). One CASE keeps both joins on
		// the primary key.
		return "FROM {$wpdb->posts} p
			LEFT JOIN {$lookup} l ON l.product_id = p.ID
			LEFT JOIN {$costs} own
				ON own.product_id = CASE WHEN p.post_type = 'product_variation' THEN p.post_parent ELSE p.ID END
				AND own.variation_id = CASE WHEN p.post_type = 'product_variation' THEN p.ID ELSE 0 END
				AND own.cost_type = %s
				AND own.effective_from <= %s
				AND (own.effective_to IS NULL OR own.effective_to > %s)
			LEFT JOIN {$costs} par
				ON p.post_type = 'product_variation'
				AND par.product_id = p.post_parent
				AND par.variation_id = 0
				AND par.cost_type = %s
				AND par.effective_from <= %s
				AND (par.effective_to IS NULL OR par.effective_to > %s)";
	}

	/**
	 * Values the joins bind.
	 *
	 * @param string   $date Date the costs must be valid on.
	 * @param CostType $type Which cost.
	 * @return list<string>
	 */
	private function join_values( string $date, CostType $type ): array {
		return array( $type->value, $date, $date, $type->value, $date, $date );
	}

	/**
	 * The WHERE clause.
	 *
	 * @param string $search Search term.
	 * @param string $filter One of ALL, MISSING, SET.
	 * @return string
	 */
	private function where( string $search, string $filter ): string {
		$statuses = implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) );

		$sql = "WHERE p.post_type IN ('product','product_variation') AND p.post_status IN ({$statuses})";

		if ( '' !== $search ) {
			$sql .= ' AND (p.post_title LIKE %s OR l.sku LIKE %s)';
		}

		if ( self::MISSING === $filter ) {
			$sql .= ' AND own.cost_minor IS NULL AND par.cost_minor IS NULL';
		} elseif ( self::SET === $filter ) {
			$sql .= ' AND (own.cost_minor IS NOT NULL OR par.cost_minor IS NOT NULL)';
		}

		return $sql;
	}

	/**
	 * Values the WHERE clause binds.
	 *
	 * @param string $search Search term.
	 * @param string $filter One of ALL, MISSING, SET.
	 * @return list<string>
	 */
	private function where_values( string $search, string $filter ): array {
		global $wpdb;

		unset( $filter ); // The filter adds no bound values, only fixed SQL.

		$values = self::STATUSES;

		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$values[] = $like;
			$values[] = $like;
		}

		return $values;
	}
}
