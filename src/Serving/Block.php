<?php
/**
 * The "Ad Spot" block: a placement's slot, or a slot with a category, a size, or both, or a
 * content source's list in one of the built-in looks, rendered on the server.
 *
 * Etch passes blocks from other plugins through to the front end, so the block works on Etch
 * pages too; in Etch's own editor the [adn_slot] shortcode is easier to set up.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Serving;

use AdNetwork\Ads;
use AdNetwork\App;
use AdNetwork\Placements;
use AdNetwork\Settings;
use AdNetwork\Sizes;
use AdNetwork\Sources\CustomSources;
use AdNetwork\Sources\Looks;
use AdNetwork\Sources\RandomPosts;
use AdNetwork\Sources\Sources;

final class Block {

	public const NAME          = 'ad-network/ad-spot';
	public const EDITOR_HANDLE = 'adn-block-editor';

	public static function init(): void {
		add_action( 'init', array( self::class, 'register' ) );
	}

	public static function register(): void {
		$version = App::version();
		wp_register_script(
			self::EDITOR_HANDLE,
			App::url( 'assets/block/editor.js' ),
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n' ),
			$version,
			true
		);
		wp_register_style( self::EDITOR_HANDLE, App::url( 'assets/block/editor.css' ), array(), $version );
		wp_set_script_translations( self::EDITOR_HANDLE, 'ad-network' );

		// The choices are only needed in the editor; build them when its assets load.
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editorData' ) );

		register_block_type(
			dirname( ADN_FILE ) . '/assets/block',
			array( 'render_callback' => array( self::class, 'render' ) )
		);
	}

	public static function editorData(): void {
		$categories = array();
		foreach ( Ads::categoryChoices() as $slug => $name ) {
			$categories[] = array(
				'value' => $slug,
				'label' => $name,
			);
		}
		$sizes = array();
		foreach ( array_keys( Sizes::enabled() ) as $key ) {
			$sizes[] = array(
				'value' => $key,
				'label' => Sizes::label( $key ),
			);
		}
		$placements = array();
		foreach ( Placements::choices() as $key => $label ) {
			$placements[] = array(
				'value'   => $key,
				'label'   => $label,
				'enabled' => Placements::isEnabled( $key ),
			);
		}
		$sources = array();
		foreach ( Sources::all() as $key => $source ) {
			$row       = CustomSources::get( $key );
			$sources[] = array(
				'value' => $key,
				'label' => $source['label'],
				// Only Ad Network's own post lists use the looks; others draw their own.
				'looks' => RandomPosts::SOURCE === $key || ( null !== $row && CustomSources::KIND_POSTS === $row['kind'] ),
			);
		}
		$looks = array();
		foreach ( Looks::all() as $value => $text ) {
			$looks[] = array(
				'value' => $value,
				'label' => $text,
			);
		}
		wp_add_inline_script(
			self::EDITOR_HANDLE,
			'window.adnBlock=' . wp_json_encode(
				array(
					'placements' => $placements,
					'categories' => $categories,
					'sizes'      => $sizes,
					'unknownAny' => Settings::unknownCategoryShowsAny(),
					'sources'    => $sources,
					'looks'      => $looks,
					'maxCount'   => Sources::MAX_COUNT,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public static function render( array $attributes ): string {
		if ( ! Frontend::active() ) {
			return '';
		}
		if ( 'source' === ( $attributes['show'] ?? 'ads' ) ) {
			$source = (string) ( $attributes['source'] ?? '' );
			$args   = array( 'look' => (string) ( $attributes['look'] ?? Looks::LINKS ) );
			$ads    = (string) ( $attributes['ads'] ?? 'source' );
			if ( 'off' === $ads ) {
				$args['ads_every'] = 0;
			} elseif ( 'custom' === $ads ) {
				$args['ads_every']    = (int) ( $attributes['adsEvery'] ?? 4 );
				$args['ads_category'] = (string) ( $attributes['adsCategory'] ?? '' );
				$args['ads_size']     = (string) ( $attributes['adsSize'] ?? '' );
			}
			$slot = '' !== $source ? Slot::forSource( $source, (int) ( $attributes['count'] ?? 3 ), $args ) : '';
			return '' !== $slot ? sprintf( '<div %s>%s</div>', get_block_wrapper_attributes(), $slot ) : '';
		}
		$placement = sanitize_key( (string) ( $attributes['placement'] ?? '' ) );
		$slot      = '' !== $placement ? Slot::forPlacement( $placement ) : Slot::fromArgs(
			array(
				'placement' => 'block',
				'category'  => (string) ( $attributes['category'] ?? '' ),
				'size'      => (string) ( $attributes['size'] ?? '' ),
				'mobile'    => (string) ( $attributes['mobile'] ?? '' ),
			)
		);
		if ( '' === $slot ) {
			return '';
		}
		return sprintf( '<div %s>%s</div>', get_block_wrapper_attributes(), $slot );
	}
}
