<?php
/**
 * Turns an ad into the markup the loader drops into its slot.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Serving;

use AdNetwork\Ads;
use AdNetwork\Integrations\LinkCloaker;
use AdNetwork\Settings;
use AdNetwork\Sizes;

final class Renderer {

	/**
	 * Markup for one version of an ad, or '' if it can't be shown right now.
	 *
	 * @param string $creative_id The version to show (its id); '' for the ad's first.
	 */
	public static function render( int $ad_id, string $creative_id = '' ): string {
		$creatives = Ads::creatives( $ad_id );
		$creative  = '' === $creative_id ? ( $creatives[0] ?? null ) : Ads::creative( $ad_id, $creative_id );
		$size      = $creative ? Sizes::get( $creative['size'] ) : null;
		if ( ! $creative || ! $size ) {
			return '';
		}

		// Don't spend a slot on a link the affiliate network has switched off.
		$link_id = (int) Ads::meta( $ad_id, 'link_id' );
		if ( $link_id && LinkCloaker::enabled() && LinkCloaker::isDead( $link_id ) ) {
			return '';
		}

		$html = Ads::TYPE_HTML === $creative['type'] ? self::html( $ad_id, $creative ) : self::image( $ad_id, $creative, $size );

		/**
		 * Filter an ad's markup before it is served.
		 *
		 * @param string $html  Markup.
		 * @param int    $ad_id Ad ID.
		 * @param string $size     Size key shown.
		 * @param string $version  Id of the version shown (an ad can have several of one size).
		 */
		return (string) apply_filters( 'adn_ad_html', $html, $ad_id, $creative['size'], $creative['id'] );
	}

	/**
	 * @param array{image_id: int, alt: string}                             $creative The size's image.
	 * @param array{label: string, width: int, height: int, format: string} $size     Its dimensions.
	 */
	private static function image( int $ad_id, array $creative, array $size ): string {
		$url = Ads::clickUrl( $ad_id );
		$src = wp_get_attachment_image_url( $creative['image_id'], 'full' );
		if ( '' === $url || ! $src ) {
			return '';
		}
		$alt = $creative['alt'];
		if ( '' === $alt ) {
			$alt = get_the_title( $ad_id );
		}
		return sprintf(
			'<a class="adn-image" href="%s"%s rel="%s"><img src="%s" width="%d" height="%d" alt="%s" decoding="async"></a>',
			esc_url( $url ),
			self::target(),
			esc_attr( self::rel() ),
			esc_url( $src ),
			$size['width'],
			$size['height'],
			esc_attr( $alt )
		);
	}

	/**
	 * @param array{html: string, third_party: int} $creative The size's HTML.
	 */
	private static function html( int $ad_id, array $creative ): string {
		$html = $creative['html'];
		if ( '' === trim( $html ) ) {
			return '';
		}

		// {{url}} stands for the ad's link, so one HTML ad can carry the tracked link in several places.
		$html = str_replace( array( '{{url}}', '{{ url }}' ), esc_url( Ads::clickUrl( $ad_id ) ), $html );

		// Third-party ad code is served exactly as pasted; our own HTML may use shortcodes such as
		// [bignall_ol_link slug="…"]Buy now[/bignall_ol_link].
		if ( ! $creative['third_party'] ) {
			$html = do_shortcode( $html );
		}
		return $html;
	}

	/**
	 * An HTML version as the ad editor's preview shows it: cleaned as saving would clean it, with
	 * shortcodes filled in unless it carries third-party code (which is served as pasted), and links
	 * pointing nowhere.
	 *
	 * @return array{html: string, active: bool} active: it has scripts or similar, which the preview doesn't run.
	 */
	public static function preview( string $html, bool $allow_active ): array {
		$html   = Ads::sanitizeHtml( $html, $allow_active );
		$active = Ads::containsActiveCode( $html );
		$html   = str_replace( array( '{{url}}', '{{ url }}' ), '#', $html );
		if ( ! $active ) {
			$html = do_shortcode( $html );
		}
		return array(
			'html'   => $html,
			'active' => $active,
		);
	}

	public static function rel(): string {
		return 'sponsored nofollow noopener';
	}

	private static function target(): string {
		return Settings::get( 'new_tab' ) ? ' target="_blank"' : '';
	}
}
