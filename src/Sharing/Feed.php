<?php
/**
 * A site's ads as one JSON document: the shared feed (/wp-json/adn/v1/feed, with a key) and the
 * "Download ads file" export. Another site imports it, or (later) keeps a synced copy.
 *
 *   {
 *     "format": "ad-network/ads", "version": 1,
 *     "site": { "name": "...", "url": "https://..." }, "generated": "2026-12-05T10:00:00+00:00",
 *     "categories": [ { "slug": "hero", "name": "Hero" } ],
 *     "ads": [ {
 *       "uid": "example.com:42", "title": "...", "type": "image" | "html",
 *       "size": { "key": "medium_rectangle", "label": "Medium Rectangle", "width": 300, "height": 250, "format": "rectangle" },
 *       "image": { "url": "https://...", "alt": "...", "name": "banner.png", "data": "<base64, file export only>" },
 *       "html": "...", "url": "https://...", "rating": 4, "categories": [ "hero" ],
 *       "third_party": false, "modified": "2026-12-01T09:00:00+00:00"
 *     } ]
 *   }
 *
 * Only published ads that have everything they need are included, and not ads synced from another
 * site (see Connections). Image ads' links are the
 * links they'd use on this site (cloaked links included). Tracking data never leaves the site.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sharing;

use AdNetwork\Ads;
use AdNetwork\Sizes;

final class Feed {

	public const FORMAT  = 'ad-network/ads';
	public const VERSION = 1;

	/** Largest image put into a file export, in bytes (bigger ones go by address). */
	private const MAX_EMBED_BYTES = 5 * 1024 * 1024;

	/**
	 * The feed.
	 *
	 * @param bool $embed Put image files in the document (for a file export).
	 * @return array<string, mixed>
	 */
	public static function build( bool $embed = false ): array {
		$ids = get_posts(
			array(
				'post_type'        => Ads::POST_TYPE,
				'post_status'      => 'publish',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
				// Not ads synced from another site: they're that site's to share.
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'     => Importer::META_CONNECTION,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		update_meta_cache( 'post', $ids );
		update_object_term_cache( $ids, Ads::POST_TYPE );

		$ads  = array();
		$used = array();
		foreach ( $ids as $id ) {
			$ad = self::ad( (int) $id, $embed );
			if ( null !== $ad ) {
				$ads[] = $ad;
				foreach ( $ad['categories'] as $slug ) {
					$used[ $slug ] = true;
				}
			}
		}

		$categories = array();
		foreach ( Ads::categoryChoices() as $slug => $name ) {
			if ( isset( $used[ $slug ] ) ) {
				$categories[] = array(
					'slug' => (string) $slug,
					'name' => (string) $name,
				);
			}
		}

		return array(
			'format'     => self::FORMAT,
			'version'    => self::VERSION,
			'site'       => array(
				'name' => (string) get_bloginfo( 'name' ),
				'url'  => home_url( '/' ),
			),
			'generated'  => gmdate( 'c' ),
			'categories' => $categories,
			'ads'        => $ads,
		);
	}

	/** This site's prefix for ad IDs in a feed, e.g. "example.com". */
	public static function siteId(): string {
		$parts = wp_parse_url( home_url() );
		return strtolower( (string) ( $parts['host'] ?? 'site' ) ) . ( empty( $parts['path'] ) || '/' === $parts['path'] ? '' : rtrim( (string) $parts['path'], '/' ) );
	}

	/**
	 * One ad, or null if it isn't complete.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function ad( int $id, bool $embed = false ): ?array {
		if ( ! Ads::isComplete( $id ) ) {
			return null;
		}
		$key  = Ads::meta( $id, 'size' );
		$size = Sizes::get( $key );
		if ( ! $size ) {
			return null;
		}
		$post = get_post( $id );
		$type = Ads::type( $id );
		$out  = array(
			'uid'         => self::siteId() . ':' . $id,
			'title'       => (string) get_the_title( $id ),
			'type'        => $type,
			'size'        => array(
				'key'    => $key,
				'label'  => (string) $size['label'],
				'width'  => (int) $size['width'],
				'height' => (int) $size['height'],
				'format' => (string) $size['format'],
			),
			'url'         => Ads::clickUrl( $id ),
			'rating'      => Ads::rating( $id ),
			'categories'  => Ads::categories( $id ),
			'third_party' => Ads::isThirdParty( $id ),
			'modified'    => $post ? (string) get_post_modified_time( 'c', true, $post ) : '',
		);
		if ( Ads::TYPE_HTML === $type ) {
			$out['html'] = Ads::meta( $id, 'html' );
			return $out;
		}
		$image_id = (int) Ads::meta( $id, 'image_id' );
		$file     = (string) get_attached_file( $image_id );
		$image    = array(
			'url'  => (string) wp_get_attachment_image_url( $image_id, 'full' ),
			'alt'  => Ads::meta( $id, 'alt' ),
			'name' => '' !== $file ? wp_basename( $file ) : '',
		);
		if ( '' === $image['url'] ) {
			return null;
		}
		if ( $embed && '' !== $file && is_readable( $file ) && filesize( $file ) <= self::MAX_EMBED_BYTES ) {
			$image['data'] = base64_encode( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		$out['image'] = $image;
		return $out;
	}
}
