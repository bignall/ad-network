<?php
/**
 * Content sources made under Ads → Settings → Content sources, without code.
 *
 * Each one picks from posts (any post type, optionally only some terms of one taxonomy) or from
 * comments, with "recent" measured by the published date, the last-updated date or a date in a
 * custom field. It gets the usual pool, half-life and order settings, and is used by name:
 *
 *   adn_random = home-posts                     in an Etch WP Query loop, or any WP_Query
 *   [adn_slot source="home-posts" count="3"]    a plain list of links
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sources;

use AdNetwork\Settings;

final class CustomSources {

	public const KIND_POSTS    = 'posts';
	public const KIND_COMMENTS = 'comments';

	public const DATE_PUBLISHED = 'published';
	public const DATE_MODIFIED  = 'modified';
	public const DATE_META      = 'meta';

	/** Most terms one source can be limited to. */
	private const MAX_TERMS = 50;

	public static function init(): void {
		add_action( 'adn_register_sources', array( self::class, 'register' ), 5 );
	}

	/** @return array<string, string> Kind => label. */
	public static function kinds(): array {
		return array(
			self::KIND_POSTS    => __( 'the items themselves', 'ad-network' ),
			self::KIND_COMMENTS => __( 'their comments', 'ad-network' ),
		);
	}

	/** @return array<string, string> Date field => label. */
	public static function dates(): array {
		return array(
			self::DATE_PUBLISHED => __( 'Published date', 'ad-network' ),
			self::DATE_MODIFIED  => __( 'Last updated', 'ad-network' ),
			self::DATE_META      => __( 'Date in a custom field', 'ad-network' ),
		);
	}

	/**
	 * The saved sources.
	 *
	 * @return list<array{key: string, label: string, kind: string, post_type: string, taxonomy: string, terms: list<string>, date: string, meta_key: string}>
	 */
	public static function all(): array {
		$rows = Settings::get( 'custom_sources' );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
	}

	/**
	 * A saved source by key, or null.
	 *
	 * @return array{key: string, label: string, kind: string, post_type: string, taxonomy: string, terms: list<string>, date: string, meta_key: string}|null
	 */
	public static function get( string $key ): ?array {
		foreach ( self::all() as $row ) {
			if ( ( $row['key'] ?? '' ) === $key ) {
				return $row;
			}
		}
		return null;
	}

	public static function register(): void {
		foreach ( self::all() as $row ) {
			$kind = self::KIND_COMMENTS === ( $row['kind'] ?? '' ) ? self::KIND_COMMENTS : self::KIND_POSTS;
			Sources::register(
				(string) $row['key'],
				array(
					'label'       => (string) $row['label'],
					'description' => self::summary( $row ),
					'type'        => self::KIND_POSTS === $kind ? Sources::TYPE_POSTS : Sources::TYPE_COMMENTS,
					'items'       => static fn ( int $pool ): array => self::KIND_POSTS === $kind ? self::postItems( $row, array(), $pool ) : self::commentItems( $row, $pool ),
					'render'      => static fn ( array $ids ): string => self::KIND_POSTS === $kind ? self::renderPosts( $ids ) : self::renderComments( $ids ),
					'defaults'    => array(
						'pool'      => Sources::DEFAULT_POOL,
						'half_life' => Sources::DEFAULT_HALF_LIFE,
					),
				)
			);
		}
	}

	/**
	 * What a source picks from, in words, for the settings page.
	 *
	 * @param array<string, mixed> $row Source.
	 */
	public static function summary( array $row ): string {
		$type  = get_post_type_object( (string) ( $row['post_type'] ?? 'post' ) );
		$type  = $type ? $type->labels->name : (string) ( $row['post_type'] ?? 'post' );
		$terms = (array) ( $row['terms'] ?? array() );
		if ( self::KIND_COMMENTS === ( $row['kind'] ?? '' ) ) {
			/* translators: %s: post type name, e.g. Posts. */
			return sprintf( __( 'Comments on %s.', 'ad-network' ), $type );
		}
		$text = $terms
			/* translators: 1: post type name, 2: list of terms. */
			? sprintf( __( '%1$s in %2$s.', 'ad-network' ), $type, implode( ', ', $terms ) )
			: $type . '.';
		/* translators: %s: source name, e.g. home-posts. */
		return $text . ' ' . sprintf( __( 'In a loop: adn_random = %s', 'ad-network' ), (string) ( $row['key'] ?? '' ) );
	}

	/**
	 * Query arguments that narrow a post query to a source's posts and order them by its date,
	 * newest first. A post type the query already names is kept.
	 *
	 * @param array<string, mixed> $row  Source.
	 * @param array<string, mixed> $vars Query arguments to add to.
	 * @return array<string, mixed>
	 */
	public static function constrain( array $row, array $vars ): array {
		if ( empty( $vars['post_type'] ) ) {
			$vars['post_type'] = (string) ( $row['post_type'] ?? 'post' );
		}
		$taxonomy = (string) ( $row['taxonomy'] ?? '' );
		$terms    = array_values( array_filter( (array) ( $row['terms'] ?? array() ) ) );
		if ( '' !== $taxonomy && $terms && taxonomy_exists( $taxonomy ) ) {
			$tax                = is_array( $vars['tax_query'] ?? null ) ? $vars['tax_query'] : array();
			$tax[]              = array(
				'taxonomy' => $taxonomy,
				'field'    => 'slug',
				'terms'    => $terms,
			);
			$vars['tax_query'] = $tax; // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		switch ( (string) ( $row['date'] ?? self::DATE_PUBLISHED ) ) {
			case self::DATE_MODIFIED:
				$vars['orderby'] = array(
					'modified' => 'DESC',
					'ID'       => 'DESC',
				);
				break;
			case self::DATE_META:
				$vars['meta_key'] = (string) ( $row['meta_key'] ?? '' ); // phpcs:ignore WordPress.DB.SlowDBQuery
				$vars['orderby']  = array(
					'meta_value' => 'DESC', // phpcs:ignore WordPress.DB.SlowDBQuery
					'ID'         => 'DESC',
				);
				break;
			default:
				$vars['orderby'] = array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				);
		}
		return $vars;
	}

	/**
	 * When a post counts as written, by a source's date field (a Unix time).
	 *
	 * @param array<string, mixed> $row Source (null for the published date).
	 */
	public static function postTime( \WP_Post $post, ?array $row ): int {
		$date = null !== $row ? (string) ( $row['date'] ?? self::DATE_PUBLISHED ) : self::DATE_PUBLISHED;
		if ( self::DATE_MODIFIED === $date ) {
			return (int) strtotime( $post->post_modified_gmt . ' UTC' );
		}
		if ( self::DATE_META === $date && null !== $row ) {
			$time = self::parseDate( get_post_meta( $post->ID, (string) $row['meta_key'], true ) );
			if ( null !== $time ) {
				return $time;
			}
		}
		return (int) strtotime( $post->post_date_gmt . ' UTC' );
	}

	/**
	 * A date from a custom field: a Unix time, or a date or date-time in the site's timezone
	 * (2026-12-04, 20261204, 2026-12-04 15:30). Null when it can't be read.
	 */
	public static function parseDate( mixed $value ): ?int {
		if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^\d{9,11}$/', $value ) ) ) {
			return (int) $value;
		}
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		if ( preg_match( '/^\d{8}$/', $value ) ) {
			$value = substr( $value, 0, 4 ) . '-' . substr( $value, 4, 2 ) . '-' . substr( $value, 6, 2 );
		}
		try {
			return ( new \DateTimeImmutable( $value, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * A source's newest posts, as source items, optionally within a query's own arguments.
	 *
	 * @param array<string, mixed> $row  Source.
	 * @param array<string, mixed> $vars Query arguments to start from.
	 * @param int                  $pool How many (0 = all).
	 * @return list<array{id: int, time: int}>
	 */
	public static function postItems( array $row, array $vars, int $pool ): array {
		return RandomPosts::candidates( $vars, $pool, $row );
	}

	/**
	 * A source's newest approved comments, as source items.
	 *
	 * @param array<string, mixed> $row  Source.
	 * @param int                  $pool How many (0 = all).
	 * @return list<array{id: int, time: int}>
	 */
	public static function commentItems( array $row, int $pool ): array {
		$comments = get_comments(
			array(
				'post_type' => (string) ( $row['post_type'] ?? 'post' ),
				'status'    => 'approve',
				'type'      => 'comment',
				'number'    => $pool > 0 ? $pool : '',
				'orderby'   => 'comment_date_gmt',
				'order'     => 'DESC',
			)
		);
		$out = array();
		foreach ( (array) $comments as $comment ) {
			$out[] = array(
				'id'   => (int) $comment->comment_ID,
				'time' => (int) strtotime( $comment->comment_date_gmt . ' UTC' ),
			);
		}
		return $out;
	}

	/**
	 * A plain list of post links (step one: richer looks come later).
	 *
	 * @param list<int|string> $ids Posts, in the order to show.
	 */
	public static function renderPosts( array $ids ): string {
		return RandomPosts::render( array_map( 'intval', $ids ), array() );
	}

	/**
	 * A plain list of comments: the start of the comment, who wrote it and on what.
	 *
	 * @param list<int|string> $ids Comments, in the order to show.
	 */
	public static function renderComments( array $ids ): string {
		$html = '';
		foreach ( $ids as $id ) {
			$comment = get_comment( (int) $id );
			if ( ! $comment instanceof \WP_Comment || '1' !== (string) $comment->comment_approved ) {
				continue;
			}
			$html .= sprintf(
				'<li class="adn-comments__item"><a href="%1$s"><span class="adn-comments__text">%2$s</span> <span class="adn-comments__meta">%3$s</span></a></li>',
				esc_url( (string) get_comment_link( $comment ) ),
				esc_html( wp_trim_words( wp_strip_all_tags( (string) $comment->comment_content ), 20 ) ),
				esc_html(
					sprintf(
						/* translators: 1: comment author, 2: post title. */
						__( '%1$s on %2$s', 'ad-network' ),
						get_comment_author( $comment ),
						get_the_title( (int) $comment->comment_post_ID )
					)
				)
			);
		}
		return '' !== $html ? '<ul class="adn-comments">' . $html . '</ul>' : '';
	}

	/**
	 * Clean the submitted sources: one row per source, plus blank rows that are skipped.
	 *
	 * @param mixed        $rows  Submitted rows.
	 * @param list<string> $taken Keys already used by other sources.
	 * @return list<array{key: string, label: string, kind: string, post_type: string, taxonomy: string, terms: list<string>, date: string, meta_key: string}>
	 */
	public static function sanitize( mixed $rows, array $taken = array() ): array {
		$out   = array();
		$taken = array_fill_keys( array_merge( $taken, array( 'true', 'false', 'yes', 'no', 'on', 'off', '1', '0' ) ), true );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['remove'] ) ) {
				continue;
			}
			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			if ( '' === $label ) {
				continue;
			}
			$key = sanitize_key( (string) ( $row['key'] ?? '' ) );
			if ( '' === $key || isset( $taken[ $key ] ) ) {
				$base = sanitize_key( sanitize_title( $label ) );
				$key  = self::uniqueKey( '' !== $base && ! ctype_digit( $base ) ? $base : 'source', $taken );
			}
			$taken[ $key ] = true;

			$kind = self::KIND_COMMENTS === ( $row['kind'] ?? '' ) ? self::KIND_COMMENTS : self::KIND_POSTS;
			$type = sanitize_key( (string) ( $row['post_type'] ?? 'post' ) );
			$type = post_type_exists( $type ) ? $type : 'post';

			$taxonomy = sanitize_key( (string) ( $row['taxonomy'] ?? '' ) );
			$taxonomy = '' !== $taxonomy && taxonomy_exists( $taxonomy ) ? $taxonomy : '';
			$terms    = '' !== $taxonomy ? self::cleanTerms( $row['terms'] ?? '' ) : array();

			$date     = sanitize_key( (string) ( $row['date'] ?? self::DATE_PUBLISHED ) );
			$date     = isset( self::dates()[ $date ] ) ? $date : self::DATE_PUBLISHED;
			$meta_key = substr( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) ( $row['meta_key'] ?? '' ) ), 0, 100 );
			if ( self::DATE_META === $date && '' === $meta_key ) {
				$date = self::DATE_PUBLISHED;
			}

			$out[] = array(
				'key'       => $key,
				'label'     => $label,
				'kind'      => $kind,
				'post_type' => $type,
				'taxonomy'  => self::KIND_POSTS === $kind ? $taxonomy : '',
				'terms'     => self::KIND_POSTS === $kind ? $terms : array(),
				'date'      => self::KIND_POSTS === $kind ? $date : self::DATE_PUBLISHED,
				'meta_key'  => self::KIND_POSTS === $kind && self::DATE_META === $date ? $meta_key : '', // phpcs:ignore WordPress.DB.SlowDBQuery
			);
		}
		return $out;
	}

	/**
	 * Term slugs from a comma-separated list (or an array).
	 *
	 * @return list<string>
	 */
	public static function cleanTerms( mixed $terms ): array {
		$list = is_array( $terms ) ? $terms : explode( ',', (string) $terms );
		$out  = array();
		foreach ( $list as $term ) {
			$slug = sanitize_title( trim( (string) $term ) );
			if ( '' !== $slug ) {
				$out[ $slug ] = true;
			}
		}
		return array_slice( array_keys( $out ), 0, self::MAX_TERMS );
	}

	/**
	 * @param array<string, true> $taken Keys in use.
	 */
	private static function uniqueKey( string $base, array $taken ): string {
		$key = $base;
		for ( $i = 2; isset( $taken[ $key ] ); $i++ ) {
			$key = $base . '-' . $i;
		}
		return $key;
	}
}
