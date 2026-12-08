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
 *       "uid": "example.com:42", "title": "...", "url": "https://...", "rating": 4,
 *       "caps": [ { "limit": 3, "period": "day", "per": "ad" } ],
 *       "schedule": { "start": 1767225600, "end": 0, "days": [ 1, 2, 3, 4, 5 ], "from": 540, "to": 1020 },
 *       "targeting": { "include": { "kinds": [ "type:post" ], "terms": [ { "taxonomy": "category", "slug": "food" } ] },
 *                      "exclude": { "kinds": [], "terms": [] }, "device": "", "missing": false },
 *       "categories": [ "hero" ], "modified": "2026-12-01T09:00:00+00:00",
 *       "sizes": [ {
 *         "id": "3f9c1a2b",
 *         "size": { "key": "medium_rectangle", "label": "Medium Rectangle", "width": 300, "height": 250, "format": "rectangle" },
 *         "type": "image" | "html", "third_party": false,
 *         "image": { "url": "https://...", "alt": "...", "name": "banner.png", "data": "<base64, file export only>" },
 *         "html": "..."
 *       } ],
 *       ...and the first size's size, type, third_party and image or html (the shape before 0.13.0)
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
use AdNetwork\Caps;
use AdNetwork\Schedule;
use AdNetwork\Targeting;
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
		/**
		 * Filter which ads go into the sharing feed (Ad Network Credits leaves out members' ads).
		 *
		 * @since 0.25.0
		 * @param list<int> $ids Ad IDs.
		 */
		$ids = array_values( array_map( 'intval', (array) apply_filters( 'adn_feed_ad_ids', array_map( 'intval', $ids ) ) ) );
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
	 * One ad, or null if none of its sizes can be shown.
	 *
	 * The ad's sizes are in "sizes". The first is also given in the ad's own size, type, image or
	 * html and third_party fields, the shape before 0.13.0, so older sites import that one.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function ad( int $id, bool $embed = false ): ?array {
		$sizes = array();
		foreach ( Ads::creatives( $id ) as $creative ) {
			if ( ! Ads::creativeComplete( $id, $creative ) ) {
				continue;
			}
			$entry = self::size( $creative, $embed );
			if ( null !== $entry ) {
				$sizes[] = $entry;
			}
		}
		if ( ! $sizes ) {
			return null;
		}
		$post = get_post( $id );
		return array_merge(
			array(
				'uid'        => self::siteId() . ':' . $id,
				'title'      => (string) get_the_title( $id ),
				'url'        => Ads::clickUrl( $id ),
				'rating'     => Ads::rating( $id ),
				'caps'       => Caps::get( $id ),
				'schedule'   => Schedule::get( $id ),
				'targeting'  => Targeting::export( Targeting::get( $id ) ),
				'categories' => Ads::categories( $id ),
				'modified'   => $post ? (string) get_post_modified_time( 'c', true, $post ) : '',
				'sizes'      => $sizes,
			),
			$sizes[0]
		);
	}

	/**
	 * One size of an ad, or null if its size or image is missing.
	 *
	 * @param array{id: string, size: string, type: string, image_id: int, alt: string, html: string, third_party: int} $creative Size.
	 * @return array<string, mixed>|null
	 */
	private static function size( array $creative, bool $embed ): ?array {
		$size = Sizes::get( $creative['size'] );
		if ( ! $size ) {
			return null;
		}
		$out = array(
			'id'          => $creative['id'],
			'size'        => array(
				'key'    => $creative['size'],
				'label'  => (string) $size['label'],
				'width'  => (int) $size['width'],
				'height' => (int) $size['height'],
				'format' => (string) $size['format'],
			),
			'type'        => $creative['type'],
			'third_party' => (bool) $creative['third_party'],
		);
		if ( Ads::TYPE_HTML === $creative['type'] ) {
			$out['html'] = $creative['html'];
			return $out;
		}
		$file  = (string) get_attached_file( $creative['image_id'] );
		$image = array(
			'url'  => (string) wp_get_attachment_image_url( $creative['image_id'], 'full' ),
			'alt'  => $creative['alt'],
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
