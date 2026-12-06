<?php
/**
 * An empty, correctly sized slot the loader fills in the browser.
 *
 * Slots are rendered empty on purpose: page caches store this HTML, so the ad itself is chosen
 * per visitor by the REST call in assets/frontend.js. The reserved width/height stops the page
 * jumping when the ad arrives.
 *
 * A slot can also take ads of any size from a category. Nothing is reserved then, so the page
 * shifts when the ad arrives: the site admin's choice.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Serving;

use AdNetwork\Ads;
use AdNetwork\Placements;
use AdNetwork\PostAds;
use AdNetwork\Settings;
use AdNetwork\Sizes;
use AdNetwork\Sources\Sources;

final class Slot {

	/** Whether any slot was printed on this page (so the loader script is needed). */
	private static bool $used = false;

	/**
	 * Markup for a configured placement, or '' if it's off.
	 */
	public static function forPlacement( string $placement ): string {
		$config = Placements::config( $placement );
		if ( ! $config || empty( $config['enabled'] ) ) {
			return '';
		}
		return self::markup( $placement, (string) $config['desktop'], (string) $config['mobile'], (string) ( $config['category'] ?? '' ) );
	}

	/**
	 * Markup from template tag / shortcode / block / widget arguments: a placement, a category,
	 * explicit sizes, or a category and sizes.
	 *
	 *   category only        Ads of any size from the category (the page shifts when one loads).
	 *   size (+ category)    Ads of exactly that size (from the category), with the space reserved.
	 *   mobile               Size below 768px: defaults to the same as size; "none" hides the slot.
	 *
	 * @param array<string, mixed> $args placement, category, size, mobile.
	 */
	public static function fromArgs( array $args ): string {
		$placement = sanitize_key( (string) ( $args['placement'] ?? '' ) );
		$category  = sanitize_title( (string) ( $args['category'] ?? '' ) );
		$size      = sanitize_key( (string) ( $args['size'] ?? '' ) );

		if ( '' === $size && '' === $category ) {
			return '' !== $placement ? self::forPlacement( $placement ) : '';
		}
		if ( '' === $size ) {
			$size = Selector::ANY_SIZE;
		}

		$mobile = array_key_exists( 'mobile', $args ) && '' !== (string) $args['mobile'] ? sanitize_key( (string) $args['mobile'] ) : $size;
		return self::markup( '' !== $placement ? $placement : 'manual', $size, 'none' === $mobile ? '' : $mobile, $category );
	}

	/**
	 * A spot for a content source: a list picked on the server now (so it's in the page for
	 * search engines and visitors without JavaScript), which the loader picks again in the
	 * browser when the page came from a cache.
	 *
	 * @param array<string, mixed> $args Args for the source (cleaned by it).
	 */
	public static function forSource( string $source, int $count, array $args = array() ): string {
		$source = Sources::sanitizeKey( $source );
		if ( ! Sources::exists( $source ) ) {
			return '';
		}
		$count = max( 1, min( Sources::MAX_COUNT, $count ) );
		$args  = Sources::cleanArgs( $source, $args );

		self::$used = true;

		return sprintf(
			'<div class="adn-slot adn-slot--source adn-slot--source-%1$s" data-adn-source="%2$s" data-adn-count="%3$d" data-adn-args="%4$s" data-adn-rendered="%5$d"><div class="adn-slot__ad">%6$s</div></div>',
			esc_attr( sanitize_html_class( str_replace( '/', '-', $source ) ) ),
			esc_attr( $source ),
			$count,
			esc_attr( (string) wp_json_encode( (object) $args ) ),
			time(),
			Sources::render( $source, $count, $args )
		);
	}

	/** Whether a size can be asked for: an enabled size, or "any". */
	private static function usable( string $size ): bool {
		return Selector::ANY_SIZE === $size || Sizes::isEnabled( $size );
	}

	/**
	 * Width and height custom properties for one screen size ("d" desktop, "m" mobile).
	 */
	private static function sizeVars( string $prefix, string $size ): string {
		if ( Selector::ANY_SIZE === $size ) {
			return sprintf( '--adn-%1$sw:auto;--adn-%1$sh:auto', $prefix );
		}
		$s = (array) Sizes::get( $size );
		return sprintf( '--adn-%1$sw:%2$dpx;--adn-%1$sh:%3$dpx', $prefix, $s['width'], $s['height'] );
	}

	public static function markup( string $placement, string $desktop, string $mobile, string $category = '' ): string {
		// "No ads" in the post's Ads box: also the ads mixed into content source lists.
		if ( ! PostAds::allowsAny( PostAds::current() ) ) {
			return '';
		}
		$d = '' !== $desktop && self::usable( $desktop );
		$m = '' !== $mobile && self::usable( $mobile );
		if ( ! $d && ! $m ) {
			return '';
		}
		// A category that doesn't exist (a typo, or deleted since) shows any ad, or nothing, as the
		// site admin chose. The server makes the same check when it fills the spot.
		if ( '' !== $category && ! Settings::unknownCategoryShowsAny() && ! Ads::categoryExists( $category ) ) {
			return '';
		}
		// "Any size" needs a category to choose from.
		if ( '' === $category && ( ( $d && Selector::ANY_SIZE === $desktop ) || ( $m && Selector::ANY_SIZE === $mobile ) ) ) {
			return '';
		}

		self::$used = true;

		$style = array();
		$data  = array();
		if ( $d ) {
			$style[] = self::sizeVars( 'd', $desktop );
			$data[]  = sprintf( 'data-adn-desktop="%s"', esc_attr( $desktop ) );
		}
		if ( $m ) {
			$style[] = self::sizeVars( 'm', $mobile );
			$data[]  = sprintf( 'data-adn-mobile="%s"', esc_attr( $mobile ) );
		}
		if ( '' !== $category ) {
			$data[] = sprintf( 'data-adn-category="%s"', esc_attr( $category ) );
		}

		$classes = array( 'adn-slot', 'adn-slot--' . sanitize_html_class( $placement ) );
		if ( '' !== $category ) {
			$classes[] = 'adn-slot--cat-' . sanitize_html_class( $category );
		}
		if ( ! $d ) {
			$classes[] = 'adn-slot--no-desktop';
		}
		if ( ! $m ) {
			$classes[] = 'adn-slot--no-mobile';
		}

		$label = (string) Settings::get( 'label' );

		return sprintf(
			'<div class="%s" data-adn-placement="%s" %s style="%s"%s><div class="adn-slot__ad"></div></div>',
			esc_attr( implode( ' ', $classes ) ),
			esc_attr( $placement ),
			implode( ' ', $data ),
			esc_attr( implode( ';', $style ) ),
			'' !== $label ? ' data-adn-label="' . esc_attr( $label ) . '"' : ''
		);
	}

	public static function used(): bool {
		return self::$used;
	}
}
