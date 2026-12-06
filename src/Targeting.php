<?php
/**
 * Targeting: where an ad may show.
 *
 * An ad's targeting has an "only show on" list, a "never show on" list and a device:
 *
 *   include / exclude:
 *     kinds  Kinds of page: "front" (the home page), "blog" (the posts page), "archive" (category,
 *            tag, date and author pages), "search", or "type:{post type}" (a single post, page or
 *            custom post type).
 *     terms  Category, tag and other term IDs: posts in them (or in their child categories) and
 *            their archive pages.
 *     posts  Post, page and custom post IDs.
 *   device   "" (any), "desktop" or "mobile" (below the 768px line the sizes use).
 *
 * With an "only show on" list, the page must match something in it (any kind, term or post). A
 * page matching anything in "never show on" never shows the ad. An ad with no targeting shows
 * everywhere.
 *
 *   missing  Set on an imported ad whose "only show on" items don't exist on this site (its
 *            categories, say): it shows nowhere until its targeting is saved here, rather than
 *            everywhere.
 *
 * The page being viewed is described by its context (see context()), worked out when the page is
 * rendered and sent by the loader, so this works behind page caches. Terms in the context include
 * their parent terms, which is how a child category matches its parent's targeting.
 *
 * Stored in meta _adn_targeting:
 *
 *   { include: { kinds: [ "type:post" ], terms: [ 12 ], posts: [] }, exclude: { ..., posts: [ 40 ] }, device: "" }
 *
 * The matching is pure logic, so it's unit-tested directly.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

final class Targeting {

	public const META = '_adn_targeting';

	public const DEVICE_DESKTOP = 'desktop';
	public const DEVICE_MOBILE  = 'mobile';

	/** Most items in one list, so a request or an ad can't grow without bound. */
	public const MAX_ITEMS = 200;

	/** Kinds of page that aren't a post type. */
	public const KINDS = array( 'front', 'blog', 'archive', 'search' );

	/**
	 * An ad's targeting.
	 *
	 * @return array{include: array{kinds: list<string>, terms: list<int>, posts: list<int>}, exclude: array{kinds: list<string>, terms: list<int>, posts: list<int>}, device: string, missing: bool}
	 */
	public static function get( int $ad_id ): array {
		$row = get_post_meta( $ad_id, self::META, true );
		return self::clean( is_array( $row ) ? $row : array() );
	}

	/**
	 * Save an ad's targeting (none removes it).
	 *
	 * @param array<string, mixed> $row Targeting.
	 */
	public static function set( int $ad_id, array $row ): void {
		$row = self::clean( $row );
		if ( self::isEmpty( $row ) ) {
			delete_post_meta( $ad_id, self::META );
		} else {
			update_post_meta( $ad_id, self::META, $row );
		}
	}

	/**
	 * Targeting in a standard shape.
	 *
	 * @param array<string, mixed> $row Targeting.
	 * @return array{include: array{kinds: list<string>, terms: list<int>, posts: list<int>}, exclude: array{kinds: list<string>, terms: list<int>, posts: list<int>}, device: string, missing: bool}
	 */
	public static function clean( array $row ): array {
		$device  = (string) ( $row['device'] ?? '' );
		$include = self::cleanList( is_array( $row['include'] ?? null ) ? $row['include'] : array() );
		return array(
			'include' => $include,
			'exclude' => self::cleanList( is_array( $row['exclude'] ?? null ) ? $row['exclude'] : array() ),
			'device'  => in_array( $device, array( self::DEVICE_DESKTOP, self::DEVICE_MOBILE ), true ) ? $device : '',
			'missing' => ! empty( $row['missing'] ) && self::listEmpty( $include ),
		);
	}

	/**
	 * One list: known kinds, positive IDs, each once.
	 *
	 * @param array<string, mixed> $list List.
	 * @return array{kinds: list<string>, terms: list<int>, posts: list<int>}
	 */
	public static function cleanList( array $list ): array {
		$kinds = array();
		foreach ( (array) ( $list['kinds'] ?? array() ) as $kind ) {
			$kind = self::cleanKind( $kind );
			if ( '' !== $kind ) {
				$kinds[ $kind ] = true;
			}
		}
		return array(
			'kinds' => array_slice( array_keys( $kinds ), 0, self::MAX_ITEMS ),
			'terms' => self::ids( $list['terms'] ?? array() ),
			'posts' => self::ids( $list['posts'] ?? array() ),
		);
	}

	/** A kind of page, or '' if it isn't one. */
	public static function cleanKind( mixed $kind ): string {
		if ( ! is_string( $kind ) ) {
			return '';
		}
		if ( in_array( $kind, self::KINDS, true ) ) {
			return $kind;
		}
		if ( preg_match( '/^type:([a-z0-9_\-]{1,20})$/', $kind, $m ) ) {
			return 'type:' . $m[1];
		}
		return '';
	}

	/**
	 * Positive integer IDs, each once, at most MAX_ITEMS.
	 *
	 * @param mixed $ids IDs.
	 * @return list<int>
	 */
	public static function ids( mixed $ids ): array {
		$out = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$out[ (int) $id ] = true;
			}
		}
		return array_slice( array_keys( $out ), 0, self::MAX_ITEMS );
	}

	/**
	 * Whether targeting leaves the ad showing everywhere.
	 *
	 * @param array{include: array{kinds: list<string>, terms: list<int>, posts: list<int>}, exclude: array{kinds: list<string>, terms: list<int>, posts: list<int>}, device: string, missing: bool} $targeting
	 */
	public static function isEmpty( array $targeting ): bool {
		return self::listEmpty( $targeting['include'] ) && self::listEmpty( $targeting['exclude'] ) && '' === $targeting['device'] && ! $targeting['missing'];
	}

	/**
	 * @param array{kinds: list<string>, terms: list<int>, posts: list<int>} $list
	 */
	public static function listEmpty( array $list ): bool {
		return ! $list['kinds'] && ! $list['terms'] && ! $list['posts'];
	}

	/**
	 * A page's context, cleaned (as the loader sends it).
	 *
	 * @param mixed $raw Context.
	 * @return array{kinds: list<string>, terms: list<int>, post: int}
	 */
	public static function cleanContext( mixed $raw ): array {
		$raw   = is_array( $raw ) ? $raw : array();
		$kinds = self::cleanList( array( 'kinds' => $raw['kinds'] ?? array() ) )['kinds'];
		return array(
			'kinds' => $kinds,
			'terms' => self::ids( $raw['terms'] ?? array() ),
			'post'  => max( 0, (int) ( $raw['post'] ?? 0 ) ),
		);
	}

	/**
	 * Whether an ad with this targeting may show on a page.
	 *
	 * @param array{include: array{kinds: list<string>, terms: list<int>, posts: list<int>}, exclude: array{kinds: list<string>, terms: list<int>, posts: list<int>}, device: string, missing: bool} $targeting
	 * @param array{kinds: list<string>, terms: list<int>, post: int}                                                                                                                 $context The page.
	 * @param string                                                                                                                                                                  $device  "desktop", "mobile" or "" (unknown).
	 */
	public static function matches( array $targeting, array $context, string $device ): bool {
		if ( $targeting['missing'] ) {
			return false;
		}
		if ( '' !== $targeting['device'] && '' !== $device && $targeting['device'] !== $device ) {
			return false;
		}
		if ( self::listMatches( $targeting['exclude'], $context ) ) {
			return false;
		}
		return self::listEmpty( $targeting['include'] ) || self::listMatches( $targeting['include'], $context );
	}

	/**
	 * Whether a page matches anything in a list.
	 *
	 * @param array{kinds: list<string>, terms: list<int>, posts: list<int>} $list
	 * @param array{kinds: list<string>, terms: list<int>, post: int}        $context
	 */
	private static function listMatches( array $list, array $context ): bool {
		return (bool) array_intersect( $list['kinds'], $context['kinds'] )
			|| (bool) array_intersect( $list['terms'], $context['terms'] )
			|| ( $context['post'] > 0 && in_array( $context['post'], $list['posts'], true ) );
	}

	/**
	 * The context of the page being rendered: its kinds, its post, and its terms with their parents.
	 *
	 * @return array{kinds: list<string>, terms: list<int>, post: int}
	 */
	public static function context(): array {
		$kinds = array();
		$terms = array();
		$post  = 0;
		if ( is_front_page() ) {
			$kinds[] = 'front';
		}
		if ( is_home() ) {
			$kinds[] = 'blog';
		}
		if ( is_search() ) {
			$kinds[] = 'search';
		}
		if ( is_singular() ) {
			$post    = (int) get_queried_object_id();
			$type    = (string) get_post_type( $post );
			$kinds[] = 'type:' . $type;
			foreach ( get_object_taxonomies( $type ) as $taxonomy ) {
				if ( ! is_taxonomy_viewable( $taxonomy ) ) {
					continue;
				}
				foreach ( (array) wp_get_post_terms( $post, $taxonomy, array( 'fields' => 'ids' ) ) as $term_id ) {
					$terms = array_merge( $terms, array( (int) $term_id ), array_map( 'intval', get_ancestors( (int) $term_id, $taxonomy, 'taxonomy' ) ) );
				}
			}
		} elseif ( is_archive() ) {
			$kinds[] = 'archive';
			$term    = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$terms = array_merge( array( (int) $term->term_id ), array_map( 'intval', get_ancestors( (int) $term->term_id, $term->taxonomy, 'taxonomy' ) ) );
			}
		}
		return self::cleanContext(
			array(
				'kinds' => $kinds,
				'terms' => $terms,
				'post'  => $post,
			)
		);
	}

	/**
	 * Kinds of page for the editor.
	 *
	 * @return array<string, string>
	 */
	public static function kindChoices(): array {
		$out = array(
			'front'   => __( 'Home page', 'ad-network' ),
			'blog'    => __( 'Blog page', 'ad-network' ),
			'archive' => __( 'Category, tag and other archive pages', 'ad-network' ),
			'search'  => __( 'Search results', 'ad-network' ),
		);
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( in_array( $type->name, array( 'attachment', Ads::POST_TYPE ), true ) ) {
				continue;
			}
			/* translators: %s: post type name, e.g. "Posts" */
			$out[ 'type:' . $type->name ] = sprintf( __( 'Single %s', 'ad-network' ), $type->labels->name );
		}
		return $out;
	}

	/**
	 * Targeting for a feed: terms by taxonomy and slug (IDs differ between sites); posts left out.
	 *
	 * @param array{include: array{kinds: list<string>, terms: list<int>, posts: list<int>}, exclude: array{kinds: list<string>, terms: list<int>, posts: list<int>}, device: string, missing: bool} $targeting
	 * @return array<string, mixed>
	 */
	public static function export( array $targeting ): array {
		$list = static function ( array $list ): array {
			$terms = array();
			foreach ( $list['terms'] as $id ) {
				$term = get_term( $id );
				if ( $term instanceof \WP_Term ) {
					$terms[] = array(
						'taxonomy' => $term->taxonomy,
						'slug'     => $term->slug,
					);
				}
			}
			return array(
				'kinds' => $list['kinds'],
				'terms' => $terms,
			);
		};
		$include = $list( $targeting['include'] );
		return array(
			'include' => $include,
			'exclude' => $list( $targeting['exclude'] ),
			'device'  => $targeting['device'],
			// Only specific posts (which don't travel), or already missing: none of it applies elsewhere.
			'missing' => $targeting['missing'] || ( ! self::listEmpty( $targeting['include'] ) && ! $include['kinds'] && ! $include['terms'] ),
		);
	}

	/**
	 * Targeting from a feed: terms found here by taxonomy and slug (others are dropped).
	 *
	 * @param mixed $raw Targeting from a feed.
	 * @return array{include: array{kinds: list<string>, terms: list<int>, posts: list<int>}, exclude: array{kinds: list<string>, terms: list<int>, posts: list<int>}, device: string, missing: bool}
	 */
	public static function import( mixed $raw ): array {
		$raw  = is_array( $raw ) ? $raw : array();
		$list = static function ( mixed $list ): array {
			$list  = is_array( $list ) ? $list : array();
			$terms = array();
			if ( ! is_array( $list['terms'] ?? null ) ) {
				$list['terms'] = array();
			}
			foreach ( array_slice( (array) ( $list['terms'] ?? array() ), 0, self::MAX_ITEMS ) as $ref ) {
				if ( ! is_array( $ref ) || ! is_string( $ref['taxonomy'] ?? null ) || ! is_string( $ref['slug'] ?? null ) || ! taxonomy_exists( $ref['taxonomy'] ) ) {
					continue;
				}
				$term = get_term_by( 'slug', sanitize_title( $ref['slug'] ), $ref['taxonomy'] );
				if ( $term instanceof \WP_Term ) {
					$terms[] = (int) $term->term_id;
				}
			}
			return array(
				'kinds' => (array) ( $list['kinds'] ?? array() ),
				'terms' => $terms,
			);
		};
		$include = $list( $raw['include'] ?? array() );
		$given   = is_array( $raw['include'] ?? null ) && ( ! empty( $raw['include']['kinds'] ) || ! empty( $raw['include']['terms'] ) );
		return self::clean(
			array(
				'include' => $include,
				'exclude' => $list( $raw['exclude'] ?? array() ),
				'device'  => $raw['device'] ?? '',
				// "Only show on" things this site doesn't have: show nowhere rather than everywhere.
				'missing' => ! empty( $raw['missing'] ) || ( $given && self::listEmpty( self::cleanList( $include ) ) ),
			)
		);
	}
}
