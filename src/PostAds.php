<?php
/**
 * Ads on one post or page: all of them (the default), only the ones placed on it by hand, or none.
 *
 *   ""        All ads: automatic placements and the spots placed on the page.
 *   "manual"  Only spots placed on the page (Ad Spot block, shortcode, widget, template tag); no
 *             automatic header, footer, in-content, theme hook or other automatic placements.
 *   "none"    No ads at all. Content source lists still show, without the ads mixed into them.
 *
 * Set in the "Ads" box on the post's edit screen (see Admin\PostAdsBox), stored in meta _adn_ads.
 * It applies when that post is the page being viewed; a post shown in a list (blog, archive) has
 * no say over the list page's ads.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

final class PostAds {

	public const META = '_adn_ads';

	public const ALL    = '';
	public const MANUAL = 'manual';
	public const NONE   = 'none';

	/** The setting for a post. */
	public static function get( int $post_id ): string {
		return $post_id > 0 ? self::clean( get_post_meta( $post_id, self::META, true ) ) : self::ALL;
	}

	public static function set( int $post_id, mixed $value ): void {
		$value = self::clean( $value );
		if ( self::ALL === $value ) {
			delete_post_meta( $post_id, self::META );
		} else {
			update_post_meta( $post_id, self::META, $value );
		}
	}

	public static function clean( mixed $value ): string {
		return in_array( $value, array( self::MANUAL, self::NONE ), true ) ? $value : self::ALL;
	}

	/** The setting for the page being viewed: its post's, or "all" off single posts and pages. */
	public static function current(): string {
		return is_singular() ? self::get( (int) get_queried_object_id() ) : self::ALL;
	}

	/** Whether automatic placements may show for a setting. */
	public static function allowsAutomatic( string $setting ): bool {
		return self::ALL === $setting;
	}

	/** Whether any ads may show for a setting. */
	public static function allowsAny( string $setting ): bool {
		return self::NONE !== $setting;
	}

	/**
	 * Post types that get the setting: public ones with an edit screen, other than ads and media.
	 *
	 * @return list<string>
	 */
	public static function postTypes(): array {
		$types = get_post_types(
			array(
				'public'  => true,
				'show_ui' => true,
			)
		);
		return array_values( array_diff( array_keys( $types ), array( Ads::POST_TYPE, 'attachment' ) ) );
	}

	/**
	 * Choices for the edit screen.
	 *
	 * @return array<string, string>
	 */
	public static function choices(): array {
		return array(
			self::ALL    => __( 'Show ads', 'ad-network' ),
			self::MANUAL => __( 'Only ad spots placed on this page', 'ad-network' ),
			self::NONE   => __( 'No ads', 'ad-network' ),
		);
	}
}
