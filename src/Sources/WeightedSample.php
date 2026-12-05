<?php
/**
 * Weighted random sampling without replacement, and recency weights.
 *
 * Pure logic with no WordPress calls, so it is unit-tested directly.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sources;

final class WeightedSample {

	/** @var callable(): float */
	private $random;

	/**
	 * @param callable(): float|null $random Random float in (0, 1); mt_rand-based by default.
	 */
	public function __construct( ?callable $random = null ) {
		$this->random = $random ?? static fn (): float => ( mt_rand( 1, mt_getrandmax() ) ) / ( mt_getrandmax() + 1 );
	}

	/**
	 * Pick up to $count keys, each at most once, with chances in proportion to their weights
	 * (Efraimidis–Spirakis: each key draws u^(1/w), the highest draws win).
	 *
	 * @param array<int|string, float> $weights Key => weight. Weights of 0 or less are never picked.
	 * @return list<int|string> Picked keys, highest draw first.
	 */
	public function pick( array $weights, int $count ): array {
		if ( $count < 1 ) {
			return array();
		}
		$draws = array();
		foreach ( $weights as $key => $weight ) {
			if ( $weight > 0 ) {
				$draws[ $key ] = ( ( $this->random )() ) ** ( 1 / $weight );
			}
		}
		arsort( $draws );
		return array_slice( array_keys( $draws ), 0, $count );
	}

	/**
	 * The same items in random order (Fisher–Yates), every order equally likely.
	 *
	 * @param list<int|string> $items Items.
	 * @return list<int|string>
	 */
	public function shuffle( array $items ): array {
		$items = array_values( $items );
		for ( $i = count( $items ) - 1; $i > 0; $i-- ) {
			$j = min( $i, (int) floor( ( $this->random )() * ( $i + 1 ) ) );
			if ( $j !== $i ) {
				$swap        = $items[ $i ];
				$items[ $i ] = $items[ $j ];
				$items[ $j ] = $swap;
			}
		}
		return $items;
	}

	/**
	 * How likely an item of a given age is to be picked, compared with a brand-new one: halves
	 * every $half_life days. A half-life of 0 makes every item equally likely.
	 *
	 * @param float $age_days  Age in days (negative counts as new).
	 * @param float $half_life Days for the chance to halve; 0 for no preference.
	 */
	public static function recency( float $age_days, float $half_life ): float {
		if ( $half_life <= 0 ) {
			return 1.0;
		}
		return 0.5 ** ( max( 0.0, $age_days ) / $half_life );
	}
}
