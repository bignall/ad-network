<?php
/**
 * Front end: prints the automatic placements and loads the ad loader.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Serving;

use AdNetwork\App;
use AdNetwork\Placements;
use AdNetwork\PostAds;
use AdNetwork\Rest;
use AdNetwork\Settings;
use AdNetwork\Targeting;

final class Frontend {

	public const HANDLE = 'adn-frontend';

	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'register' ) );
		add_action( 'wp_body_open', array( self::class, 'header' ), 5 );
		add_action( 'wp_footer', array( self::class, 'footer' ), 5 );
		// After every slot is printed (footer is at 5), just before footer scripts print (at 20).
		add_action( 'wp_footer', array( self::class, 'maybeEnqueue' ), 19 );
		add_filter( 'the_content', array( self::class, 'inContent' ), 20 );

		// Custom placements between posts: classic themes' main loop, and block themes' Query Loop.
		add_action( 'loop_start', array( self::class, 'loopStart' ) );
		add_action( 'the_post', array( self::class, 'betweenPostsClassic' ), 10, 2 );
		add_filter( 'render_block_core/post-template', array( self::class, 'betweenPostsBlocks' ) );

		// Custom placements on theme hooks.
		foreach ( Placements::customAt( Placements::LOC_HOOK ) as $placement ) {
			$key = (string) $placement['key'];
			add_action(
				(string) $placement['hook'],
				static function () use ( $key ): void {
					if ( self::automatic() ) {
						echo Slot::forPlacement( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					}
				},
				(int) $placement['priority']
			);
		}
	}

	/** @var array<int, int> Posts seen so far in each main loop, by query object. */
	private static array $seen = array();

	/** Whether this page lists posts (blog, archive, search), where "between posts" placements go. */
	private static function isListing(): bool {
		return ( is_home() || is_archive() || is_search() ) && ! is_singular();
	}

	/**
	 * Custom placements between posts, with how often each one repeats.
	 *
	 * @return array<string, int> Placement key => every N posts.
	 */
	private static function betweenPlacements(): array {
		$out = array();
		foreach ( Placements::customAt( Placements::LOC_BETWEEN_POSTS ) as $placement ) {
			$config = Placements::config( (string) $placement['key'] );
			if ( $config && ! empty( $config['enabled'] ) ) {
				$out[ (string) $placement['key'] ] = max( 1, (int) ( $config['every'] ?? 3 ) );
			}
		}
		return $out;
	}

	/**
	 * Slots due before the post at a 0-based position: after every N posts, never before the first.
	 */
	public static function slotsBefore( int $index ): string {
		if ( $index < 1 ) {
			return '';
		}
		$out = '';
		foreach ( self::betweenPlacements() as $key => $every ) {
			if ( 0 === $index % $every ) {
				$out .= Slot::forPlacement( $key );
			}
		}
		return $out;
	}

	/**
	 * @param \WP_Query $query Query whose loop is starting.
	 */
	public static function loopStart( $query ): void {
		if ( $query instanceof \WP_Query ) {
			self::$seen[ spl_object_id( $query ) ] = 0;
		}
	}

	/**
	 * Classic themes: print due slots just before each post of the main loop on listing pages.
	 *
	 * @param \WP_Post  $post  Post.
	 * @param \WP_Query $query Query.
	 */
	public static function betweenPostsClassic( $post, $query = null ): void {
		// Block themes render their Query Loop into a string, so anything echoed here would land at
		// the top of the page; betweenPostsBlocks() handles them.
		if ( wp_is_block_theme() || ! $query instanceof \WP_Query || ! $query->is_main_query() || ! $query->in_the_loop || is_admin() || ! self::automatic() || ! self::isListing() ) {
			return;
		}
		$id    = spl_object_id( $query );
		$index = self::$seen[ $id ] ?? 0;
		self::$seen[ $id ] = $index + 1;
		echo self::slotsBefore( $index ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Block themes: put due slots between the posts of a Query Loop on listing pages, each in its
	 * own list item so grid layouts keep working.
	 */
	public static function betweenPostsBlocks( string $html ): string {
		if ( ! self::automatic() || ! self::isListing() || ! self::betweenPlacements() ) {
			return $html;
		}
		$parts = preg_split( '/(?=<li\b[^>]*\bclass="[^"]*\bwp-block-post\b)/', $html );
		if ( ! is_array( $parts ) || count( $parts ) < 3 ) {
			return $html;
		}
		$out = array_shift( $parts );
		foreach ( $parts as $index => $part ) {
			$slots = self::slotsBefore( $index );
			if ( '' !== $slots ) {
				$out .= '<li class="adn-between-posts">' . $slots . '</li>';
			}
			$out .= $part;
		}
		return $out;
	}

	/** Whether automatic placements (header, footer, in content, theme hooks) appear on this page. */
	public static function automatic(): bool {
		return self::active() && PostAds::allowsAutomatic( PostAds::current() );
	}

	/** Whether ads should appear on the current request at all. */
	public static function active(): bool {
		// A post's "No ads" setting is applied where ad spots are made (Slot::markup), so content
		// source lists still show on it.
		$active = ! is_admin() && ! is_feed() && ! is_robots() && ! is_trackback() && ! is_404() && ! is_customize_preview();
		/**
		 * Filter whether this page shows ads.
		 *
		 * @param bool $active
		 */
		return (bool) apply_filters( 'adn_show_ads', $active );
	}

	public static function register(): void {
		$version = App::version();
		wp_register_style( self::HANDLE, App::url( 'assets/frontend.css' ), array(), $version );
		wp_register_script( self::HANDLE, App::url( 'assets/frontend.js' ), array(), $version, array( 'strategy' => 'defer', 'in_footer' => true ) );

		$config = array(
			'endpoint'   => esc_url_raw( rest_url( Rest::NAMESPACE ) ),
			'breakpoint' => Placements::MOBILE_BREAKPOINT,
			'pageId'     => is_singular() ? get_queried_object_id() : 0,
			'context'    => Targeting::context(), // For ads' targeting.
		);
		// In another site's exchange: it's the loader's remote ad server.
		$remote = \AdNetwork\Exchange\Partner::remote();
		if ( $remote ) {
			$config['remote'] = $remote;
		}
		/**
		 * Filter the loader's settings. An add-on can add a remote ad server for spots this site
		 * has nothing for: `remote` => array( 'url' => …, 'params' => array(…), 'mix' => 0–100 ).
		 * Ads it serves report their views and clicks to the endpoint they come with.
		 *
		 * @since 0.25.0
		 * @param array<string, mixed> $config Loader settings.
		 */
		$config = (array) apply_filters( 'adn_frontend_config', $config );
		// Logged-in pages are rarely cached, so the nonce is fresh; it lets the REST API know who's
		// looking (so admins can be left out of the stats). Cached pages never include one.
		if ( is_user_logged_in() ) {
			$config['nonce'] = wp_create_nonce( 'wp_rest' );
		}
		wp_add_inline_script( self::HANDLE, 'window.adnConfig=' . wp_json_encode( $config ) . ';', 'before' );

		// Styles are tiny and slots reserve their space with them, so load them up front.
		if ( self::active() ) {
			wp_enqueue_style( self::HANDLE );
		}
	}

	/** Load the script only on pages that printed a slot. */
	public static function maybeEnqueue(): void {
		if ( Slot::used() ) {
			wp_enqueue_script( self::HANDLE );
			wp_enqueue_style( self::HANDLE );
		}
	}

	public static function header(): void {
		if ( self::automatic() ) {
			echo Slot::forPlacement( 'header' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	public static function footer(): void {
		if ( self::automatic() ) {
			echo Slot::forPlacement( 'footer' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo self::floating( 'sticky' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo self::floating( 'popup' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * A sticky bar or popup: hidden until the loader has an ad for it (and, for the popup, until it
	 * opens), with a close button. The loader skips it if the visitor closed it recently.
	 */
	public static function floating( string $key ): string {
		$config = Placements::config( $key );
		if ( ! $config || empty( $config['enabled'] ) ) {
			return '';
		}
		$slot = Slot::forPlacement( $key );
		if ( '' === $slot ) {
			return '';
		}
		$close = sprintf(
			'<button type="button" class="adn-float__close" data-adn-close aria-label="%s"><span aria-hidden="true">&times;</span></button>',
			esc_attr__( 'Close ad', 'ad-network' )
		);
		if ( 'popup' === $key ) {
			return sprintf(
				'<div class="adn-float adn-float--popup" data-adn-float="popup" data-adn-lazy data-adn-trigger="%s" data-adn-delay="%d" data-adn-scroll="%d" data-adn-closed-for="%s" hidden><div class="adn-float__box" role="dialog" aria-modal="true" aria-label="%s">%s%s</div></div>',
				esc_attr( (string) $config['trigger'] ),
				(int) $config['delay'],
				(int) $config['scroll'],
				esc_attr( (string) $config['closed_for'] ),
				esc_attr__( 'Advertisement', 'ad-network' ),
				$close,
				$slot
			);
		}
		return sprintf(
			'<div class="adn-float adn-float--sticky adn-float--%s" data-adn-float="sticky" data-adn-closed-for="%s" hidden><div class="adn-float__box">%s%s</div></div>',
			esc_attr( 'top' === $config['position'] ? 'top' : 'bottom' ),
			esc_attr( (string) $config['closed_for'] ),
			$close,
			$slot
		);
	}

	/**
	 * Insert the in-content slot after paragraph N of the main post, if the post is long enough,
	 * and custom placements before the content, after it, or after their paragraph.
	 */
	public static function inContent( string $content ): string {
		if ( ! self::automatic() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		if ( ! in_array( get_post_type(), (array) Settings::get( 'content_types' ), true ) ) {
			return $content;
		}

		$config = Placements::config( 'in_content' );
		if ( $config && ! empty( $config['enabled'] ) ) {
			$content = self::insertAfterParagraph( $content, Slot::forPlacement( 'in_content' ), (int) $config['paragraph'] );
		}

		foreach ( Placements::customAt( Placements::LOC_AFTER_PARAGRAPH ) as $placement ) {
			$key    = (string) $placement['key'];
			$config = Placements::config( $key );
			if ( $config && ! empty( $config['enabled'] ) ) {
				$content = self::insertAfterParagraph( $content, Slot::forPlacement( $key ), (int) ( $config['paragraph'] ?? 3 ) );
			}
		}
		foreach ( Placements::customAt( Placements::LOC_BEFORE_CONTENT ) as $placement ) {
			$content = Slot::forPlacement( (string) $placement['key'] ) . $content;
		}
		foreach ( Placements::customAt( Placements::LOC_AFTER_CONTENT ) as $placement ) {
			$content .= Slot::forPlacement( (string) $placement['key'] );
		}
		return $content;
	}

	/**
	 * Put markup after the Nth closing </p>. Content with fewer paragraphs is left alone: an ad at
	 * the very end of a short post looks like part of the footer.
	 */
	public static function insertAfterParagraph( string $content, string $insert, int $n ): string {
		if ( '' === $insert || $n < 1 ) {
			return $content;
		}
		$parts = preg_split( '#(</p>)#i', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $content;
		}
		$closings = intdiv( count( $parts ) - 1, 2 );
		if ( $closings <= $n ) {
			return $content;
		}
		$out   = '';
		$count = 0;
		foreach ( $parts as $part ) {
			$out .= $part;
			if ( 0 === strcasecmp( $part, '</p>' ) && ++$count === $n ) {
				$out .= $insert;
			}
		}
		return $out;
	}
}
