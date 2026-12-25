<?php
/**
 * Regression tests for the ledger insert.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Domain\EventType;
use Oxysoft\OxyProfit\Domain\LedgerEvent;
use Oxysoft\OxyProfit\Domain\Money;
use Oxysoft\OxyProfit\Persistence\LedgerRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Found on the WooCommerce test site: the insert had twenty placeholders for
 * nineteen columns, so every $wpdb->prepare() returned null and the ledger
 * silently stayed empty while the order rows showed figures. The column map and
 * the value list now come from one place; these tests keep them there.
 */
#[CoversClass( LedgerRepository::class )]
final class LedgerRepositoryTest extends TestCase {

	public function test_the_value_list_matches_the_column_list(): void {
		$values = LedgerRepository::row_values( $this->event(), '2026-08-11 09:00:00', 0 );

		$this->assertCount(
			count( LedgerRepository::insert_columns() ),
			$values,
			'every column must get exactly one value'
		);
	}

	public function test_amounts_are_written_as_integers_and_rates_as_decimal_strings(): void {
		$columns = LedgerRepository::insert_columns();
		$values  = array_combine(
			$columns,
			LedgerRepository::row_values( $this->event(), '2026-08-11 09:00:00', 0 )
		);

		$this->assertSame( 4500, $values['amount_minor'] );
		$this->assertSame( 4140, $values['base_amount_minor'] );
		$this->assertSame( '0.920000000000', $values['exchange_rate'] );
		$this->assertSame( '2.0000', $values['quantity'] );
		$this->assertSame( 'USD', $values['currency'] );
		$this->assertSame( 'EUR', $values['base_currency'] );
	}

	public function test_the_key_is_the_first_column_so_the_unique_index_can_reject_duplicates(): void {
		$columns = LedgerRepository::insert_columns();

		$this->assertSame( 'event_key', $columns[0] );
	}

	/**
	 * A sale of two units at 45.00 USD, reported in EUR at 0.92.
	 *
	 * @return LedgerEvent
	 */
	private function event(): LedgerEvent {
		return new LedgerEvent(
			EventType::SALE,
			Money::from_minor( 4500, 'USD' ),
			'EUR',
			920000000000,
			777,
			888,
			101,
			0,
			20000,
			'order',
			'',
			'2026-08-11 09:00:00',
			'2026-08-11',
			1
		);
	}
}
