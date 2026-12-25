<?php
/**
 * One line of a cost file, after parsing.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Import;

/**
 * What a single row asked for, and what was wrong with it.
 *
 * A row carries its own problems rather than throwing: a merchant with 800
 * products wants to be told about all thirty bad lines at once, not about the
 * first one thirty times.
 */
final class CostImportRow {

	/**
	 * Build a parsed row.
	 *
	 * @param int          $line           Line number in the file, header included.
	 * @param string       $sku            SKU as written, empty when the file identifies by id.
	 * @param int          $product_id     Product id as written, 0 when the file identifies by SKU.
	 * @param int          $variation_id   Variation id, 0 when none.
	 * @param string       $cost_type      Cost type value.
	 * @param string       $amount         Canonical decimal string, "12.50".
	 * @param string       $currency       ISO 4217 code.
	 * @param string       $effective_from Start date, "Y-m-d".
	 * @param list<string> $errors         What is wrong with this row.
	 */
	public function __construct(
		public readonly int $line,
		public readonly string $sku,
		public readonly int $product_id,
		public readonly int $variation_id,
		public readonly string $cost_type,
		public readonly string $amount,
		public readonly string $currency,
		public readonly string $effective_from,
		public readonly array $errors = array()
	) {
	}

	/**
	 * Whether this row can be applied.
	 *
	 * @return bool
	 */
	public function is_valid(): bool {
		return array() === $this->errors;
	}

	/**
	 * How the row names its product, for a message.
	 *
	 * @return string
	 */
	public function identifier(): string {
		if ( '' !== $this->sku ) {
			return $this->sku;
		}

		return $this->variation_id > 0
			? sprintf( '#%d/%d', $this->product_id, $this->variation_id )
			: sprintf( '#%d', $this->product_id );
	}

	/**
	 * The same row with another problem recorded.
	 *
	 * @param string $error What is wrong.
	 * @return self
	 */
	public function with_error( string $error ): self {
		return new self(
			$this->line,
			$this->sku,
			$this->product_id,
			$this->variation_id,
			$this->cost_type,
			$this->amount,
			$this->currency,
			$this->effective_from,
			array_merge( $this->errors, array( $error ) )
		);
	}
}
