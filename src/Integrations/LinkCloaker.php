<?php
/**
 * Bridge to the Bignall Offer Links plugin (called Offer Link Cloaker before 0.7.0, and Affiliate
 * Link Cloaker before that), which stores the links ads point to.
 *
 * Ads link to the cloaked URL with a sub-ID of "adn-{ad ID}", so the cloaker's click log also
 * records which ad each click came from. Uses the cloaker's public functions if it has them, else
 * its Links class. Everything degrades to "not available" without the cloaker.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Integrations;

use AdNetwork\Features;

final class LinkCloaker {

	/** Its Links class and shortcode, by the constant it sets while it's running: newest name first. */
	private const NAMES = array(
		'BIGNALL_OL_FILE' => array( '\\BignallOL\\Links', 'bignall_ol_link' ),
		'ALC_FILE'        => array( '\\AffLinkCloaker\\Links', 'alc_link' ),
	);

	/** The active cloaker's Links class, or ''. */
	private static function linksClass(): string {
		foreach ( self::NAMES as $constant => $names ) {
			if ( defined( $constant ) && class_exists( $names[0] ) ) {
				return $names[0];
			}
		}
		return '';
	}

	/** The shortcode for one of its links: the active cloaker's, or the current name without one. */
	public static function shortcode(): string {
		foreach ( self::NAMES as $names ) {
			if ( self::linksClass() === $names[0] ) {
				return $names[1];
			}
		}
		return self::NAMES['BIGNALL_OL_FILE'][1];
	}

	/** Whether the cloaker's public functions are loaded. */
	public static function hasApi(): bool {
		return function_exists( 'alc_api_version' );
	}

	/** Whether ads may use cloaked links: the feature is on and the cloaker is active. */
	public static function enabled(): bool {
		return Features::on( Features::LINK_CLOAKER ) && self::available();
	}

	public static function available(): bool {
		return ( self::hasApi() || '' !== self::linksClass() ) && post_type_exists( self::postType() );
	}

	public static function postType(): string {
		if ( self::hasApi() ) {
			return alc_link_post_type();
		}
		$class = self::linksClass();
		return '' !== $class ? (string) constant( $class . '::POST_TYPE' ) : 'bignall_ol_link';
	}

	/** Cloaked URL for a link, or '' if the link is gone or unpublished. */
	public static function url( int $link_id, string $subid = '' ): string {
		if ( self::hasApi() ) {
			return alc_cloaked_url( $link_id, $subid );
		}
		if ( ! self::available() || 'publish' !== get_post_status( $link_id ) ) {
			return '';
		}
		return (string) call_user_func( array( self::linksClass(), 'cloakedUrl' ), $link_id, $subid );
	}

	/** Whether the affiliate network says the link no longer pays. */
	public static function isDead( int $link_id ): bool {
		if ( self::hasApi() ) {
			return alc_link_is_dead( $link_id );
		}
		return self::available() && (bool) call_user_func( array( self::linksClass(), 'isDead' ), $link_id );
	}

	/**
	 * Published links, for choosing one in the ad editor.
	 *
	 * @param int $current The ad's link: always listed while it exists, even if it's no longer
	 *                     published, so that saving the ad doesn't drop it.
	 * @return array<int, string> Link ID => title.
	 */
	public static function choices( int $current = 0 ): array {
		$out = self::published();
		if ( $current && ! isset( $out[ $current ] ) && self::available() && get_post_type( $current ) === self::postType() ) {
			/* translators: %s: link name */
			$out = array( $current => sprintf( __( '%s (not published)', 'ad-network' ), self::title( $current ) ) ) + $out;
		}
		return $out;
	}

	/** @return array<int, string> Link ID => title, by title. */
	private static function published(): array {
		if ( self::hasApi() ) {
			return alc_get_links();
		}
		if ( ! self::available() ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'              => self::postType(),
				'post_status'            => 'publish',
				'numberposts'            => -1,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'suppress_filters'       => true,
				// Only titles are needed, and there can be many links.
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$out = array();
		foreach ( $posts as $post ) {
			$out[ $post->ID ] = self::title( $post->ID );
		}
		return $out;
	}

	private static function title( int $link_id ): string {
		return html_entity_decode( get_the_title( $link_id ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Redirects the cloaker recorded for each ad between two UTC datetimes. These count every
	 * click that reached the cloaked link, including ones our own tracking can't see (no JS,
	 * opened from a copied link). Needs the cloaker's API; [] without it.
	 *
	 * @return array<int, int> Ad ID => clicks.
	 */
	public static function clicksByAd( string $since, string $until ): array {
		if ( ! self::hasApi() ) {
			return array();
		}
		$out = array();
		foreach ( alc_click_counts( array( 'subid_prefix' => 'adn-', 'since' => $since, 'until' => $until, 'group_by' => array( 'subid' ) ) ) as $row ) {
			if ( preg_match( '/^adn-(\d+)$/', (string) ( $row['subid'] ?? '' ), $m ) ) {
				$out[ (int) $m[1] ] = ( $out[ (int) $m[1] ] ?? 0 ) + (int) $row['clicks'];
			}
		}
		return $out;
	}

	public static function editUrl( int $link_id ): string {
		return (string) get_edit_post_link( $link_id, 'raw' );
	}

	public static function addUrl(): string {
		return admin_url( 'post-new.php?post_type=' . self::postType() );
	}
}
