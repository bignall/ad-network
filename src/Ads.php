<?php
/**
 * The "Ad" post type: one ad in one or more sizes. Each size is an image (with alt text) or a piece
 * of HTML; the link, star rating and categories belong to the whole ad. A size can be used more
 * than once (three 250×250 images, say), and each entry is then a version shown in rotation.
 *
 * A spot of a size can show any ad that has that size, in one of its versions of that size at
 * random; an "any size" spot shows one of all its versions at random. Published ads are in
 * rotation; drafts are paused.
 *
 * The sizes are kept in one meta value, _adn_sizes. Each entry has an id that stays the same when
 * others are added, removed or reordered (for counting views of each version later):
 *
 *   [ { id: "3f9c1a2b", size: "leaderboard", type: "image", image_id: 12, alt: "...", html: "", third_party: 0 }, ... ]
 *
 * Ads saved before 0.13.0 kept one size in separate meta (_adn_size, _adn_type, ...): they're
 * converted on upgrade, and read as one-size ads until then.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

use AdNetwork\Integrations\LinkCloaker;
use AdNetwork\Tracking\Events;

final class Ads {

	public const POST_TYPE = 'adn_ad';

	public const TYPE_IMAGE = 'image';
	public const TYPE_HTML  = 'html';

	/** Ad categories: a slot can show only the ads in one category. */
	public const TAXONOMY = 'adn_category';

	/** Star rating: a 5-star ad is picked five times as often as a 1-star ad in the same slot. */
	public const MIN_RATING     = 1;
	public const MAX_RATING     = 5;
	public const DEFAULT_RATING = 3;

	/** Meta holding the ad's sizes (see above). */
	public const SIZES_META = '_adn_sizes';

	/** Most sizes one ad can have. */
	public const MAX_SIZES = 20;

	private const CACHE_KEY = 'adn_servable_v6';

	public const META = array(
		'size'        => '_adn_size',        // Size key, see Sizes.
		'type'        => '_adn_type',        // image | html.
		'image_id'    => '_adn_image_id',    // Attachment ID for image ads.
		'alt'         => '_adn_alt',         // Alt text for image ads.
		'html'        => '_adn_html',        // Markup for HTML ads.
		'link_id'     => '_adn_link_id',     // Affiliate Link Cloaker link ID.
		'url'         => '_adn_url',         // Direct destination, when no cloaked link is chosen.
		'rating'      => '_adn_rating',      // Stars, 1–5: the relative chance of being picked.
		'third_party' => '_adn_third_party', // 1 when the HTML carries scripts/iframes (e.g. AdSense).
	);

	public static function init(): void {
		add_action( 'init', array( self::class, 'register' ) );
		add_action( 'set_object_terms', array( self::class, 'onTermsSet' ), 10, 4 );
		add_action( 'edited_' . self::TAXONOMY, array( self::class, 'flushCache' ) );
		add_action( 'delete_' . self::TAXONOMY, array( self::class, 'flushCache' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( self::class, 'flushCache' ) );
		add_action( 'deleted_post', array( self::class, 'onDeleted' ), 10, 2 );
		add_action( 'transition_post_status', array( self::class, 'onTransition' ), 10, 3 );
		// Ads that use cloaked links stop being servable when the cloaker goes, and come back with it.
		add_action( 'activated_plugin', array( self::class, 'flushCache' ) );
		add_action( 'deactivated_plugin', array( self::class, 'flushCache' ) );
	}

	public static function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'               => __( 'Ads', 'ad-network' ),
					'singular_name'      => __( 'Ad', 'ad-network' ),
					'add_new'            => __( 'Add Ad', 'ad-network' ),
					'add_new_item'       => __( 'Add Ad', 'ad-network' ),
					'edit_item'          => __( 'Edit Ad', 'ad-network' ),
					'search_items'       => __( 'Search Ads', 'ad-network' ),
					'not_found'          => __( 'No ads found.', 'ad-network' ),
					'not_found_in_trash' => __( 'No ads found in Trash.', 'ad-network' ),
					'all_items'          => __( 'All Ads', 'ad-network' ),
					'menu_name'          => __( 'Ads', 'ad-network' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => true,
				'show_in_rest'    => false,
				'menu_icon'       => 'dashicons-megaphone',
				'menu_position'   => 26,
				'supports'        => array( 'title' ),
				'rewrite'         => false,
				'query_var'       => false,
				// Ads have their own capabilities, given at run time (see Members).
				'capability_type' => Members::CAP_TYPE,
				'map_meta_cap'    => true,
				'taxonomies'      => array( self::TAXONOMY ),
			)
		);

		register_taxonomy(
			self::TAXONOMY,
			self::POST_TYPE,
			array(
				'labels'            => array(
					'name'          => __( 'Ad Categories', 'ad-network' ),
					'singular_name' => __( 'Ad Category', 'ad-network' ),
					'search_items'  => __( 'Search Ad Categories', 'ad-network' ),
					'all_items'     => __( 'All Ad Categories', 'ad-network' ),
					'edit_item'     => __( 'Edit Ad Category', 'ad-network' ),
					'update_item'   => __( 'Update Ad Category', 'ad-network' ),
					'add_new_item'  => __( 'Add Ad Category', 'ad-network' ),
					'new_item_name' => __( 'New Ad Category Name', 'ad-network' ),
					'not_found'     => __( 'No ad categories found.', 'ad-network' ),
					'menu_name'     => __( 'Categories', 'ad-network' ),
					'back_to_items' => __( '&larr; Go to Ad Categories', 'ad-network' ),
				),
				'description'       => __( 'Groups of ads. An ad spot can show only the ads in one category.', 'ad-network' ),
				// Hierarchical for the checkbox list on the ad screen; categories are flat in practice.
				'hierarchical'      => true,
				'public'            => false,
				'show_ui'           => true,
				'show_in_menu'      => true,
				'show_admin_column' => true,
				'show_in_rest'      => false,
				'show_tagcloud'     => false,
				'rewrite'           => false,
				'query_var'         => false,
				// Members choose their ads' categories; only the site makes and changes them.
				'capabilities'      => array(
					'manage_terms' => 'manage_categories',
					'edit_terms'   => 'manage_categories',
					'delete_terms' => 'manage_categories',
					'assign_terms' => 'edit_adn_ads',
				),
			)
		);
	}

	/**
	 * Ad categories, for choosing one in shortcodes, blocks, widgets and placements.
	 *
	 * @return array<string, string> Slug => name.
	 */
	public static function categoryChoices(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$out = array();
		foreach ( $terms as $term ) {
			$out[ (string) $term->slug ] = (string) $term->name;
		}
		return $out;
	}

	/** Whether a category slug exists. */
	public static function categoryExists( string $slug ): bool {
		return '' !== $slug && (bool) get_term_by( 'slug', $slug, self::TAXONOMY );
	}

	/**
	 * An ad's category slugs.
	 *
	 * @return list<string>
	 */
	public static function categories( int $ad_id ): array {
		$slugs = wp_get_object_terms( $ad_id, self::TAXONOMY, array( 'fields' => 'slugs' ) );
		return is_array( $slugs ) ? array_values( array_map( 'strval', $slugs ) ) : array();
	}

	/**
	 * @param int          $object_id Object ID.
	 * @param array<mixed> $terms     Terms.
	 * @param array<int>   $tt_ids    Term taxonomy IDs.
	 * @param string       $taxonomy  Taxonomy.
	 */
	public static function onTermsSet( int $object_id, array $terms, array $tt_ids, string $taxonomy ): void {
		if ( self::TAXONOMY === $taxonomy ) {
			self::flushCache();
		}
	}

	public static function meta( int $ad_id, string $key ): string {
		return isset( self::META[ $key ] ) ? (string) get_post_meta( $ad_id, self::META[ $key ], true ) : '';
	}

	public static function setMeta( int $ad_id, string $key, string|int $value ): void {
		if ( isset( self::META[ $key ] ) ) {
			update_post_meta( $ad_id, self::META[ $key ], $value );
		}
	}

	/**
	 * The ad's sizes, in the order they were added.
	 *
	 * @return list<array{size: string, type: string, image_id: int, alt: string, html: string, third_party: int}>
	 */
	public static function creatives( int $ad_id ): array {
		$stored = get_post_meta( $ad_id, self::SIZES_META, true );
		if ( is_array( $stored ) ) {
			return self::cleanCreatives( $stored );
		}
		// Saved before 0.13.0: one size in separate meta.
		$size = (string) get_post_meta( $ad_id, self::META['size'], true );
		if ( '' === $size ) {
			return array();
		}
		return self::cleanCreatives(
			array(
				array(
					'size'        => $size,
					'type'        => (string) get_post_meta( $ad_id, self::META['type'], true ),
					'image_id'    => (int) get_post_meta( $ad_id, self::META['image_id'], true ),
					'alt'         => (string) get_post_meta( $ad_id, self::META['alt'], true ),
					'html'        => (string) get_post_meta( $ad_id, self::META['html'], true ),
					'third_party' => (int) get_post_meta( $ad_id, self::META['third_party'], true ),
				),
			)
		);
	}

	/**
	 * Save the ad's sizes (already cleaned: HTML through sanitizeHtml()). Entries without an id get
	 * a new one.
	 *
	 * @param list<array<string, mixed>> $creatives Sizes.
	 */
	public static function setCreatives( int $ad_id, array $creatives ): void {
		foreach ( $creatives as $i => $row ) {
			if ( is_array( $row ) && '' === self::cleanId( $row['id'] ?? '' ) ) {
				$creatives[ $i ]['id'] = bin2hex( random_bytes( 4 ) );
			}
		}
		// update_post_meta() unslashes, which would eat backslashes in HTML.
		update_post_meta( $ad_id, self::SIZES_META, wp_slash( self::cleanCreatives( $creatives ) ) );
		// The single-size meta from before 0.13.0 is left alone (it's ignored once this is saved), so
		// going back to an older version still finds the ad's first size.
	}

	/**
	 * Save every ad from before 0.13.0 in the new shape (on upgrade). Safe to run again.
	 */
	public static function convertSingleSize(): void {
		$ids = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'any',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'     => self::META['size'],
						'compare' => 'EXISTS',
					),
					array(
						'key'     => self::SIZES_META,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		foreach ( $ids as $id ) {
			self::setCreatives( (int) $id, self::creatives( (int) $id ) );
		}
		self::flushCache();
	}

	/**
	 * Sizes in a standard shape: known fields, at most MAX_SIZES. A size can appear more than once.
	 * An entry with a missing or repeated id gets one from its position ("c0", "c1"...), the same
	 * on every read, until it's saved.
	 *
	 * @param array<mixed> $rows Sizes.
	 * @return list<array{id: string, size: string, type: string, image_id: int, alt: string, html: string, third_party: int}>
	 */
	public static function cleanCreatives( array $rows ): array {
		$out = array();
		$ids = array();
		foreach ( array_values( $rows ) as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$size = substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) ( $row['size'] ?? '' ) ) ), 0, 40 );
			if ( '' === $size || count( $out ) >= self::MAX_SIZES ) {
				continue;
			}
			$id = self::cleanId( $row['id'] ?? '' );
			if ( '' === $id || isset( $ids[ $id ] ) ) {
				$id = 'c' . $i;
				while ( isset( $ids[ $id ] ) ) {
					$id .= 'x';
				}
			}
			$ids[ $id ] = true;
			$html       = self::TYPE_HTML === ( $row['type'] ?? '' );
			$out[]      = array(
				'id'          => $id,
				'size'        => $size,
				'type'        => $html ? self::TYPE_HTML : self::TYPE_IMAGE,
				'image_id'    => $html ? 0 : max( 0, (int) ( $row['image_id'] ?? 0 ) ),
				'alt'         => $html ? '' : (string) ( $row['alt'] ?? '' ),
				'html'        => $html ? (string) ( $row['html'] ?? '' ) : '',
				'third_party' => $html && ! empty( $row['third_party'] ) ? 1 : 0,
			);
		}
		return $out;
	}

	/**
	 * One of the ad's sizes by its id, or null if it doesn't have it.
	 *
	 * @return array{id: string, size: string, type: string, image_id: int, alt: string, html: string, third_party: int}|null
	 */
	public static function creative( int $ad_id, string $creative_id ): ?array {
		foreach ( self::creatives( $ad_id ) as $creative ) {
			if ( $creative['id'] === $creative_id ) {
				return $creative;
			}
		}
		return null;
	}

	/**
	 * Size keys the ad has, each once.
	 *
	 * @return list<string>
	 */
	public static function sizes( int $ad_id ): array {
		return array_values( array_unique( array_column( self::creatives( $ad_id ), 'size' ) ) );
	}

	/** An entry id as stored: lowercase letters and digits, up to 16. */
	private static function cleanId( mixed $id ): string {
		return is_scalar( $id ) ? substr( (string) preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $id ) ), 0, 16 ) : '';
	}

	/**
	 * Whether one of an ad's sizes has what it needs to be shown: a size that exists, and HTML, or
	 * an image and the ad's link.
	 *
	 * @param array{size: string, type: string, image_id: int, html: string} $creative Size.
	 */
	public static function creativeComplete( int $ad_id, array $creative ): bool {
		if ( ! Sizes::exists( $creative['size'] ) ) {
			return false;
		}
		if ( self::TYPE_HTML === $creative['type'] ) {
			return '' !== trim( $creative['html'] );
		}
		return $creative['image_id'] > 0 && '' !== self::clickUrl( $ad_id );
	}

	/** Stars, 1–5. Ads saved before ratings existed get the default. */
	public static function rating( int $ad_id ): int {
		$r = self::meta( $ad_id, 'rating' );
		return '' === $r ? self::DEFAULT_RATING : self::clampRating( (int) $r );
	}

	public static function clampRating( int $rating ): int {
		return max( self::MIN_RATING, min( self::MAX_RATING, $rating ) );
	}

	/** Whether the ad (or one size of it, by id) carries third-party code. */
	public static function isThirdParty( int $ad_id, string $creative_id = '' ): bool {
		foreach ( self::creatives( $ad_id ) as $creative ) {
			if ( ( '' === $creative_id || $creative['id'] === $creative_id ) && $creative['third_party'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Where a click on the ad goes: the cloaked link (tagged with the ad's sub-ID, so the cloaker's
	 * own click log shows which ad sent it) or the ad's direct URL.
	 */
	public static function clickUrl( int $ad_id ): string {
		$link_id = (int) self::meta( $ad_id, 'link_id' );
		if ( $link_id && LinkCloaker::enabled() ) {
			$url = LinkCloaker::url( $link_id, self::subId( $ad_id ) );
			if ( '' !== $url ) {
				return $url;
			}
		}
		return self::meta( $ad_id, 'url' );
	}

	/** The sub-ID ads add to cloaked links, e.g. "adn-42". */
	public static function subId( int $ad_id ): string {
		return 'adn-' . $ad_id;
	}

	/** Whether markup contains code that only an admin who allows third-party ad code may run. */
	public static function containsActiveCode( string $html ): bool {
		return (bool) preg_match( '/<\s*(script|iframe|object|embed|form|link|meta|style)\b|<[^>]*\son[a-z]+\s*=|javascript:/i', $html );
	}

	/**
	 * Clean HTML ad markup for saving. Scripts and other active code survive only when the site allows
	 * third-party ad code and the user saving it may post unfiltered HTML.
	 */
	public static function sanitizeHtml( string $html, bool $allow_active ): string {
		if ( $allow_active ) {
			return $html;
		}
		// wp_kses_post() drops `display` from inline styles, which HTML ads need for their layout
		// (a block link, flex rows). Keep it while cleaning ads only.
		add_filter( 'safe_style_css', array( self::class, 'allowDisplay' ) );
		try {
			return wp_kses_post( $html );
		} finally {
			remove_filter( 'safe_style_css', array( self::class, 'allowDisplay' ) );
		}
	}

	/**
	 * @internal The safe_style_css filter while cleaning HTML ads.
	 *
	 * @param array<string> $properties CSS properties inline styles may use.
	 * @return array<string>
	 */
	public static function allowDisplay( $properties ): array {
		$properties   = is_array( $properties ) ? $properties : array();
		$properties[] = 'display';
		return array_values( array_unique( $properties ) );
	}

	/** Whether an ad has at least one size with everything it needs to be shown. */
	public static function isComplete( int $ad_id ): bool {
		foreach ( self::creatives( $ad_id ) as $creative ) {
			if ( self::creativeComplete( $ad_id, $creative ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Ads that can be served right now, each with the versions it can be served in (and their sizes,
	 * each once): published, versions that are complete and turned on, and (for third-party code)
	 * allowed by the site. Cached until an ad or the settings change.
	 *
	 * @return list<array{id: int, sizes: list<string>, creatives: list<array{id: string, size: string}>, weight: int, categories: list<string>, caps: list<array{limit: int, period: string, per: string}>, schedule: array{start: int, end: int, days: list<int>, from: int, to: int}}>
	 */
	public static function servable(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$ids = get_posts(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'publish',
				'numberposts'            => -1,
				'fields'                 => 'ids',
				'suppress_filters'       => true,
				'update_post_term_cache' => false,
			)
		);
		update_meta_cache( 'post', $ids );
		update_object_term_cache( $ids, self::POST_TYPE );

		$scripts = Settings::scriptsAllowed();
		$out     = array();
		foreach ( $ids as $id ) {
			$id    = (int) $id;
			$creatives = array();
			foreach ( self::creatives( $id ) as $creative ) {
				if ( Sizes::isEnabled( $creative['size'] ) && self::creativeComplete( $id, $creative ) && ( $scripts || ! $creative['third_party'] ) ) {
					$creatives[] = array(
						'id'   => $creative['id'],
						'size' => $creative['size'],
					);
				}
			}
			if ( ! $creatives ) {
				continue;
			}
			$out[] = array(
				'id'         => $id,
				'sizes'      => array_values( array_unique( array_column( $creatives, 'size' ) ) ),
				'creatives'  => $creatives,
				'weight'     => self::rating( $id ),
				'categories' => self::categories( $id ),
				'caps'       => Caps::get( $id ),
				'schedule'   => Schedule::get( $id ), // Checked when serving: the list is cached.
				'targeting'  => Targeting::get( $id ), // Checked against the page when serving.
			);
		}

		set_transient( self::CACHE_KEY, $out, DAY_IN_SECONDS );
		return $out;
	}

	public static function flushCache(): void {
		delete_transient( self::CACHE_KEY );
	}

	public static function onDeleted( int $post_id, ?\WP_Post $post = null ): void {
		if ( $post && self::POST_TYPE === $post->post_type ) {
			if ( Features::on( Features::TRACKING ) ) {
				Events::deleteForAd( $post_id );
			}
			self::flushCache();
		}
	}

	public static function onTransition( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( self::POST_TYPE === $post->post_type && $new_status !== $old_status ) {
			self::flushCache();
		}
	}
}
