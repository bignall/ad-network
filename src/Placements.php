<?php
/**
 * Placements: the places on the site an ad can appear, and their settings.
 *
 * Each placement has a desktop size and a mobile size (used below 768px; "" hides the slot on
 * mobile). The site admin turns placements on or off in Ads → Settings.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

final class Placements {

	public const MOBILE_BREAKPOINT = 768;

	/** Where a custom placement goes. */
	public const LOC_MANUAL          = 'manual';          // Only where it's placed by shortcode, block, widget or template tag.
	public const LOC_BEFORE_CONTENT  = 'before_content';  // Before the post content.
	public const LOC_AFTER_CONTENT   = 'after_content';   // After the post content.
	public const LOC_AFTER_PARAGRAPH = 'after_paragraph'; // After paragraph N of the post content.
	public const LOC_BETWEEN_POSTS   = 'between_posts';   // After every N posts on blog, archive and search pages.
	public const LOC_HOOK            = 'hook';            // On a WordPress action hook, by name.

	public const DEFAULT_PRIORITY = 10;

	/** How long a sticky bar or popup stays closed after a visitor closes it. */
	public const CLOSED_FOR = array( 'page', 'visit', 'day', 'week' );

	/** @return array<string, string> "Stays closed for" choices. */
	public static function closedForChoices(): array {
		return array(
			'page'  => __( 'this page only', 'ad-network' ),
			'visit' => __( 'the rest of the visit', 'ad-network' ),
			'day'   => __( 'a day', 'ad-network' ),
			'week'  => __( 'a week', 'ad-network' ),
		);
	}

	/**
	 * A floating placement's options (sticky bar, popup), cleaned. Only the options the placement
	 * has are kept.
	 *
	 * @param array<string, mixed> $in       Submitted options.
	 * @param array<string, mixed> $defaults The placement's defaults.
	 * @return array<string, mixed>
	 */
	public static function cleanFloat( array $in, array $defaults ): array {
		$out = array();
		if ( array_key_exists( 'position', $defaults ) ) {
			$out['position'] = in_array( $in['position'] ?? '', array( 'top', 'bottom' ), true ) ? $in['position'] : $defaults['position'];
		}
		if ( array_key_exists( 'closed_for', $defaults ) ) {
			$out['closed_for'] = in_array( $in['closed_for'] ?? '', self::CLOSED_FOR, true ) ? $in['closed_for'] : $defaults['closed_for'];
		}
		if ( array_key_exists( 'trigger', $defaults ) ) {
			$out['trigger'] = in_array( $in['trigger'] ?? '', array( 'delay', 'scroll' ), true ) ? $in['trigger'] : $defaults['trigger'];
		}
		if ( array_key_exists( 'delay', $defaults ) ) {
			$out['delay'] = max( 0, min( 300, (int) ( $in['delay'] ?? $defaults['delay'] ) ) );
		}
		if ( array_key_exists( 'scroll', $defaults ) ) {
			$out['scroll'] = max( 1, min( 100, (int) ( $in['scroll'] ?? $defaults['scroll'] ) ) );
		}
		return $out;
	}

	/** @return array<string, string> Location => label. */
	public static function locations(): array {
		return array(
			self::LOC_MANUAL          => __( 'Only where I place it (shortcode, block, widget)', 'ad-network' ),
			self::LOC_BEFORE_CONTENT  => __( 'Before post content', 'ad-network' ),
			self::LOC_AFTER_CONTENT   => __( 'After post content', 'ad-network' ),
			self::LOC_AFTER_PARAGRAPH => __( 'After a paragraph of post content', 'ad-network' ),
			self::LOC_BETWEEN_POSTS   => __( 'Between posts on blog and archive pages', 'ad-network' ),
			self::LOC_HOOK            => __( 'At a theme hook', 'ad-network' ),
		);
	}

	/**
	 * Built-in and custom placements.
	 *
	 * @param list<array<string, mixed>>|null $custom Custom placements to use instead of the saved
	 *                                                ones (while saving the settings form).
	 * @return array<string, array{label: string, description: string, formats: list<string>, defaults: array<string, mixed>, custom?: array<string, mixed>}>
	 */
	public static function all( ?array $custom = null ): array {
		$placements = self::builtIn();
		$formats    = array_keys( Sizes::customFormats() );
		foreach ( $custom ?? self::custom() as $def ) {
			if ( isset( $placements[ $def['key'] ] ) ) {
				continue;
			}
			$defaults = array(
				'enabled'  => 1,
				'category' => '',
				'desktop'  => 'medium_rectangle',
				'mobile'   => 'medium_rectangle',
			);
			if ( self::LOC_AFTER_PARAGRAPH === $def['location'] ) {
				$defaults['paragraph'] = 3;
			}
			if ( self::LOC_BETWEEN_POSTS === $def['location'] ) {
				$defaults['every'] = 3;
			}
			$placements[ $def['key'] ] = array(
				'label'       => (string) $def['label'],
				'description' => self::describe( $def ),
				'formats'     => $formats,
				'defaults'    => $defaults,
				'custom'      => $def,
			);
		}

		/**
		 * Add placements. A custom placement is shown with [adn_slot placement="key"].
		 *
		 * @param array<string, array{label: string, description: string, formats: list<string>, defaults: array<string, mixed>}> $placements
		 */
		return (array) apply_filters( 'adn_placements', $placements );
	}

	/**
	 * The site's own placements, from Ads → Settings → Placements.
	 *
	 * @return list<array{key: string, label: string, location: string, hook: string, priority: int}>
	 */
	public static function custom(): array {
		return array_values( array_filter( (array) Settings::get( 'custom_placements' ), 'is_array' ) );
	}

	/**
	 * Custom placements at one location.
	 *
	 * @return list<array{key: string, label: string, location: string, hook: string, priority: int}>
	 */
	public static function customAt( string $location ): array {
		return array_values( array_filter( self::custom(), static fn ( array $p ): bool => $location === ( $p['location'] ?? '' ) ) );
	}

	/** The description shown for a custom placement. */
	private static function describe( array $def ): string {
		$shortcode = sprintf( '[adn_slot placement="%s"]', $def['key'] );
		if ( self::LOC_HOOK === $def['location'] ) {
			/* translators: 1: hook name, 2: priority, 3: shortcode */
			return sprintf( __( 'On the %1$s hook (priority %2$d). Also %3$s.', 'ad-network' ), $def['hook'], $def['priority'], $shortcode );
		}
		if ( self::LOC_MANUAL === $def['location'] ) {
			/* translators: %s: shortcode */
			return sprintf( __( 'Wherever you put the Ad Spot block, the Ad Slot widget or %s.', 'ad-network' ), $shortcode );
		}
		/* translators: 1: location, 2: shortcode */
		return sprintf( __( '%1$s. Also %2$s.', 'ad-network' ), self::locations()[ $def['location'] ] ?? '', $shortcode );
	}

	/**
	 * Clean the custom placements from the settings form. Keys stay the same once made, so
	 * shortcodes that use them keep working when a placement is renamed.
	 *
	 * @param mixed $rows Submitted rows.
	 * @return list<array{key: string, label: string, location: string, hook: string, priority: int}>
	 */
	public static function sanitizeCustom( mixed $rows ): array {
		$out   = array();
		$taken = array_fill_keys( array_merge( array_keys( self::builtIn() ), array( 'manual', 'block' ) ), true );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['remove'] ) ) {
				continue;
			}
			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			if ( '' === $label ) {
				continue;
			}
			$location = sanitize_key( (string) ( $row['location'] ?? '' ) );
			if ( ! isset( self::locations()[ $location ] ) ) {
				$location = self::LOC_MANUAL;
			}
			$hook = self::sanitizeHook( (string) ( $row['hook'] ?? '' ) );
			if ( self::LOC_HOOK === $location && '' === $hook ) {
				$location = self::LOC_MANUAL;
			}
			$key = sanitize_key( (string) ( $row['key'] ?? '' ) );
			if ( '' === $key || isset( $taken[ $key ] ) ) {
				$key = Sizes::uniqueKey( sanitize_key( sanitize_title( $label ) ), $taken );
			}
			$taken[ $key ] = true;
			$out[]         = array(
				'key'      => $key,
				'label'    => $label,
				'location' => $location,
				'hook'     => self::LOC_HOOK === $location ? $hook : '',
				'priority' => max( -9999, min( 9999, (int) ( $row['priority'] ?? self::DEFAULT_PRIORITY ) ) ),
			);
		}
		return $out;
	}

	/** A hook name: letters, digits and _ - / . : only. */
	public static function sanitizeHook( string $hook ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9_\-\/.:]/', '', trim( $hook ) ), 0, 120 );
	}

	/**
	 * The placements that come with the plugin.
	 *
	 * @return array<string, array{label: string, description: string, formats: list<string>, defaults: array<string, mixed>}>
	 */
	public static function builtIn(): array {
		return array(
			'header'     => array(
				'label'       => __( 'Header banner', 'ad-network' ),
				'description' => __( 'At the top of every page, right after the opening <body> tag.', 'ad-network' ),
				'formats'     => array( Sizes::FORMAT_BANNER ),
				'defaults'    => array( 'enabled' => 0, 'category' => '', 'desktop' => 'leaderboard', 'mobile' => 'mobile_banner' ),
			),
			'footer'     => array(
				'label'       => __( 'Footer banner', 'ad-network' ),
				'description' => __( 'At the bottom of every page.', 'ad-network' ),
				'formats'     => array( Sizes::FORMAT_BANNER ),
				'defaults'    => array( 'enabled' => 0, 'category' => '', 'desktop' => 'leaderboard', 'mobile' => 'mobile_banner' ),
			),
			'in_content' => array(
				'label'       => __( 'In content', 'ad-network' ),
				'description' => __( 'Inside posts, after the chosen paragraph.', 'ad-network' ),
				'formats'     => array( Sizes::FORMAT_RECTANGLE, Sizes::FORMAT_BANNER ),
				'defaults'    => array( 'enabled' => 0, 'category' => '', 'desktop' => 'medium_rectangle', 'mobile' => 'medium_rectangle', 'paragraph' => 3 ),
			),
			'sticky'     => array(
				'label'       => __( 'Sticky bar', 'ad-network' ),
				'description' => __( 'Pinned to the bottom (or top) of the screen as the visitor scrolls, with a close button.', 'ad-network' ),
				'formats'     => array( Sizes::FORMAT_BANNER ),
				'defaults'    => array( 'enabled' => 0, 'category' => '', 'desktop' => 'leaderboard', 'mobile' => 'mobile_banner', 'position' => 'bottom', 'closed_for' => 'visit' ),
			),
			'popup'      => array(
				'label'       => __( 'Popup', 'ad-network' ),
				'description' => __( 'In the middle of the screen over a dimmed page, after a delay or once the visitor has scrolled; with a close button.', 'ad-network' ),
				'formats'     => array( Sizes::FORMAT_RECTANGLE, Sizes::FORMAT_VERTICAL, Sizes::FORMAT_BANNER ),
				'defaults'    => array( 'enabled' => 0, 'category' => '', 'desktop' => 'medium_rectangle', 'mobile' => 'medium_rectangle', 'trigger' => 'delay', 'delay' => 5, 'scroll' => 50, 'closed_for' => 'day' ),
			),
			'sidebar'    => array(
				'label'       => __( 'Sidebar', 'ad-network' ),
				'description' => __( 'Wherever you put the Ad Slot widget, [adn_slot placement="sidebar"] or adn_slot( \'sidebar\' ).', 'ad-network' ),
				'formats'     => array( Sizes::FORMAT_RECTANGLE, Sizes::FORMAT_VERTICAL ),
				'defaults'    => array( 'enabled' => 0, 'category' => '', 'desktop' => 'medium_rectangle', 'mobile' => 'medium_rectangle' ),
			),
		);
	}

	/** @return array<string, array<string, mixed>> Default settings for every placement. */
	public static function defaults(): array {
		return array_map( static fn ( array $p ): array => $p['defaults'], self::all() );
	}

	/**
	 * A placement's saved settings, merged over its defaults, or null if it doesn't exist.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function config( string $key ): ?array {
		$all = self::all();
		if ( ! isset( $all[ $key ] ) ) {
			return null;
		}
		$saved = (array) Settings::get( 'placements' );
		return array_merge( $all[ $key ]['defaults'], is_array( $saved[ $key ] ?? null ) ? $saved[ $key ] : array() );
	}

	public static function isEnabled( string $key ): bool {
		$config = self::config( $key );
		return null !== $config && ! empty( $config['enabled'] );
	}

	/**
	 * Sizes that make sense for a placement, among those the site has turned on.
	 *
	 * @return array<string, array{label: string, width: int, height: int, format: string}>
	 */
	public static function sizeChoices( string $key ): array {
		$all = self::all();
		if ( ! isset( $all[ $key ] ) ) {
			return array();
		}
		$formats = $all[ $key ]['formats'];
		return array_filter( Sizes::enabled(), static fn ( array $s ): bool => in_array( $s['format'], $formats, true ) );
	}

	/**
	 * Placements that can be chosen for an ad spot (block, widget): all of them.
	 *
	 * @return array<string, string> Key => label.
	 */
	public static function choices(): array {
		return array_map( static fn ( array $p ): string => (string) $p['label'], self::all() );
	}
}
