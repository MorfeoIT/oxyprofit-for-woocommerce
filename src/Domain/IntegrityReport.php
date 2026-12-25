<?php
/**
 * Whether the figures still add up.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

namespace Oxysoft\OxyProfit\Domain;

/**
 * The result of asking every invariant whether it still holds.
 *
 * A plugin that computes money has to be able to answer "is this right?" with
 * something better than an opinion. Each check knows what it compared, whether
 * it agreed, how many rows disagreed and which ones — so a merchant, or a
 * support request, gets a list of order numbers instead of a feeling.
 *
 * Severity is deliberately separate from failure. An order carrying a missing
 * cost is not a broken invariant: the figures are consistent, they are simply an
 * upper bound, and calling that "corrupt" would teach people to ignore the
 * report.
 *
 * Pure PHP: the assembling and the reading are testable without a database.
 */
final class IntegrityReport {

	/**
	 * Something that must never happen has happened.
	 */
	public const BROKEN = 'broken';

	/**
	 * Nothing is inconsistent, but the figures are not the whole story.
	 */
	public const CAVEAT = 'caveat';

	/**
	 * Build a report.
	 *
	 * @param list<array<string, mixed>> $checks Checks, in the order they ran.
	 */
	private function __construct( private readonly array $checks ) {
	}

	/**
	 * Start an empty report.
	 *
	 * @return self
	 */
	public static function start(): self {
		return new self( array() );
	}

	/**
	 * Add the outcome of one check.
	 *
	 * @param string       $name     Machine name of the check.
	 * @param bool         $passed   Whether it held.
	 * @param int          $affected How many rows disagreed.
	 * @param list<string> $sample   A few of them, for a person to go and look at.
	 * @param string       $severity BROKEN or CAVEAT.
	 * @param string       $detail   Anything worth saying in one line.
	 * @return self
	 */
	public function with(
		string $name,
		bool $passed,
		int $affected = 0,
		array $sample = array(),
		string $severity = self::BROKEN,
		string $detail = ''
	): self {
		return new self(
			array_merge(
				$this->checks,
				array(
					array(
						'name'     => $name,
						'passed'   => $passed,
						'affected' => max( 0, $affected ),
						'sample'   => array_slice( $sample, 0, 10 ),
						'severity' => self::CAVEAT === $severity ? self::CAVEAT : self::BROKEN,
						'detail'   => $detail,
					),
				)
			)
		);
	}

	/**
	 * Every check, passed or not.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function checks(): array {
		return $this->checks;
	}

	/**
	 * The checks that failed.
	 *
	 * @param string|null $severity Only this severity, or null for all.
	 * @return list<array<string, mixed>>
	 */
	public function failures( ?string $severity = null ): array {
		return array_values(
			array_filter(
				$this->checks,
				static function ( array $check ) use ( $severity ): bool {
					if ( true === $check['passed'] ) {
						return false;
					}

					return null === $severity || $check['severity'] === $severity;
				}
			)
		);
	}

	/**
	 * Whether every invariant holds.
	 *
	 * Caveats do not make a store unhealthy: the figures agree with each other,
	 * they simply do not know everything.
	 *
	 * @return bool
	 */
	public function is_healthy(): bool {
		return array() === $this->failures( self::BROKEN );
	}

	/**
	 * Whether there is anything at all to say.
	 *
	 * @return bool
	 */
	public function is_clean(): bool {
		return array() === $this->failures();
	}

	/**
	 * How many rows are affected across the broken checks.
	 *
	 * @return int
	 */
	public function affected(): int {
		$total = 0;

		foreach ( $this->failures( self::BROKEN ) as $check ) {
			$total += (int) $check['affected'];
		}

		return $total;
	}

	/**
	 * The report as plain data, for the REST route.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'healthy'  => $this->is_healthy(),
			'clean'    => $this->is_clean(),
			'affected' => $this->affected(),
			'checks'   => $this->checks,
		);
	}
}
