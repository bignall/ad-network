<?php
/**
 * The "Ads" box on post and page edit screens: show ads, only the spots placed on the page, or none.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Admin;

use AdNetwork\PostAds;

final class PostAdsBox {

	private const NONCE = 'adn_post_ads_nonce';

	public static function init(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ) );
		add_action( 'save_post', array( self::class, 'save' ), 10, 2 );
	}

	public static function add(): void {
		foreach ( PostAds::postTypes() as $type ) {
			add_meta_box( 'adn-post-ads', __( 'Ads', 'ad-network' ), array( self::class, 'render' ), $type, 'side', 'low' );
		}
	}

	public static function render( \WP_Post $post ): void {
		$value = PostAds::get( $post->ID );
		wp_nonce_field( 'adn_post_ads', self::NONCE );
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Ads on this page', 'ad-network' ); ?></legend>
			<?php foreach ( PostAds::choices() as $key => $label ) : ?>
				<p style="margin: 0 0 6px;">
					<label><input type="radio" name="adn_post_ads" value="<?php echo esc_attr( $key ); ?>" <?php checked( $value, $key ); ?>> <?php echo esc_html( $label ); ?></label>
				</p>
			<?php endforeach; ?>
		</fieldset>
		<p class="description"><?php esc_html_e( '"Only ad spots placed on this page" leaves out the automatic header, footer, in-content and other automatic placements, but keeps Ad Spot blocks, shortcodes and widgets.', 'ad-network' ); ?></p>
		<?php
	}

	public static function save( int $post_id, \WP_Post $post ): void {
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), 'adn_post_ads' ) ) {
			return;
		}
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, PostAds::postTypes(), true ) ) {
			return;
		}
		PostAds::set( $post_id, sanitize_key( wp_unslash( (string) ( $_POST['adn_post_ads'] ?? '' ) ) ) );
	}
}
