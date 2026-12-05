<?php
/**
 * Ads mixed into content source lists: an ad spot after every N items.
 *
 * Works on the finished HTML of any source's list, Ad Network's own looks or a plugin's markup:
 * it finds the first <ul> or <ol>, counts its own items (not those of lists nested inside them)
 * and adds <li class="adn-list-ad"> with an ad spot after every Nth one. Never after the last
 * item. The spots are filled in the browser like any other, so page caches don't fix the ad.
 *
 * Settings: each source's under Ads → Settings → Content sources (ads_every, ads_category,
 * ads_size), which a spot can override with the same names as args, e.g.
 * [adn_slot source="home-posts" ads_every="4" ads_category="in-list" ads_size="medium_rectangle"]
 * or ads_every="0" for none.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sources;

use AdNetwork\Serving\Slot;

final class ListAds {

	/** Most items between ads that can be set. */
	public const MAX_EVERY = 50;

	/** Placement name sent with these spots (for stats, when tracking is on). */
	public const PLACEMENT = 'list';

	/**
	 * Clean ad settings: after every N items (0 = none), an ad category slug and a size key.
	 *
	 * @param array<string, mixed> $raw Settings or args.
	 * @return array{ads_every: int, ads_category: string, ads_size: string}
	 */
	public static function clean( array $raw ): array {
		return array(
			'ads_every'    => max( 0, min( self::MAX_EVERY, (int) ( $raw['ads_every'] ?? 0 ) ) ),
			'ads_category' => substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) ( $raw['ads_category'] ?? '' ) ) ), 0, 200 ),
			'ads_size'     => substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) ( $raw['ads_size'] ?? '' ) ) ), 0, 40 ),
		);
	}

	/**
	 * Whether args carry any ad setting (a spot overriding its source's).
	 *
	 * @param array<string, mixed> $raw Args.
	 */
	public static function overrides( array $raw ): bool {
		return isset( $raw['ads_every'] ) || isset( $raw['ads_category'] ) || isset( $raw['ads_size'] );
	}

	/**
	 * Add ad spots to a list.
	 *
	 * @param array{ads_every: int, ads_category: string, ads_size: string} $ads Settings.
	 */
	public static function insert( string $html, array $ads ): string {
		if ( $ads['ads_every'] < 1 || '' === $html ) {
			return $html;
		}
		$spot = Slot::fromArgs(
			array(
				'placement' => self::PLACEMENT,
				'category'  => $ads['ads_category'],
				'size'      => $ads['ads_size'],
			)
		);
		if ( '' === $spot ) {
			return $html; // Nothing that could be shown (no size or category, or the size is off).
		}
		return self::insertAt( $html, $ads['ads_every'], static fn (): string => '<li class="adn-list-ad">' . $spot . '</li>' );
	}

	/**
	 * Add markup after every Nth item of the first list in some HTML (never after the last).
	 *
	 * @param callable(): string $item Markup for one inserted item.
	 */
	public static function insertAt( string $html, int $every, callable $item ): string {
		$after = self::positions( $html, $every );
		for ( $i = count( $after ) - 1; $i >= 0; $i-- ) {
			$html = substr( $html, 0, $after[ $i ] ) . $item() . substr( $html, $after[ $i ] );
		}
		return $html;
	}

	/**
	 * Byte offsets just after every Nth item of the first <ul>/<ol>, not counting the last item.
	 *
	 * @return list<int>
	 */
	public static function positions( string $html, int $every ): array {
		if ( $every < 1 || ! preg_match_all( '#<(/?)(ul|ol|li)\b[^>]*>#i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$stack  = array();
		$target = 0; // Depth of the first list, once found.
		$ends   = array();
		foreach ( $tags as $tag ) {
			$name = strtolower( $tag[2][0] );
			if ( '' === $tag[1][0] ) {
				$stack[] = $name;
				if ( 0 === $target && 'li' !== $name ) {
					$target = count( $stack );
				}
				continue;
			}
			// A closing tag: close back to its opening one.
			$at = array_search( $name, array_reverse( $stack, true ), true );
			if ( false === $at ) {
				continue;
			}
			$stack = array_slice( $stack, 0, (int) $at );
			if ( 0 === $target ) {
				continue;
			}
			if ( 'li' === $name && count( $stack ) === $target ) {
				$ends[] = $tag[0][1] + strlen( $tag[0][0] );
			} elseif ( 'li' !== $name && count( $stack ) === $target - 1 ) {
				break; // The first list is done.
			}
		}
		$out = array();
		foreach ( $ends as $index => $offset ) {
			$n = $index + 1;
			if ( 0 === $n % $every && $n < count( $ends ) ) {
				$out[] = $offset;
			}
		}
		return $out;
	}
}
