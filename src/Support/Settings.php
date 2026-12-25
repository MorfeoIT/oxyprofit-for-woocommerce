<?php
/**
 * Plugin settings.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Support;

/**
 * One autoloaded option, read through named accessors.
 *
 * Settings are a handful of scalars read on nearly every request and never
 * queried analytically, so the options API is a better fit than a table. See
 * docs/database-schema.md section 10.
 */
final class Settings {

	/**
	 * Option name.
	 */
	public const OPTION = 'oxyprofit_settings';

	/**
	 * Defaults, and the complete list of recognised keys.
	 *
	 * @var array<string, mixed>
	 */
	private const DEFAULTS = array(
		'tax_mode'                  => 'net',
		'cost_date_basis'           => 'order_created',
		'relevant_statuses'         => array( 'processing', 'completed' ),
		'refund_fee_policy'         => 'retained',
		'return_condition_default'  => 'unknown',
		'recover_cost_when_unknown' => false,
		'country_basis'             => 'billing',
		'delete_data_on_uninstall'  => false,
		'debug_mode'                => false,
	);

	/**
	 * Cached option value.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $cache = null;

	/**
	 * Read one setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$settings = self::all();

		return $settings[ $key ] ?? null;
	}

	/**
	 * Every setting, with defaults filled in.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored = get_option( self::OPTION, array() );

			self::$cache = is_array( $stored )
				? array_merge( self::DEFAULTS, array_intersect_key( $stored, self::DEFAULTS ) )
				: self::DEFAULTS;
		}

		return self::$cache;
	}

	/**
	 * Whether reporting includes tax.
	 *
	 * @return bool
	 */
	public static function includes_tax(): bool {
		return 'gross' === self::get( 'tax_mode' );
	}

	/**
	 * Order statuses that recognise a sale.
	 *
	 * @return list<string>
	 */
	public static function relevant_statuses(): array {
		$statuses = self::get( 'relevant_statuses' );

		/**
		 * Filters the statuses at which an order becomes economically relevant.
		 *
		 * @since 0.1.0
		 *
		 * @param list<string> $statuses Status slugs, without the "wc-" prefix.
		 */
		$filtered = (array) apply_filters( 'oxyprofit_relevant_statuses', is_array( $statuses ) ? $statuses : array() );

		return array_values(
			array_filter(
				array_map( 'strval', $filtered ),
				static fn ( string $status ): bool => '' !== $status
			)
		);
	}

	/**
	 * Forget the cached value, after a write or in tests.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$cache = null;
	}
}
