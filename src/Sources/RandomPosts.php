<?php
/**
 * Random posts for any post loop: add adn_random to a WP_Query and it shows a random pick of the
 * posts it would have found, with newer ones more likely.
 *
 *   new WP_Query( array( 'posts_per_page' => 3, 'adn_random' => true ) );
 *
 * In an Etch WP Query loop (or anything else that passes WP_Query arguments through) add the
 * argument adn_random = true. The loop's other arguments still decide which posts can come up
 * (post type, category, tag, author...). How many of the newest to pick from, how strongly to
 * favour new ones and the order to show them in are set under Ads → Settings → Content sources →
 * Random posts. The pick happens when the page is built, so a cached page keeps it.
 *
 * The same settings serve [adn_slot source="adn/posts" count="3"], a plain list of post links.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sources;

final class RandomPosts {

	public const SOURCE = 'adn/posts';

	/** The WP_Query argument. */
	public const QUERY_VAR = 'adn_random';

	public static function init(): void {
		add_action( 'adn_register_sources', array( self::class, 'register' ) );
		// Late, so other plugins' changes to the query (a category, a view) are already in.
		add_action( 'pre_get_posts', array( self::class, 'apply' ), 99 );
	}

	public static function register(): void {
		Sources::register(
			self::SOURCE,
			array(
				'label'       => __( 'Random posts', 'ad-network' ),
				'description' => __( 'Post loops with the adn_random argument (an Etch WP Query loop, say), and [adn_slot source="adn/posts"].', 'ad-network' ),
				'items'       => array( self::class, 'items' ),
				'render'      => array( self::class, 'render' ),
				'args'        => array( self::class, 'cleanArgs' ),
				'defaults'    => array(
					'pool'      => 30,
					'half_life' => 30,
				),
			)
		);
	}

	/** Whether a query asked for a random pick: true, 1, "true", "yes" or "on". */
	public static function wanted( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * The source an adn_random value asks for: true (and 1, "yes"...) is the Random posts source,
	 * a name is that source, and a name that isn't one falls back to Random posts. Null when the
	 * value is missing or says no.
	 */
	public static function sourceFor( mixed $value ): ?string {
		if ( self::wanted( $value ) ) {
			return self::SOURCE;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( '' === $value || in_array( strtolower( $value ), array( '0', 'false', 'no', 'off' ), true ) ) {
			return null;
		}
		$key = Sources::sanitizeKey( $value );
		return Sources::exists( $key ) ? $key : self::SOURCE;
	}

	/**
	 * A source's settings with a loop's own adn_pool, adn_half_life and adn_order on top.
	 *
	 * @param array<string, mixed> $vars Query arguments.
	 * @return array{pool: int, half_life: float, order: string}
	 */
	public static function settingsFor( string $key, array $vars ): array {
		$config = Sources::config( $key );
		if ( isset( $vars['adn_pool'] ) && is_numeric( $vars['adn_pool'] ) ) {
			$config['pool'] = Sources::clampPool( (int) $vars['adn_pool'] );
		}
		if ( isset( $vars['adn_half_life'] ) && is_numeric( $vars['adn_half_life'] ) ) {
			$config['half_life'] = Sources::clampHalfLife( (float) $vars['adn_half_life'] );
		}
		if ( isset( $vars['adn_order'] ) && in_array( $vars['adn_order'], array( Sources::ORDER_RANDOM, Sources::ORDER_NEWEST ), true ) ) {
			$config['order'] = (string) $vars['adn_order'];
		}
		return $config;
	}

	/**
	 * Narrow an adn_random query to a weighted random pick of the posts it would find.
	 */
	public static function apply( \WP_Query $query ): void {
		$key = self::sourceFor( $query->get( self::QUERY_VAR ) );
		if ( null === $key ) {
			return;
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			return; // Not on admin screens.
		}
		$count = (int) $query->get( 'posts_per_page' );
		if ( $count <= 0 ) {
			$count = max( 1, (int) get_option( 'posts_per_page', 10 ) );
		}
		$vars   = $query->query_vars;
		$config = self::settingsFor( $key, $vars );
		$row    = CustomSources::get( $key );

		if ( null !== $row && CustomSources::KIND_POSTS === $row['kind'] ) {
			$items = self::candidates( $vars, $config['pool'], $row );         // The loop's posts, within the source.
		} elseif ( self::SOURCE !== $key && Sources::TYPE_POSTS === Sources::type( $key ) ) {
			$items = Sources::items( $key, $config['pool'] );                  // A plugin's own list of posts.
		} else {
			$items = self::candidates( $vars, $config['pool'] );               // The loop's posts, the source's settings.
		}
		$ids = Sources::choose( $items, min( $count, Sources::MAX_COUNT ), $config['half_life'], new WeightedSample(), time(), $config['order'] );
		if ( ! $ids ) {
			return; // Nothing to pick from: let the query run as it was.
		}
		$query->set( 'post__in', array_map( 'intval', $ids ) );
		$query->set( 'orderby', 'post__in' );
		$query->set( 'posts_per_page', count( $ids ) );
		$query->set( 'paged', 1 );
		$query->set( 'offset', 0 );
		$query->set( 'ignore_sticky_posts', true );
	}

	/**
	 * The newest posts a query would find, as source items (newest first). With a source made in
	 * the settings, only its posts, and "newest" by its date field.
	 *
	 * @param array<string, mixed>      $vars The query's arguments.
	 * @param int                       $pool How many (0 = all).
	 * @param array<string, mixed>|null $row  A source from CustomSources, or null.
	 * @return list<array{id: int, time: int}>
	 */
	public static function candidates( array $vars, int $pool, ?array $row = null ): array {
		// Only what the query set: WP_Query fills in every query var, and some of those blanks
		// (an empty post type with other blanks) don't mean the same in a fresh query.
		$vars = array_filter( $vars, static fn ( $v ): bool => ! ( '' === $v || null === $v || array() === $v ) );
		unset( $vars[ self::QUERY_VAR ], $vars['adn_pool'], $vars['adn_half_life'], $vars['adn_order'], $vars['paged'], $vars['page'], $vars['offset'], $vars['order'], $vars['nopaging'], $vars['showposts'], $vars['numberposts'], $vars['post__in'] );
		if ( null !== $row ) {
			$vars = CustomSources::constrain( $row, $vars );
		} else {
			$vars['orderby'] = array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			);
		}
		$vars['posts_per_page']         = $pool > 0 ? $pool : -1;
		$vars['no_found_rows']          = true;
		$vars['ignore_sticky_posts']    = true;
		$vars['update_post_meta_cache'] = null !== $row && CustomSources::DATE_META === ( $row['date'] ?? '' );
		$vars['update_post_term_cache'] = false;
		$vars['fields']                 = '';
		$vars['suppress_filters']       = false;

		$out = array();
		foreach ( ( new \WP_Query( $vars ) )->posts as $post ) {
			$out[] = array(
				'id'   => (int) $post->ID,
				'time' => CustomSources::postTime( $post, $row ),
			);
		}
		return $out;
	}

	/**
	 * Args a page may pass to [adn_slot source="adn/posts"]: a public post type and a category.
	 *
	 * @param array<string, mixed> $raw Args.
	 * @return array{post_type: string, category: int}
	 */
	public static function cleanArgs( array $raw ): array {
		$type     = sanitize_key( (string) ( $raw['post_type'] ?? 'post' ) );
		$object   = get_post_type_object( $type );
		$category = absint( $raw['category'] ?? 0 );
		return array(
			'post_type' => $object && is_post_type_viewable( $object ) ? $type : 'post',
			'category'  => $category > 0 && term_exists( $category, 'category' ) ? $category : 0,
		);
	}

	/**
	 * @param int                  $pool How many (0 = all).
	 * @param array<string, mixed> $args Cleaned args.
	 * @return list<array{id: int, time: int}>
	 */
	public static function items( int $pool, array $args ): array {
		$vars = array(
			'post_type'   => (string) ( $args['post_type'] ?? 'post' ),
			'post_status' => 'publish',
		);
		if ( ! empty( $args['category'] ) ) {
			$vars['cat'] = (int) $args['category'];
		}
		return self::candidates( $vars, $pool );
	}

	/**
	 * A plain list of links to the picked posts, for the shortcode.
	 *
	 * @param list<int>            $ids  Picked posts, in the order to show.
	 * @param array<string, mixed> $args Cleaned args.
	 */
	public static function render( array $ids, array $args ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$html = '';
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
				$html .= '<li class="adn-posts__item"><a href="' . esc_url( (string) get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a></li>';
			}
		}
		return '' !== $html ? '<ul class="adn-posts">' . $html . '</ul>' : '';
	}
}
