<?php
/**
 * Reading a cost file.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Import;

/*
 * The stream handled here is php://temp — a few kilobytes of memory holding a
 * string this class was handed, never a file on disk. WP_Filesystem exists to
 * route real filesystem writes through the site's configured method (FTP, SSH,
 * direct); it has nothing to offer an in-memory buffer, and using it here would
 * mean writing the uploaded file to disk first in order to read it back.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose

use Oxysoft\OxyProfit\Domain\CostType;

/**
 * Turns an uploaded CSV into rows, or says why it cannot.
 *
 * Pure PHP, no WordPress: reading a file that somebody else wrote is the part
 * that has to be tested exhaustively, and it is testable without a database.
 * Nothing here touches products or writes anything — resolving SKUs and storing
 * costs is {@see \Oxysoft\OxyProfit\Service\CostImportService}'s job.
 *
 * The rules follow docs/security.md section 5 and docs/cost-import.md.
 */
final class CostCsvParser {

	/**
	 * Columns the file may contain. Anything else is refused.
	 *
	 * Refused, not ignored: a column the importer silently drops is a column the
	 * merchant believes was applied.
	 *
	 * @var list<string>
	 */
	private const KNOWN_COLUMNS = array(
		'sku',
		'product_id',
		'variation_id',
		'cost',
		'cost_type',
		'currency',
		'effective_from',
	);

	/**
	 * Largest file accepted, in bytes.
	 */
	public const MAX_BYTES = 5242880;

	/**
	 * Most data rows accepted in one file.
	 */
	public const MAX_ROWS = 5000;

	/**
	 * Delimiters recognised, in preference order on a tie.
	 *
	 * @var list<string>
	 */
	private const DELIMITERS = array( ',', ';', "\t" );

	/**
	 * Read a file.
	 *
	 * @param string $contents         Raw file contents.
	 * @param string $default_currency Currency for rows that do not name one.
	 * @param string $default_date     Date for rows that do not name one, "Y-m-d".
	 * @return ParsedCostFile
	 */
	public static function parse( string $contents, string $default_currency, string $default_date ): ParsedCostFile {
		if ( '' === trim( $contents ) ) {
			return new ParsedCostFile( array(), 'The file is empty.' );
		}

		if ( strlen( $contents ) > self::MAX_BYTES ) {
			return new ParsedCostFile(
				array(),
				sprintf(
					'The file is larger than %d MB. Split it and import the parts.',
					(int) ( self::MAX_BYTES / 1048576 )
				)
			);
		}

		$contents = self::to_utf8( $contents );

		$handle = fopen( 'php://temp', 'r+' );

		if ( false === $handle ) {
			return new ParsedCostFile( array(), 'The file could not be opened for reading.' );
		}

		fwrite( $handle, $contents );
		rewind( $handle );

		$delimiter = self::sniff_delimiter( $contents );

		// fgetcsv rather than str_getcsv line by line: a quoted product name may
		// legitimately contain a newline, and splitting on newlines first would
		// tear that row in half.
		$header = fgetcsv( $handle, 0, $delimiter, '"', '' );

		if ( ! is_array( $header ) ) {
			fclose( $handle );

			return new ParsedCostFile( array(), 'The first line could not be read as CSV.' );
		}

		$columns = self::normalise_header( $header );
		$problem = self::header_problem( $columns );

		if ( '' !== $problem ) {
			fclose( $handle );

			return new ParsedCostFile( array(), $problem, $delimiter );
		}

		$rows = array();
		$seen = array();
		$line = 1;

		while ( true ) {
			$values = fgetcsv( $handle, 0, $delimiter, '"', '' );

			if ( ! is_array( $values ) ) {
				break;
			}

			++$line;

			// fgetcsv reports a blank line as a single null field.
			if ( array( null ) === $values || '' === trim( implode( '', array_map( 'strval', $values ) ) ) ) {
				continue;
			}

			if ( count( $rows ) >= self::MAX_ROWS ) {
				fclose( $handle );

				return new ParsedCostFile(
					array(),
					sprintf( 'The file has more than %d rows. Split it and import the parts.', self::MAX_ROWS ),
					$delimiter
				);
			}

			$row = self::row( $columns, $values, $line, $default_currency, $default_date );

			// A cost file that names the same product twice for the same date is
			// telling two stories. Applying the last one silently is how a
			// merchant ends up with a cost nobody meant to set.
			$key = strtolower( $row->identifier() ) . '|' . $row->variation_id . '|' . $row->cost_type . '|' . $row->effective_from;

			if ( isset( $seen[ $key ] ) ) {
				$row = $row->with_error( sprintf( 'the same product, cost type and date already appear on line %d', $seen[ $key ] ) );
			} else {
				$seen[ $key ] = $line;
			}

			$rows[] = $row;
		}

		fclose( $handle );

		if ( array() === $rows ) {
			return new ParsedCostFile( array(), 'The file has a header but no rows.', $delimiter );
		}

		return new ParsedCostFile( $rows, '', $delimiter );
	}

	/**
	 * The header this parser writes, and reads back.
	 *
	 * @return list<string>
	 */
	public static function template_header(): array {
		return array( 'sku', 'product_id', 'variation_id', 'cost_type', 'cost', 'currency', 'effective_from' );
	}

	/**
	 * Normalise a header row to lower-case names, keyed by position.
	 *
	 * @param list<string|null> $header Raw first row.
	 * @return array<int, string>
	 */
	private static function normalise_header( array $header ): array {
		$columns = array();

		foreach ( $header as $index => $name ) {
			$clean = strtolower( trim( (string) $name ) );
			$clean = ltrim( $clean, "\xEF\xBB\xBF" );
			// Tolerate the headers a spreadsheet produces from ours: "Cost type",
			// "cost-type" and "cost_type" are the same column to a human.
			$clean = (string) preg_replace( '/[\s-]+/', '_', $clean );

			$columns[ (int) $index ] = $clean;
		}

		return $columns;
	}

	/**
	 * What is wrong with the header, or an empty string.
	 *
	 * @param array<int, string> $columns Normalised header.
	 * @return string
	 */
	private static function header_problem( array $columns ): string {
		$named = array_values( array_filter( $columns, static fn ( string $name ): bool => '' !== $name ) );

		if ( array() === $named ) {
			return 'The first line does not name any columns.';
		}

		$unknown = array_values( array_diff( $named, self::KNOWN_COLUMNS ) );

		if ( array() !== $unknown ) {
			return sprintf(
				'Unknown column(s): %s. Accepted columns are: %s.',
				implode( ', ', $unknown ),
				implode( ', ', self::KNOWN_COLUMNS )
			);
		}

		$duplicates = array_values(
			array_unique(
				array_diff_assoc( $named, array_unique( $named ) )
			)
		);

		if ( array() !== $duplicates ) {
			return sprintf( 'The column %s appears more than once.', implode( ', ', $duplicates ) );
		}

		if ( ! in_array( 'sku', $named, true ) && ! in_array( 'product_id', $named, true ) ) {
			return 'The file needs a sku column or a product_id column.';
		}

		if ( ! in_array( 'cost', $named, true ) ) {
			return 'The file needs a cost column.';
		}

		return '';
	}

	/**
	 * Build one row.
	 *
	 * @param array<int, string> $columns          Normalised header.
	 * @param list<string|null>  $values           Raw values.
	 * @param int                $line             Line number.
	 * @param string             $default_currency Currency for rows that do not name one.
	 * @param string             $default_date     Date for rows that do not name one.
	 * @return CostImportRow
	 */
	private static function row(
		array $columns,
		array $values,
		int $line,
		string $default_currency,
		string $default_date
	): CostImportRow {
		$field = array();

		foreach ( $columns as $index => $name ) {
			if ( '' === $name ) {
				continue;
			}

			$field[ $name ] = trim( (string) ( $values[ $index ] ?? '' ) );
		}

		$errors = array();

		$sku        = $field['sku'] ?? '';
		$product_id = 0;

		if ( isset( $field['product_id'] ) && '' !== $field['product_id'] ) {
			if ( 1 === preg_match( '/^\d+$/', $field['product_id'] ) ) {
				// A zero means "this row identifies by SKU", which is what the
				// exported template writes in the column it did not need.
				$product_id = (int) $field['product_id'];
			} else {
				$errors[] = sprintf( 'product_id "%s" is not a product id', $field['product_id'] );
			}
		}

		if ( '' === $sku && 0 === $product_id ) {
			$errors[] = 'no sku and no product_id';
		}

		$variation_id = 0;

		if ( isset( $field['variation_id'] ) && '' !== $field['variation_id'] ) {
			if ( 1 === preg_match( '/^\d+$/', $field['variation_id'] ) ) {
				$variation_id = (int) $field['variation_id'];
			} else {
				$errors[] = sprintf( 'variation_id "%s" is not an id', $field['variation_id'] );
			}
		}

		$cost_type = strtolower( $field['cost_type'] ?? '' );

		if ( '' === $cost_type ) {
			$cost_type = CostType::COGS->value;
		} elseif ( null === CostType::tryFrom( $cost_type ) ) {
			$errors[]  = sprintf(
				'cost_type "%s" is not one of: %s',
				$cost_type,
				implode( ', ', array_map( static fn ( CostType $t ): string => $t->value, CostType::cases() ) )
			);
			$cost_type = CostType::COGS->value;
		}

		$amount = self::amount( $field['cost'] ?? '', $errors );

		$currency = strtoupper( $field['currency'] ?? '' );

		if ( '' === $currency ) {
			$currency = strtoupper( $default_currency );
		} elseif ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			$errors[] = sprintf( 'currency "%s" is not a three-letter code', $currency );
		}

		$date = $field['effective_from'] ?? '';

		if ( '' === $date ) {
			$date = $default_date;
		} elseif ( ! self::is_date( $date ) ) {
			$errors[] = sprintf( 'effective_from "%s" is not a date in the form YYYY-MM-DD', $date );
			$date     = $default_date;
		}

		return new CostImportRow(
			$line,
			$sku,
			$product_id,
			$variation_id,
			$cost_type,
			$amount,
			$currency,
			$date,
			$errors
		);
	}

	/**
	 * Validate and canonicalise an amount.
	 *
	 * Deliberately stricter than {@see \Oxysoft\OxyProfit\Domain\Money::from_decimal_string()}:
	 * that method is asked to make sense of whatever a human typed into one field,
	 * while this one is reading hundreds of rows nobody will check afterwards. The
	 * one shape it refuses outright is a lone comma with three digits behind it —
	 * "1,234" is 1.234 to a German and 1234 to an American, and a thousandfold
	 * cost error would go unnoticed until the margins looked odd months later.
	 *
	 * @param string       $raw    Raw cell.
	 * @param list<string> $errors Errors collected so far, appended to by reference.
	 * @return string Canonical decimal string, or an empty string when invalid.
	 */
	private static function amount( string $raw, array &$errors ): string {
		$value = preg_replace( '/[\s\x{00A0}\x{202F}]/u', '', trim( $raw ) ) ?? '';

		// An empty cost is not a mistake, it is silence: leave this product as it
		// is. The exported template says exactly this on every product that has
		// no cost yet, and a template that cannot be uploaded again unchanged is
		// not a template. The importer counts these rows and says how many.
		if ( '' === $value ) {
			return '';
		}

		// Both separators present: the rightmost one is the decimal mark and the
		// other is a thousands separator. That much is unambiguous in every
		// convention, so it is normalised rather than refused.
		$last_comma = strrpos( $value, ',' );
		$last_dot   = strrpos( $value, '.' );

		if ( false !== $last_comma && false !== $last_dot ) {
			$value = $last_comma > $last_dot
				? str_replace( ',', '.', str_replace( '.', '', $value ) )
				: str_replace( ',', '', $value );
		} elseif ( 1 === preg_match( '/^[+-]?[1-9]\d{0,2},\d{3}$/', $value ) ) {
			// A lone comma with exactly three digits behind it, and an integer
			// part that could be a thousands group. The dot is the decimal mark
			// this plugin writes and reads everywhere else, so a dot is taken at
			// face value; a comma in this one shape is not.
			$errors[] = sprintf(
				'cost "%s" could mean either %s or %s — write it without a thousands separator',
				$raw,
				str_replace( ',', '.', $value ),
				str_replace( ',', '', $value )
			);

			return '';
		}

		// One decimal separator, either kind, and nothing else.
		if ( 1 !== preg_match( '/^(?<sign>[+-]?)(?<int>\d+)(?:[.,](?<frac>\d+))?$/', $value, $matches ) ) {
			$errors[] = sprintf( 'cost "%s" is not a number', $raw );

			return '';
		}

		if ( '-' === $matches['sign'] ) {
			$errors[] = sprintf( 'cost "%s" is negative; a cost is what you paid, not a discount', $raw );

			return '';
		}

		if ( strlen( $matches['int'] ) > 12 ) {
			$errors[] = sprintf( 'cost "%s" is implausibly large', $raw );

			return '';
		}

		$fraction = $matches['frac'] ?? '';

		return '' === $fraction ? $matches['int'] : $matches['int'] . '.' . $fraction;
	}

	/**
	 * Whether a string is a real calendar date.
	 *
	 * @param string $value Candidate.
	 * @return bool
	 */
	private static function is_date( string $value ): bool {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) ) {
			return false;
		}

		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * Which delimiter the file uses.
	 *
	 * Counted on the header line only: it is the one line whose content this
	 * parser knows, and a product name full of commas cannot skew it.
	 *
	 * @param string $contents File contents.
	 * @return string
	 */
	private static function sniff_delimiter( string $contents ): string {
		$first = strtok( $contents, "\r\n" );
		$first = false === $first ? '' : $first;

		$best  = ',';
		$count = 0;

		foreach ( self::DELIMITERS as $candidate ) {
			$found = substr_count( $first, $candidate );

			if ( $found > $count ) {
				$best  = $candidate;
				$count = $found;
			}
		}

		return $best;
	}

	/**
	 * Strip a byte order mark and make sure the text is UTF-8.
	 *
	 * A file exported from Excel on an Italian machine is very often
	 * Windows-1252, and «Caffè» arriving as «Caff?» in a product name is the
	 * least of it: an invalid byte sequence can make a comparison fail silently.
	 *
	 * @param string $contents Raw contents.
	 * @return string
	 */
	private static function to_utf8( string $contents ): string {
		if ( str_starts_with( $contents, "\xEF\xBB\xBF" ) ) {
			$contents = substr( $contents, 3 );
		}

		if ( ! function_exists( 'mb_check_encoding' ) || mb_check_encoding( $contents, 'UTF-8' ) ) {
			return $contents;
		}

		$converted = mb_convert_encoding( $contents, 'UTF-8', 'Windows-1252' );

		return is_string( $converted ) ? $converted : $contents;
	}
}
