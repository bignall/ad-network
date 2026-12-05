<?php
/**
 * Picks ads for slots: weighted random (by star rating), never the same ad twice on one page.
 *
 * A slot asks for a size, a category, or both. Size "any" (or "") accepts every size; an empty
 * category accepts every ad.
 *
 * Pure logic with no WordPress calls, so it is unit-tested directly.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Serving;

final class Selector {

	/** Slot size that accepts ads of every size. */
	public const ANY_SIZE = 'any';

	/** Slot category that accepts every ad (used when a spot's category doesn't exist). */
	public const ALL_ADS = '*';

	/** @var callable(int, int): int */
	private $random;

	/**
	 * @param list<array{id: int, size: string, weight: int, categories?: list<string>}> $ads Servable ads.
	 * @param callable(int, int): int|null                    $random Random integer in [min, max]; random_int by default.
	 */
	public function __construct( private array $ads, ?callable $random = null ) {
		$this->random = $random ?? 'random_int';
	}

	/**
	 * Fill slots in order. A slot with no eligible ad left gets null.
	 *
	 * @param array<string, string|array{size?: string, category?: string}> $slots   Slot ID => size key, or size and category.
	 * @param list<int>                                                      $exclude Ad IDs already on the page.
	 * @return array<string, int|null> Slot ID => ad ID.
	 */
	public function fill( array $slots, array $exclude = array() ): array {
		$used = array_fill_keys( $exclude, true );
		$out  = array();
		foreach ( $slots as $slot_id => $slot ) {
			$size       = is_array( $slot ) ? (string) ( $slot['size'] ?? '' ) : (string) $slot;
			$category   = is_array( $slot ) ? (string) ( $slot['category'] ?? '' ) : '';
			$candidates = array_values(
				array_filter(
					$this->ads,
					static fn ( array $ad ): bool => ! isset( $used[ $ad['id'] ] ) && self::matches( $ad, $size, $category )
				)
			);
			$pick              = $this->pick( $candidates );
			$out[ $slot_id ] = $pick;
			if ( null !== $pick ) {
				$used[ $pick ] = true;
			}
		}
		return $out;
	}

	/**
	 * Whether an ad fits a slot's size and category.
	 *
	 * @param array{id: int, size: string, weight: int, categories?: list<string>} $ad
	 */
	public static function matches( array $ad, string $size, string $category ): bool {
		if ( '' !== $size && self::ANY_SIZE !== $size && $ad['size'] !== $size ) {
			return false;
		}
		if ( '' !== $category && self::ALL_ADS !== $category && ! in_array( $category, $ad['categories'] ?? array(), true ) ) {
			return false;
		}
		// A slot must ask for something: a size or a category.
		return ( '' !== $size && self::ANY_SIZE !== $size ) || '' !== $category;
	}

	/**
	 * Weighted random choice.
	 *
	 * @param list<array{id: int, size: string, weight: int}> $candidates
	 */
	public function pick( array $candidates ): ?int {
		if ( ! $candidates ) {
			return null;
		}
		$total = 0;
		foreach ( $candidates as $ad ) {
			$total += max( 1, (int) $ad['weight'] );
		}
		$roll = ( $this->random )( 1, $total );
		foreach ( $candidates as $ad ) {
			$roll -= max( 1, (int) $ad['weight'] );
			if ( $roll <= 0 ) {
				return (int) $ad['id'];
			}
		}
		return (int) $candidates[ count( $candidates ) - 1 ]['id'];
	}
}
