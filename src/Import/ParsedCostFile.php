<?php
/**
 * The outcome of reading a cost file.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Import;

/**
 * Either a file that could be read, or the reason it could not.
 *
 * A fatal error means nothing in the file is usable — the header was wrong, the
 * file was too big, it was not a CSV. Row-level problems live on the rows.
 */
final class ParsedCostFile {

	/**
	 * Build a result.
	 *
	 * @param list<CostImportRow> $rows      Parsed rows, valid and invalid.
	 * @param string              $error     Fatal problem, empty when there is none.
	 * @param string              $delimiter Delimiter the file turned out to use.
	 */
	public function __construct(
		public readonly array $rows = array(),
		public readonly string $error = '',
		public readonly string $delimiter = ','
	) {
	}

	/**
	 * Whether the file could not be read at all.
	 *
	 * @return bool
	 */
	public function failed(): bool {
		return '' !== $this->error;
	}

	/**
	 * Rows that can be applied.
	 *
	 * @return list<CostImportRow>
	 */
	public function valid_rows(): array {
		return array_values( array_filter( $this->rows, static fn ( CostImportRow $row ): bool => $row->is_valid() ) );
	}

	/**
	 * Rows that cannot.
	 *
	 * @return list<CostImportRow>
	 */
	public function invalid_rows(): array {
		return array_values( array_filter( $this->rows, static fn ( CostImportRow $row ): bool => ! $row->is_valid() ) );
	}
}
