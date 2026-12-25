<?php
/**
 * Reading a cost file somebody else wrote.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Tests\Unit;

use Oxysoft\OxyProfit\Import\CostCsvParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass( CostCsvParser::class )]
final class CostCsvParserTest extends TestCase {

	/**
	 * Parse with the defaults the tests share.
	 *
	 * @param string $csv File contents.
	 * @return \Oxysoft\OxyProfit\Import\ParsedCostFile
	 */
	private function parse( string $csv ) {
		return CostCsvParser::parse( $csv, 'EUR', '2026-08-11' );
	}

	// ------------------------------------------------------------ the header.

	public function test_an_empty_file_is_refused(): void {
		$this->assertTrue( $this->parse( '' )->failed() );
		$this->assertTrue( $this->parse( "\n\n" )->failed() );
	}

	public function test_a_header_with_no_rows_is_refused(): void {
		$result = $this->parse( "sku,cost\n" );

		$this->assertTrue( $result->failed() );
		$this->assertStringContainsString( 'no rows', $result->error );
	}

	public function test_an_unknown_column_stops_the_whole_file(): void {
		$result = $this->parse( "sku,cost,margin\nA-1,10.00,50\n" );

		$this->assertTrue( $result->failed(), 'an ignored column is a column the merchant thinks was applied' );
		$this->assertStringContainsString( 'margin', $result->error );
	}

	public function test_a_file_without_an_identifier_column_is_refused(): void {
		$result = $this->parse( "cost,currency\n10.00,EUR\n" );

		$this->assertTrue( $result->failed() );
		$this->assertStringContainsString( 'sku', $result->error );
	}

	public function test_a_file_without_a_cost_column_is_refused(): void {
		$result = $this->parse( "sku,currency\nA-1,EUR\n" );

		$this->assertTrue( $result->failed() );
		$this->assertStringContainsString( 'cost column', $result->error );
	}

	public function test_a_repeated_column_is_refused(): void {
		$result = $this->parse( "sku,cost,cost\nA-1,10.00,12.00\n" );

		$this->assertTrue( $result->failed() );
		$this->assertStringContainsString( 'more than once', $result->error );
	}

	public function test_the_header_is_read_case_and_separator_insensitively(): void {
		$result = $this->parse( "SKU,Cost Type,Effective From,Cost\nA-1,cogs,2026-01-01,10.00\n" );

		$this->assertFalse( $result->failed(), $result->error );
		$this->assertSame( 'cogs', $result->rows[0]->cost_type );
		$this->assertSame( '2026-01-01', $result->rows[0]->effective_from );
	}

	public function test_a_byte_order_mark_does_not_hide_the_first_column(): void {
		$result = $this->parse( "\xEF\xBB\xBFsku,cost\nA-1,10.00\n" );

		$this->assertFalse( $result->failed(), $result->error );
		$this->assertSame( 'A-1', $result->rows[0]->sku );
	}

	// -------------------------------------------------------------- delimiters.

	#[DataProvider( 'delimiters' )]
	public function test_it_reads_the_delimiter_the_file_uses( string $csv, string $expected ): void {
		$result = $this->parse( $csv );

		$this->assertFalse( $result->failed(), $result->error );
		$this->assertSame( $expected, $result->delimiter );
		$this->assertSame( 'A-1', $result->rows[0]->sku );
		$this->assertSame( '10.00', $result->rows[0]->amount );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function delimiters(): array {
		return array(
			'comma'     => array( "sku,cost\nA-1,10.00\n", ',' ),
			'semicolon' => array( "sku;cost\nA-1;10.00\n", ';' ),
			'tab'       => array( "sku\tcost\nA-1\t10.00\n", "\t" ),
		);
	}

	public function test_a_quoted_field_may_contain_the_delimiter(): void {
		$result = $this->parse( "sku,cost\n\"A-1,special\",10.00\n" );

		$this->assertSame( 'A-1,special', $result->rows[0]->sku );
	}

	public function test_a_quoted_field_may_contain_a_newline(): void {
		$result = $this->parse( "sku,cost\n\"A-1\nsecond line\",10.00\n" );

		$this->assertCount( 1, $result->rows, 'a row torn in half would be two rows' );
		$this->assertSame( "A-1\nsecond line", $result->rows[0]->sku );
	}

	public function test_windows_line_endings_do_not_leave_a_carriage_return_in_the_data(): void {
		$result = $this->parse( "sku,cost\r\nA-1,10.00\r\n" );

		$this->assertSame( 'A-1', $result->rows[0]->sku );
		$this->assertSame( '10.00', $result->rows[0]->amount );
	}

	public function test_blank_lines_are_skipped_not_reported(): void {
		$result = $this->parse( "sku,cost\nA-1,10.00\n\n\nB-2,20.00\n" );

		$this->assertCount( 2, $result->rows );
		$this->assertSame( array(), $result->invalid_rows() );
	}

	// ------------------------------------------------------------- the amount.

	#[DataProvider( 'amounts' )]
	public function test_it_reads_an_amount( string $written, ?string $expected, string $why ): void {
		$result = $this->parse( "sku,cost\nA-1,\"{$written}\"\n" );
		$row    = $result->rows[0];

		if ( null === $expected ) {
			$this->assertFalse( $row->is_valid(), $why );

			return;
		}

		$this->assertTrue( $row->is_valid(), $why . ' -- ' . implode( '; ', $row->errors ) );
		$this->assertSame( $expected, $row->amount, $why );
	}

	/**
	 * @return array<string, array{string, string|null, string}>
	 */
	public static function amounts(): array {
		return array(
			'plain'                 => array( '10.00', '10.00', 'the ordinary case' ),
			'no decimals'           => array( '10', '10', 'a whole number is a number' ),
			'decimal comma'         => array( '10,50', '10.50', 'half of Europe writes it this way' ),
			'many decimals'         => array( '10.12345', '10.12345', 'precision is settled when it becomes Money, not here' ),
			'zero'                  => array( '0', '0', 'a free sample costs zero, which is not the same as unknown' ),
			'leading plus'          => array( '+10.00', '10.00', 'harmless' ),
			'spaces inside'         => array( '1 234.50', '1234.50', 'a space is a thousands separator nobody misreads' ),
			'ambiguous thousands'   => array( '1,234', null, '1.234 to a German and 1234 to an American: refuse rather than guess' ),
			'leading zero comma'    => array( '0,500', '0.500', 'a leading zero cannot be a thousands group, so the comma is a decimal mark' ),
			'lone dot, three digits' => array( '1.234', '1.234', 'the dot is the decimal mark this plugin writes and reads everywhere else' ),
			'ambiguous with sign'   => array( '-1,234', null, 'still ambiguous, and negative besides' ),
			'unambiguous thousands' => array( '1.234,50', '1234.50', 'both separators present: the last one is the decimal mark' ),
			'negative'              => array( '-5.00', null, 'a cost is what you paid, not a discount' ),
			'empty'                 => array( '', '', 'silence, not a mistake: leave this product alone' ),
			'text'                  => array( 'ten euro', null, 'not a number' ),
			'formula'               => array( '=10*2', null, 'a spreadsheet formula is not an amount' ),
			'currency symbol'       => array( '10.00 EUR', null, 'the currency belongs in its own column' ),
			'implausible'           => array( '1234567890123', null, 'thirteen digits is a typo, not a cost' ),
		);
	}

	public function test_a_row_with_no_cost_is_valid_and_says_nothing(): void {
		// The exported template carries one row per product, blank where no cost
		// is recorded. Refusing those rows would mean the file the plugin writes
		// is a file the plugin refuses to read.
		$result = $this->parse( "sku,cost\nA-1,\nB-2,10.00\n" );

		$this->assertSame( array(), $result->invalid_rows() );
		$this->assertSame( '', $result->rows[0]->amount );
		$this->assertSame( '10.00', $result->rows[1]->amount );
	}

	public function test_a_row_that_is_only_a_bad_amount_still_reports_its_line(): void {
		$result = $this->parse( "sku,cost\nA-1,10.00\nB-2,nonsense\n" );

		$this->assertCount( 1, $result->invalid_rows() );
		$this->assertSame( 3, $result->invalid_rows()[0]->line, 'the header is line 1' );
	}

	// -------------------------------------------------------- the other fields.

	public function test_the_defaults_fill_in_what_the_file_leaves_out(): void {
		$row = $this->parse( "sku,cost\nA-1,10.00\n" )->rows[0];

		$this->assertSame( 'cogs', $row->cost_type );
		$this->assertSame( 'EUR', $row->currency );
		$this->assertSame( '2026-08-11', $row->effective_from );
		$this->assertSame( 0, $row->variation_id );
	}

	public function test_an_unknown_cost_type_is_refused_rather_than_defaulted(): void {
		$row = $this->parse( "sku,cost,cost_type\nA-1,10.00,shipping\n" )->rows[0];

		$this->assertFalse( $row->is_valid() );
		$this->assertStringContainsString( 'cost_type', $row->errors[0] );
	}

	public function test_every_real_cost_type_is_accepted(): void {
		foreach ( array( 'cogs', 'packaging', 'fulfillment', 'other' ) as $type ) {
			$row = $this->parse( "sku,cost,cost_type\nA-1,10.00,{$type}\n" )->rows[0];

			$this->assertTrue( $row->is_valid(), $type . ': ' . implode( '; ', $row->errors ) );
			$this->assertSame( $type, $row->cost_type );
		}
	}

	#[DataProvider( 'bad_dates' )]
	public function test_a_date_that_is_not_a_date_is_refused( string $date ): void {
		$row = $this->parse( "sku,cost,effective_from\nA-1,10.00,{$date}\n" )->rows[0];

		$this->assertFalse( $row->is_valid(), $date );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function bad_dates(): array {
		return array(
			'day and month swapped' => array( '2026-13-01' ),
			'thirtieth of february' => array( '2026-02-30' ),
			'european order'        => array( '11/08/2026' ),
			'with a time'           => array( '2026-08-11T00:00:00' ),
			'sql injection'         => array( "2026-08-11' OR 1=1" ),
		);
	}

	public function test_a_leap_day_is_a_day(): void {
		$row = $this->parse( "sku,cost,effective_from\nA-1,10.00,2028-02-29\n" )->rows[0];

		$this->assertTrue( $row->is_valid(), implode( '; ', $row->errors ) );
	}

	public function test_a_product_id_must_be_an_id(): void {
		$row = $this->parse( "product_id,cost\nnot-a-number,10.00\n" )->rows[0];

		$this->assertFalse( $row->is_valid() );
	}

	public function test_a_row_with_neither_identifier_is_refused(): void {
		$row = $this->parse( "sku,product_id,cost\n,,10.00\n" )->rows[0];

		$this->assertFalse( $row->is_valid() );
		$this->assertStringContainsString( 'no sku and no product_id', $row->errors[0] );
	}

	public function test_a_currency_must_be_a_code(): void {
		$row = $this->parse( "sku,cost,currency\nA-1,10.00,euro\n" )->rows[0];

		$this->assertFalse( $row->is_valid() );
	}

	public function test_a_currency_is_upper_cased(): void {
		$row = $this->parse( "sku,cost,currency\nA-1,10.00,usd\n" )->rows[0];

		$this->assertTrue( $row->is_valid(), implode( '; ', $row->errors ) );
		$this->assertSame( 'USD', $row->currency );
	}

	// ------------------------------------------------------------- duplicates.

	public function test_the_same_product_twice_for_the_same_date_is_refused(): void {
		$result = $this->parse( "sku,cost\nA-1,10.00\nA-1,12.00\n" );

		$this->assertTrue( $result->rows[0]->is_valid() );
		$this->assertFalse( $result->rows[1]->is_valid(), 'applying the last one silently sets a cost nobody meant' );
		$this->assertStringContainsString( 'line 2', $result->rows[1]->errors[0] );
	}

	public function test_the_same_product_on_two_dates_is_a_price_history_not_a_duplicate(): void {
		$result = $this->parse(
			"sku,cost,effective_from\nA-1,10.00,2026-01-01\nA-1,12.00,2026-06-01\n"
		);

		$this->assertSame( array(), $result->invalid_rows() );
	}

	public function test_the_same_product_with_two_cost_types_is_not_a_duplicate(): void {
		$result = $this->parse(
			"sku,cost,cost_type\nA-1,10.00,cogs\nA-1,0.40,packaging\n"
		);

		$this->assertSame( array(), $result->invalid_rows() );
	}

	public function test_a_duplicate_is_recognised_regardless_of_case(): void {
		$result = $this->parse( "sku,cost\na-1,10.00\nA-1,12.00\n" );

		$this->assertFalse( $result->rows[1]->is_valid() );
	}

	// ------------------------------------------------------------- the limits.

	public function test_a_file_over_the_row_limit_is_refused_whole(): void {
		$csv = "sku,cost\n" . str_repeat( "A-1,10.00\n", CostCsvParser::MAX_ROWS + 1 );

		$result = CostCsvParser::parse( $csv, 'EUR', '2026-08-11' );

		$this->assertTrue( $result->failed() );
		$this->assertStringContainsString( 'Split it', $result->error );
	}

	public function test_a_file_over_the_size_limit_is_refused_without_being_parsed(): void {
		$csv = "sku,cost\n" . str_repeat( 'x', CostCsvParser::MAX_BYTES );

		$result = CostCsvParser::parse( $csv, 'EUR', '2026-08-11' );

		$this->assertTrue( $result->failed() );
		$this->assertStringContainsString( 'MB', $result->error );
	}

	// ------------------------------------------------------------- encoding.

	public function test_a_windows_encoded_file_is_read_as_utf8(): void {
		$csv = "sku,cost\n" . mb_convert_encoding( 'Caffè', 'Windows-1252', 'UTF-8' ) . ",10.00\n";

		$result = CostCsvParser::parse( $csv, 'EUR', '2026-08-11' );

		$this->assertSame( 'Caffè', $result->rows[0]->sku );
	}

	// ------------------------------------------------------------ round trip.

	public function test_the_template_header_is_one_this_parser_accepts(): void {
		$csv = implode( ',', CostCsvParser::template_header() ) . "\nA-1,0,0,cogs,10.00,EUR,2026-01-01\n";

		$result = CostCsvParser::parse( $csv, 'EUR', '2026-08-11' );

		$this->assertFalse( $result->failed(), $result->error );
		$this->assertSame( array(), $result->invalid_rows() );
		$this->assertSame( 'A-1', $result->rows[0]->sku );
		$this->assertSame( '10.00', $result->rows[0]->amount );
	}
}
