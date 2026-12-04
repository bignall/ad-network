<?php
/**
 * Optional parts of the plugin that are built but switched off for now.
 *
 * The first release is deliberately simple: categories, star ratings and random rotation. The
 * tracking/stats, To-do Hub and Affiliate Link Cloaker code stays in the plugin for later and can
 * be turned on by a developer with a constant in wp-config.php:
 *
 *   define( 'ADN_FEATURES', 'tracking,stats,todo,link_cloaker' );
 *
 * or with the `adn_features` filter in a must-use plugin (it runs while plugins load, so a filter
 * added by a normal plugin or a theme is too late).
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

final class Features {

	/** Record ads served, viewed and clicked (events and daily tables, hourly rollup). */
	public const TRACKING = 'tracking';

	/** Ads → Stats page, per-ad stats box and list columns. Needs tracking. */
	public const STATS = 'stats';

	/** Tasks in To-do Hub when ads need attention. */
	public const TODO = 'todo';

	/** Pick an Affiliate Link Cloaker link for an ad. */
	public const LINK_CLOAKER = 'link_cloaker';

	/** @var array<string, true>|null */
	private static ?array $on = null;

	public static function on( string $feature ): bool {
		if ( null === self::$on ) {
			self::$on = self::load();
		}
		if ( self::STATS === $feature && ! isset( self::$on[ self::TRACKING ] ) ) {
			return false;
		}
		return isset( self::$on[ $feature ] );
	}

	/** Forget the cached list (tests). */
	public static function reset(): void {
		self::$on = null;
	}

	/** @return array<string, true> */
	private static function load(): array {
		$list = defined( 'ADN_FEATURES' ) ? constant( 'ADN_FEATURES' ) : array();
		if ( is_string( $list ) ) {
			$list = explode( ',', $list );
		}
		/**
		 * Turn on optional features: tracking, stats, todo, link_cloaker.
		 *
		 * @param list<string> $list Features that are on.
		 */
		$list = function_exists( 'apply_filters' ) ? apply_filters( 'adn_features', (array) $list ) : (array) $list;
		$on   = array();
		foreach ( (array) $list as $feature ) {
			$feature = strtolower( trim( (string) $feature ) );
			if ( '' !== $feature ) {
				$on[ $feature ] = true;
			}
		}
		return $on;
	}
}
