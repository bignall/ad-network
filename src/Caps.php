<?php
/**
 * Frequency caps: how often one visitor may see an ad.
 *
 * An ad has up to MAX_RULES rules, each "at most N times per hour / day / week / month", counted
 * for the whole ad, for each of its sizes, or for each of its versions. Periods are rolling: "per
 * day" is the last 24 hours. A visitor sees an ad when at least half of it is on screen for a
 * second (the same rule the stats use for a view).
 *
 * The counts live in the visitor's browser: the loader remembers when it showed each capped ad
 * (localStorage, nothing else) and sends those times, as ages in seconds, with each request. So
 * nothing is stored on the server and caps work behind a page cache. A visitor who clears their
 * browser data starts again.
 *
 * Stored in meta _adn_caps:
 *
 *   [ { limit: 3, period: "day", per: "ad" }, { limit: 1, period: "hour", per: "size" } ]
 *
 * The checks here are pure logic, so they're unit-tested directly.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

final class Caps {

	public const META = '_adn_caps';

	/** Most rules one ad can have. */
	public const MAX_RULES = 10;

	/** Highest "at most N times". The loader keeps this many views per ad. */
	public const MAX_LIMIT = 100;

	public const PER_AD      = 'ad';
	public const PER_SIZE    = 'size';
	public const PER_VERSION = 'version';

	/** Period => its length in seconds. */
	public const PERIODS = array(
		'hour'  => HOUR_IN_SECONDS,
		'day'   => DAY_IN_SECONDS,
		'week'  => WEEK_IN_SECONDS,
		'month' => 30 * DAY_IN_SECONDS,
	);

	/**
	 * Period choices for the editor.
	 *
	 * @return array<string, string>
	 */
	public static function periodChoices(): array {
		return array(
			'hour'  => __( 'hour', 'ad-network' ),
			'day'   => __( 'day (24 hours)', 'ad-network' ),
			'week'  => __( 'week (7 days)', 'ad-network' ),
			'month' => __( 'month (30 days)', 'ad-network' ),
		);
	}

	/**
	 * "Counted" choices for the editor.
	 *
	 * @return array<string, string>
	 */
	public static function perChoices(): array {
		return array(
			self::PER_AD      => __( 'for the whole ad', 'ad-network' ),
			self::PER_SIZE    => __( 'for each size', 'ad-network' ),
			self::PER_VERSION => __( 'for each version', 'ad-network' ),
		);
	}

	/**
	 * An ad's rules.
	 *
	 * @return list<array{limit: int, period: string, per: string}>
	 */
	public static function get( int $ad_id ): array {
		$rows = get_post_meta( $ad_id, self::META, true );
		return is_array( $rows ) ? self::clean( $rows ) : array();
	}

	/**
	 * Save an ad's rules (none removes them).
	 *
	 * @param array<mixed> $rows Rules.
	 */
	public static function set( int $ad_id, array $rows ): void {
		$rows = self::clean( $rows );
		if ( $rows ) {
			update_post_meta( $ad_id, self::META, $rows );
		} else {
			delete_post_meta( $ad_id, self::META );
		}
	}

	/**
	 * Rules in a standard shape: a limit of 1–MAX_LIMIT, a known period and count, each rule once,
	 * at most MAX_RULES.
	 *
	 * @param array<mixed> $rows Rules.
	 * @return list<array{limit: int, period: string, per: string}>
	 */
	public static function clean( array $rows ): array {
		$out  = array();
		$seen = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || count( $out ) >= self::MAX_RULES ) {
				continue;
			}
			$limit  = (int) ( $row['limit'] ?? 0 );
			$period = (string) ( $row['period'] ?? '' );
			$per    = (string) ( $row['per'] ?? self::PER_AD );
			if ( $limit < 1 || ! isset( self::PERIODS[ $period ] ) || ! in_array( $per, array( self::PER_AD, self::PER_SIZE, self::PER_VERSION ), true ) ) {
				continue;
			}
			$rule = array(
				'limit'  => min( self::MAX_LIMIT, $limit ),
				'period' => $period,
				'per'    => $per,
			);
			$key  = implode( '|', $rule );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $rule;
		}
		return $out;
	}

	/**
	 * How far back the loader must remember an ad's views: its longest period, or 0 for no caps.
	 *
	 * @param list<array{limit: int, period: string, per: string}> $rules
	 */
	public static function window( array $rules ): int {
		$max = 0;
		foreach ( $rules as $rule ) {
			$max = max( $max, self::PERIODS[ $rule['period'] ] ?? 0 );
		}
		return $max;
	}

	/**
	 * The versions of an ad a visitor may still see.
	 *
	 * @param list<array{id: string, size: string}>                 $versions The ad's servable versions.
	 * @param list<array{limit: int, period: string, per: string}>  $rules    Its caps.
	 * @param list<array{age: int, size: string, version: string}>  $views    The visitor's views of it.
	 * @return list<array{id: string, size: string}>
	 */
	public static function allowed( array $versions, array $rules, array $views ): array {
		if ( ! $rules || ! $views ) {
			return $versions;
		}
		return array_values(
			array_filter(
				$versions,
				static function ( array $version ) use ( $rules, $views ): bool {
					foreach ( $rules as $rule ) {
						$period = self::PERIODS[ $rule['period'] ] ?? 0;
						$count  = 0;
						foreach ( $views as $view ) {
							if ( $view['age'] >= $period ) {
								continue;
							}
							if ( self::PER_SIZE === $rule['per'] && $view['size'] !== $version['size'] ) {
								continue;
							}
							if ( self::PER_VERSION === $rule['per'] && $view['version'] !== $version['id'] ) {
								continue;
							}
							++$count;
						}
						if ( $count >= $rule['limit'] ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/**
	 * The views a request carries, cleaned: ad ID => views. Each view is [age in seconds, size,
	 * version]. Views too old for any period, odd entries and anything past the limits are dropped.
	 *
	 * @param mixed $raw The request's "seen".
	 * @return array<int, list<array{age: int, size: string, version: string}>>
	 */
	public static function views( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$max = max( self::PERIODS );
		$out = array();
		foreach ( $raw as $ad_id => $views ) {
			$ad_id = (int) $ad_id;
			if ( $ad_id < 1 || ! is_array( $views ) || count( $out ) >= 500 ) {
				continue;
			}
			$clean = array();
			foreach ( array_slice( $views, -self::MAX_LIMIT ) as $view ) {
				if ( ! is_array( $view ) || ! is_numeric( $view[0] ?? null ) ) {
					continue;
				}
				$age = max( 0, (int) $view[0] );
				if ( $age >= $max ) {
					continue;
				}
				$clean[] = array(
					'age'     => $age,
					'size'    => is_string( $view[1] ?? null ) ? substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $view[1] ) ), 0, 40 ) : '',
					'version' => is_string( $view[2] ?? null ) ? substr( (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $view[2] ) ), 0, 16 ) : '',
				);
			}
			if ( $clean ) {
				$out[ $ad_id ] = $clean;
			}
		}
		return $out;
	}
}
