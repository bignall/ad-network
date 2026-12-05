<?php
/**
 * Picks ads for slots: weighted random (by star rating), never the same ad twice on one page.
 *
 * A slot asks for a size, a category, or both. Size "any" (or "") accepts every size; an empty
 * category accepts every ad. An ad can have several sizes, some more than once (versions): it fits
 * a slot if it has the slot's size, and shows one of its versions of that size at random (an "any
 * size" slot: one of all its versions). Once an ad is on the page, other slots pick other ads,
 * whatever their size.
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
	 * @param list<array{id: int, sizes: list<string>, creatives?: list<array{id: string, size: string}>, weight: int, categories?: list<string>}> $ads Servable ads.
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
	 * @return array<string, array{ad: int, size: string, creative: string}|null> Slot ID => the ad, and the size and version to show.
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
			$pick = $this->pick( $candidates );
			if ( null === $pick ) {
				$out[ $slot_id ] = null;
				continue;
			}
			$used[ $pick ]   = true;
			$out[ $slot_id ] = array( 'ad' => $pick ) + $this->versionFor( $candidates, $pick, $size );
		}
		return $out;
	}

	/**
	 * Whether an ad fits a slot's size and category.
	 *
	 * @param array{id: int, sizes: list<string>, weight: int, categories?: list<string>} $ad
	 */
	public static function matches( array $ad, string $size, string $category ): bool {
		if ( '' !== $size && self::ANY_SIZE !== $size && ! in_array( $size, $ad['sizes'], true ) ) {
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
	 * @param list<array{id: int, sizes: list<string>, weight: int}> $candidates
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

	/**
	 * The version to show a picked ad in: one of its versions of the slot's size at random (any of
	 * its versions for an "any size" slot).
	 *
	 * @param list<array{id: int, sizes: list<string>, creatives?: list<array{id: string, size: string}>, weight: int}> $candidates
	 * @return array{size: string, creative: string}
	 */
	private function versionFor( array $candidates, int $ad_id, string $size ): array {
		$any = '' === $size || self::ANY_SIZE === $size;
		foreach ( $candidates as $ad ) {
			if ( (int) $ad['id'] !== $ad_id ) {
				continue;
			}
			// Ads given without versions: one per size, id "".
			$versions = $ad['creatives'] ?? array_map( static fn ( string $s ): array => array( 'id' => '', 'size' => $s ), $ad['sizes'] );
			$versions = array_values( array_filter( $versions, static fn ( array $v ): bool => $any || $v['size'] === $size ) );
			if ( ! $versions ) {
				break;
			}
			$v = $versions[ count( $versions ) > 1 ? ( $this->random )( 0, count( $versions ) - 1 ) : 0 ];
			return array(
				'size'     => $v['size'],
				'creative' => $v['id'],
			);
		}
		return array(
			'size'     => $any ? '' : $size,
			'creative' => '',
		);
	}
}
