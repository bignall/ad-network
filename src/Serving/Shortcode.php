<?php
/**
 * [adn_slot] shortcode, usable in posts, Etch and any builder that renders shortcodes.
 *
 *   [adn_slot source="pulse-question/recent-answers" count="6"]   A content source's list.
 *   [adn_slot source="home-posts" count="3" look="cards"]   Looks: links, cards, excerpts.
 *   [adn_slot source="adn/posts" category="12"]             Other attributes go to the source.
 *   [adn_slot category="hero"]                              Any ad in the category, any size.
 *   [adn_slot category="hero" size="leaderboard"]           Ads in the category of that size.
 *   [adn_slot placement="sidebar"]                          Use a placement's settings.
 *   [adn_slot size="medium_rectangle"]                      Any enabled size.
 *   [adn_slot size="leaderboard" mobile="mobile_banner"]    Different size below 768px.
 *   [adn_slot size="half_page" mobile="none"]               Hidden on phones.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Serving;

final class Shortcode {

	public static function init(): void {
		add_shortcode( 'adn_slot', array( self::class, 'render' ) );
	}

	/**
	 * @param array<string, string>|string $atts Attributes.
	 */
	public static function render( $atts ): string {
		if ( ! Frontend::active() ) {
			return '';
		}
		$atts = is_array( $atts ) ? $atts : array();
		if ( ! empty( $atts['source'] ) ) {
			// Anything else is for the source (look, and its own args); each source cleans its own.
			$args = array_diff_key( $atts, array_flip( array( 'source', 'count' ) ) );
			return Slot::forSource( (string) $atts['source'], (int) ( $atts['count'] ?? 6 ), $args );
		}
		$args = array_intersect_key( $atts, array_flip( array( 'placement', 'category', 'size', 'mobile' ) ) );
		return Slot::fromArgs( $args );
	}
}
