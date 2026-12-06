<?php
/**
 * Import ads from another site: from a file it exported, or straight from its feed with a key.
 *
 * Importing again updates the ads that came from the same place (matched by the uid each ad
 * carries) instead of adding copies. Images are copied into this site's media library. Missing
 * categories are made, and a size this site doesn't have is added as a custom size (or matched
 * to one with the same width and height) and turned on.
 *
 * HTML ads with scripts or other active code are imported only if this site allows third-party
 * ad code and the person importing may post unfiltered HTML; otherwise their code is cleaned like
 * any HTML ad saved here.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sharing;

use AdNetwork\Ads;
use AdNetwork\Caps;
use AdNetwork\Schedule;
use AdNetwork\Targeting;
use AdNetwork\Settings;
use AdNetwork\Sizes;

final class Importer {

	/** Meta keys on imported ads. */
	public const META_UID        = '_adn_import_uid';
	public const META_IMAGE      = '_adn_import_image';
	public const META_HASH       = '_adn_import_hash';
	public const META_CONNECTION = '_adn_connection';

	/** Seconds to wait for another site. */
	private const TIMEOUT = 20;

	/** Largest feed or file accepted, in bytes. */
	public const MAX_BYTES = 50 * 1024 * 1024;

	/**
	 * Read a feed document.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function parse( string $json ) {
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || Feed::FORMAT !== ( $data['format'] ?? '' ) || ! is_array( $data['ads'] ?? null ) ) {
			return new \WP_Error( 'adn_import_format', __( 'This isn\'t an Ad Network ads file.', 'ad-network' ) );
		}
		if ( (int) ( $data['version'] ?? 0 ) > Feed::VERSION ) {
			return new \WP_Error( 'adn_import_version', __( 'This file comes from a newer version of Ad Network. Update Ad Network on this site, then try again.', 'ad-network' ) );
		}
		return $data;
	}

	/**
	 * Fetch another site's feed.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function fetch( string $site, string $key ) {
		$site = esc_url_raw( trim( $site ) );
		if ( '' === $site || ! preg_match( '#^https?://#i', $site ) ) {
			return new \WP_Error( 'adn_import_url', __( 'Enter the other site\'s address, starting with https://.', 'ad-network' ) );
		}
		$args = array(
			'timeout'             => self::TIMEOUT,
			'headers'             => array(
				'X-ADN-Key' => trim( $key ),
				'Accept'    => 'application/json',
			),
			'limit_response_size' => self::MAX_BYTES,
		);
		$response = null;
		// Pretty permalinks first, then the form that works without them.
		foreach ( self::feedUrls( $site ) as $url ) {
			$response = self::get( $url, $args );
			if ( is_wp_error( $response ) ) {
				return new \WP_Error( 'adn_import_http', sprintf( /* translators: %s: error message */ __( 'Couldn\'t reach the other site: %s', 'ad-network' ), $response->get_error_message() ) );
			}
			if ( 404 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				break;
			}
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 === $code || 403 === $code ) {
			return new \WP_Error( 'adn_import_key', __( 'The other site didn\'t accept the key. Check it under Ads → Share & import on that site.', 'ad-network' ) );
		}
		if ( 200 !== $code ) {
			return new \WP_Error(
				'adn_import_http',
				404 === $code
					? __( 'The other site doesn\'t share ads. It needs Ad Network 0.11.0 or later.', 'ad-network' )
					/* translators: %d: HTTP status code */
					: sprintf( __( 'The other site answered with an error (%d).', 'ad-network' ), $code )
			);
		}
		return self::parse( (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Where a site's feed may be.
	 *
	 * @return list<string>
	 */
	public static function feedUrls( string $site ): array {
		$base = rtrim( $site, '/' );
		return array(
			$base . '/wp-json/adn/v1/feed',
			$base . '/?rest_route=/adn/v1/feed',
		);
	}

	/**
	 * Import a feed.
	 *
	 * Ads that come from this site (its own ads, shared back) are left out.
	 *
	 * @param array<string, mixed> $feed    From parse() or fetch().
	 * @param array<string, mixed> $options publish (bool): publish new ads (else drafts).
	 *                                      connection (string): the connected site they're synced from.
	 *                                      categories (list<string>|null): only ads in these categories,
	 *                                      and only these categories on them; null for all.
	 *                                      allow_active (bool): keep scripts in HTML ads (default: if
	 *                                      the site allows them and the current user may post them).
	 * @return array{created: int, updated: int, unchanged: int, skipped: int, errors: list<string>, uids: list<string>}
	 */
	public static function import( array $feed, array $options = array() ): array {
		$result     = array(
			'created'   => 0,
			'updated'   => 0,
			'unchanged' => 0,
			'skipped'   => 0,
			'errors'    => array(),
			'uids'      => array(),
		);
		$publish    = ! isset( $options['publish'] ) || (bool) $options['publish'];
		$connection = sanitize_key( (string) ( $options['connection'] ?? '' ) );
		$only       = isset( $options['categories'] ) && is_array( $options['categories'] ) ? array_map( 'strval', $options['categories'] ) : null;
		$own        = Feed::siteId() . ':';
		$names   = array();
		foreach ( (array) ( $feed['categories'] ?? array() ) as $category ) {
			if ( is_array( $category ) && ! empty( $category['slug'] ) ) {
				$names[ sanitize_title( (string) $category['slug'] ) ] = sanitize_text_field( (string) ( $category['name'] ?? $category['slug'] ) );
			}
		}
		$active = isset( $options['allow_active'] )
			? Settings::scriptsAllowed() && (bool) $options['allow_active']
			: Settings::scriptsAllowed() && current_user_can( 'unfiltered_html' );

		foreach ( (array) $feed['ads'] as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$title = sanitize_text_field( (string) ( $raw['title'] ?? '' ) );
			$label = '' !== $title ? $title : __( 'Untitled ad', 'ad-network' );
			$ad    = self::clean( $raw );
			if ( null === $ad ) {
				++$result['skipped'];
				/* translators: %s: ad title */
				$result['errors'][] = sprintf( __( '%s: incomplete, skipped.', 'ad-network' ), $label );
				continue;
			}
			if ( str_starts_with( $ad['uid'], $own ) ) {
				continue; // One of this site's own ads.
			}
			if ( null !== $only ) {
				$ad['categories'] = array_values( array_intersect( $ad['categories'], $only ) );
				if ( ! $ad['categories'] ) {
					continue; // Not in a chosen category.
				}
			}
			$result['uids'][] = $ad['uid'];
			$existing         = self::findByUid( $ad['uid'] );
			$hash             = md5( (string) wp_json_encode( array( $label, $ad, $connection, $active ) ) );
			if ( $existing && get_post_meta( $existing, self::META_HASH, true ) === $hash && Ads::isComplete( $existing ) ) {
				++$result['unchanged'];
				continue;
			}
			$postarr = array(
				'post_type'  => Ads::POST_TYPE,
				'post_title' => $label,
			);
			if ( $existing ) {
				// wp_update_post keeps what isn't given, such as the status (a paused ad stays paused).
				$postarr['ID'] = $existing;
				$id            = wp_update_post( wp_slash( $postarr ), true );
			} else {
				$postarr['post_status'] = $publish ? 'publish' : 'draft';
				$id                     = wp_insert_post( wp_slash( $postarr ), true );
			}
			if ( is_wp_error( $id ) ) {
				++$result['skipped'];
				$result['errors'][] = $label . ': ' . $id->get_error_message();
				continue;
			}
			$id = (int) $id;

			// Each of its sizes: the size here (added if needed), and its image or HTML.
			$creatives = array();
			foreach ( $ad['sizes'] as $raw_size ) {
				$size = self::size( $raw_size['size'] );
				if ( '' === $size ) {
					/* translators: 1: ad title, 2: size, e.g. "300×250" */
					$result['errors'][] = sprintf( __( '%1$s: its %2$s size couldn\'t be added, so that size was left out.', 'ad-network' ), $label, $raw_size['size']['width'] . '×' . $raw_size['size']['height'] );
					continue;
				}
				if ( Ads::TYPE_HTML === $raw_size['type'] ) {
					$html        = Ads::sanitizeHtml( $raw_size['html'], $active );
					$creatives[] = array(
						'id'          => $raw_size['id'],
						'size'        => $size,
						'type'        => Ads::TYPE_HTML,
						'html'        => $html,
						'third_party' => Ads::containsActiveCode( $html ) ? 1 : 0,
					);
					if ( $raw_size['third_party'] && ! $active ) {
						/* translators: %s: ad title */
						$result['errors'][] = sprintf( __( '%s: its ad code was cleaned, since this site doesn\'t allow third-party ad code (Ads → Settings → General).', 'ad-network' ), $label );
					}
					continue;
				}
				$image = self::image( $raw_size['image'], $id, $connection );
				if ( is_wp_error( $image ) ) {
					$result['errors'][] = $label . ': ' . $image->get_error_message();
					continue;
				}
				$creatives[] = array(
					'id'       => $raw_size['id'],
					'size'     => $size,
					'type'     => Ads::TYPE_IMAGE,
					'image_id' => $image,
					'alt'      => $raw_size['image']['alt'],
				);
			}
			if ( ! $creatives ) {
				if ( ! $existing ) {
					wp_delete_post( $id, true );
				}
				++$result['skipped'];
				/* translators: %s: ad title */
				$result['errors'][] = sprintf( __( '%s: none of its sizes could be added, skipped.', 'ad-network' ), $label );
				continue;
			}
			Ads::setCreatives( $id, $creatives );
			Ads::setMeta( $id, 'url', $ad['url'] );
			Ads::setMeta( $id, 'rating', $ad['rating'] );
			Caps::set( $id, $ad['caps'] );
			Schedule::set( $id, $ad['schedule'] );
			Targeting::set( $id, $ad['targeting'] );
			update_post_meta( $id, self::META_UID, $ad['uid'] );
			update_post_meta( $id, self::META_HASH, $hash );
			if ( '' !== $connection ) {
				update_post_meta( $id, self::META_CONNECTION, $connection );
			}

			$terms = array();
			foreach ( $ad['categories'] as $slug ) {
				$term = get_term_by( 'slug', $slug, Ads::TAXONOMY );
				if ( ! $term ) {
					$made = wp_insert_term( $names[ $slug ] ?? $slug, Ads::TAXONOMY, array( 'slug' => $slug ) );
					$term = is_wp_error( $made ) ? null : get_term( (int) $made['term_id'], Ads::TAXONOMY );
				}
				if ( $term instanceof \WP_Term ) {
					$terms[] = (int) $term->term_id;
				}
			}
			wp_set_object_terms( $id, $terms, Ads::TAXONOMY );

			$existing ? ++$result['updated'] : ++$result['created'];
		}
		Ads::flushCache();
		return $result;
	}

	/**
	 * An ad from a feed, cleaned, or null if it's missing something it needs. Its sizes come from
	 * "sizes", or for feeds from before 0.13.0 from the ad's own size, type, image or html fields.
	 * Sizes that are incomplete are left out.
	 *
	 * @param array<string, mixed> $raw Ad.
	 * @return array{uid: string, url: string, rating: int, caps: list<array{limit: int, period: string, per: string}>, schedule: array{start: int, end: int, days: list<int>, from: int, to: int}, targeting: array<string, mixed>, categories: list<string>, sizes: list<array{size: array{key: string, label: string, width: int, height: int, format: string}, type: string, third_party: bool, html: string, image: array{url: string, alt: string, name: string, data: string}}>}|null
	 */
	public static function clean( array $raw ): ?array {
		$ad   = array(
			'uid'        => substr( (string) preg_replace( '/[^A-Za-z0-9.:\/_\-]/', '', (string) ( $raw['uid'] ?? '' ) ), 0, 200 ),
			'url'        => (string) esc_url_raw( (string) ( $raw['url'] ?? '' ), array( 'http', 'https' ) ),
			'rating'     => Ads::clampRating( (int) ( $raw['rating'] ?? Ads::DEFAULT_RATING ) ),
			'caps'       => Caps::clean( is_array( $raw['caps'] ?? null ) ? $raw['caps'] : array() ),
			'schedule'   => Schedule::clean( is_array( $raw['schedule'] ?? null ) ? $raw['schedule'] : array() ),
			// Terms are matched here by taxonomy and slug.
			'targeting'  => Targeting::import( $raw['targeting'] ?? array() ),
			'categories' => array_values( array_unique( array_filter( array_map( static fn ( $c ): string => sanitize_title( (string) $c ), (array) ( $raw['categories'] ?? array() ) ) ) ) ),
			'sizes'      => array(),
		);
		$rows = is_array( $raw['sizes'] ?? null ) ? $raw['sizes'] : array( $raw );
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || count( $ad['sizes'] ) >= Ads::MAX_SIZES ) {
				continue;
			}
			$size = self::cleanSize( $row, '' !== $ad['url'] );
			if ( null === $size ) {
				continue;
			}
			$ad['sizes'][] = $size;
		}
		return '' !== $ad['uid'] && $ad['sizes'] ? $ad : null;
	}

	/**
	 * One size of an ad from a feed, cleaned, or null if it's incomplete.
	 *
	 * @param array<string, mixed> $row      Size.
	 * @param bool                 $has_link Whether the ad has a link (image sizes need one).
	 * @return array{size: array{key: string, label: string, width: int, height: int, format: string}, type: string, third_party: bool, html: string, image: array{url: string, alt: string, name: string, data: string}}|null
	 */
	private static function cleanSize( array $row, bool $has_link ): ?array {
		$size = is_array( $row['size'] ?? null ) ? $row['size'] : array();
		$out  = array(
			// Kept, so a synced copy's versions keep their ids from one sync to the next.
			'id'          => substr( (string) preg_replace( '/[^a-z0-9]/', '', strtolower( is_scalar( $row['id'] ?? null ) ? (string) $row['id'] : '' ) ), 0, 16 ),
			'size'        => array(
				'key'    => substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) ( $size['key'] ?? '' ) ) ), 0, 40 ),
				'label'  => substr( wp_strip_all_tags( (string) ( $size['label'] ?? '' ) ), 0, 100 ),
				'width'  => max( 0, min( Sizes::MAX_DIMENSION, (int) ( $size['width'] ?? 0 ) ) ),
				'height' => max( 0, min( Sizes::MAX_DIMENSION, (int) ( $size['height'] ?? 0 ) ) ),
				'format' => substr( (string) preg_replace( '/[^a-z_]/', '', (string) ( $size['format'] ?? '' ) ), 0, 20 ),
			),
			'type'        => Ads::TYPE_HTML === ( $row['type'] ?? '' ) ? Ads::TYPE_HTML : Ads::TYPE_IMAGE,
			'third_party' => ! empty( $row['third_party'] ),
			'html'        => (string) ( $row['html'] ?? '' ),
			'image'       => array(
				'url'  => (string) esc_url_raw( (string) ( $row['image']['url'] ?? '' ), array( 'http', 'https' ) ),
				'alt'  => sanitize_text_field( (string) ( $row['image']['alt'] ?? '' ) ),
				'name' => sanitize_file_name( (string) ( $row['image']['name'] ?? '' ) ),
				'data' => (string) ( $row['image']['data'] ?? '' ),
			),
		);
		if ( '' === $out['size']['key'] && ( $out['size']['width'] < 1 || $out['size']['height'] < 1 ) ) {
			return null;
		}
		if ( Ads::TYPE_HTML === $out['type'] ) {
			return '' !== trim( $out['html'] ) ? $out : null;
		}
		return $has_link && ( '' !== $out['image']['url'] || '' !== $out['image']['data'] ) ? $out : null;
	}

	/**
	 * This site's key for a size from a feed: the same key with the same dimensions, a size with
	 * the same dimensions, or a new custom size. Turned on if it's off. '' if none can be had.
	 *
	 * @param array{key: string, label: string, width: int, height: int, format: string} $size Size.
	 */
	public static function size( array $size ): string {
		$all = Sizes::all();
		$key = '';
		if ( isset( $all[ $size['key'] ] ) && ( $size['width'] < 1 || ( (int) $all[ $size['key'] ]['width'] === $size['width'] && (int) $all[ $size['key'] ]['height'] === $size['height'] ) ) ) {
			$key = $size['key'];
		} elseif ( $size['width'] > 0 && $size['height'] > 0 ) {
			foreach ( $all as $k => $s ) {
				if ( (int) $s['width'] === $size['width'] && (int) $s['height'] === $size['height'] ) {
					$key = (string) $k;
					break;
				}
			}
		}

		$option = Settings::all();
		$custom = (array) ( $option['custom_sizes'] ?? array() );
		$on     = (array) ( $option['sizes'] ?? array() );
		if ( '' === $key ) {
			if ( $size['width'] < 1 || $size['height'] < 1 ) {
				return '';
			}
			$custom[] = array(
				'key'    => $size['key'],
				'label'  => '' !== $size['label'] ? $size['label'] : sprintf( '%d×%d', $size['width'], $size['height'] ),
				'width'  => $size['width'],
				'height' => $size['height'],
				'format' => $size['format'],
			);
			$custom = Sizes::sanitizeCustom( $custom );
			$last   = end( $custom );
			$key    = is_array( $last ) ? (string) $last['key'] : '';
			if ( '' === $key ) {
				return '';
			}
		} elseif ( in_array( $key, $on, true ) ) {
			return $key;
		}
		if ( ! in_array( $key, $on, true ) ) {
			$on[] = $key;
		}
		$option['custom_sizes'] = array_values( $custom );
		$option['sizes']        = array_values( $on );
		// Through the settings' own cleaning, like a save of the settings page.
		update_option( Settings::OPTION, $option );
		Settings::flush();
		return $key;
	}

	private static function findByUid( string $uid ): int {
		$ids = get_posts(
			array(
				'post_type'        => Ads::POST_TYPE,
				'post_status'      => 'any',
				'numberposts'      => 1,
				'fields'           => 'ids',
				'meta_key'         => self::META_UID, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => $uid, // phpcs:ignore WordPress.DB.SlowDBQuery
				'suppress_filters' => true,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Copy an image into the media library (or reuse the copy made last time).
	 *
	 * @param array{url: string, alt: string, name: string, data: string} $image Image.
	 * @return int|\WP_Error Attachment ID.
	 */
	private static function image( array $image, int $ad_id, string $connection = '' ) {
		$data   = '' !== $image['data'] ? base64_decode( $image['data'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$source = false !== $data ? 'sha1:' . sha1( $data ) : $image['url'];
		$reuse  = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'numberposts'      => 1,
				'fields'           => 'ids',
				'meta_key'         => self::META_IMAGE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => $source, // phpcs:ignore WordPress.DB.SlowDBQuery
				'suppress_filters' => true,
			)
		);
		if ( $reuse ) {
			return (int) $reuse[0];
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$name = '' !== $image['name'] ? $image['name'] : wp_basename( (string) wp_parse_url( $image['url'], PHP_URL_PATH ) );
		$name = '' !== $name ? $name : 'ad-image.png';
		if ( false !== $data ) {
			$tmp = wp_tempnam( $name );
			if ( ! $tmp || false === file_put_contents( $tmp, $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				return new \WP_Error( 'adn_import_image', __( 'Couldn\'t save its image.', 'ad-network' ) );
			}
		} else {
			$tmp = self::download( $image['url'] );
			if ( is_wp_error( $tmp ) ) {
				return new \WP_Error( 'adn_import_image', sprintf( /* translators: %s: error message */ __( 'Couldn\'t copy its image: %s', 'ad-network' ), $tmp->get_error_message() ) );
			}
		}
		$file = array(
			'name'     => $name,
			'tmp_name' => $tmp,
		);
		// Only images.
		$check = wp_check_filetype_and_ext( $tmp, $name );
		if ( empty( $check['type'] ) || ! str_starts_with( (string) $check['type'], 'image/' ) ) {
			wp_delete_file( $tmp );
			return new \WP_Error( 'adn_import_image', __( 'Its image isn\'t an image file.', 'ad-network' ) );
		}
		$id = media_handle_sideload( $file, $ad_id );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}
		update_post_meta( (int) $id, self::META_IMAGE, $source );
		if ( '' !== $connection ) {
			update_post_meta( (int) $id, self::META_CONNECTION, $connection );
		}
		if ( '' !== $image['alt'] ) {
			update_post_meta( (int) $id, '_wp_attachment_image_alt', $image['alt'] );
		}
		return (int) $id;
	}

	/**
	 * Download a file to a temporary path.
	 *
	 * @return string|\WP_Error
	 */
	private static function download( string $url ) {
		$tmp = wp_tempnam( $url );
		if ( ! $tmp ) {
			return new \WP_Error( 'adn_import_tmp', __( 'No temporary folder.', 'ad-network' ) );
		}
		$response = self::get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => self::MAX_BYTES,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			wp_delete_file( $tmp );
			return is_wp_error( $response ) ? $response : new \WP_Error( 'adn_import_http', (string) wp_remote_retrieve_response_code( $response ) );
		}
		return $tmp;
	}

	/**
	 * GET from another site. Addresses on private networks are refused, except on a local or
	 * development site (two local test sites), or when the adn_share_allow_local filter says so.
	 *
	 * @param array<string, mixed> $args Request args.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function get( string $url, array $args ) {
		/**
		 * Allow fetching ads from addresses on private networks (another site on the same server
		 * or network). On by default on local and development sites.
		 *
		 * @param bool $allow
		 */
		$local = (bool) apply_filters( 'adn_share_allow_local', in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) );
		return $local ? wp_remote_get( $url, $args ) : wp_safe_remote_get( $url, $args );
	}
}
