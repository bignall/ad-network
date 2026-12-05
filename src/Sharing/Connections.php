<?php
/**
 * Connected sites: a copy of another site's ads, kept up to date.
 *
 * Each connection is another site's address and a key it made (Ads → Share & import there), and
 * which of its categories to take: all of them, or only some. Every 15 minutes, when a connection is
 * saved, and with "Sync now", this site reads that site's feed and imports its ads (see Importer):
 * new ones are added and published, changed ones updated, and ones that are gone (or no longer in a
 * chosen category) deleted. Their images are copied into the media library and removed when no
 * longer used.
 *
 * Synced ads are ordinary ads here, in categories with the same slugs as on the other site, so
 * they take turns with this site's own ads by rating. Pausing one (Draft) sticks; edits made here
 * last until the other site changes the ad. They aren't shared on from this site's own feed.
 *
 * If a site can't be reached, its ads stay as they were and the page shows the error.
 *
 * Settings: option adn_share, { connections: [ { id, site, key, mode: all|some, categories, trusted } ] }.
 * Status of each (last sync, its categories): option adn_share_status.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sharing;

use AdNetwork\Ads;
use AdNetwork\Vendor\Bignall\WPFoundation\Settings\Settings as Store;

final class Connections {

	public const OPTION        = 'adn_share';
	public const STATUS_OPTION = 'adn_share_status';

	/** Cron. */
	public const HOOK     = 'adn_sync_connections';
	public const SCHEDULE = 'adn_quarter_hour';
	public const INTERVAL = 15 * MINUTE_IN_SECONDS;

	public const MAX = 20;

	public const MODE_ALL  = 'all';
	public const MODE_SOME = 'some';

	private const LOCK = 'adn_sync_lock';

	private static ?Store $store = null;

	public static function init(): void {
		add_action( self::HOOK, array( self::class, 'syncAll' ) );
		add_action( 'add_option_' . self::OPTION, static fn ( $name, $value ) => self::saved( array(), (array) $value ), 10, 2 );
		add_action( 'update_option_' . self::OPTION, static fn ( $old, $value ) => self::saved( (array) $old, (array) $value ), 10, 2 );
		if ( is_admin() ) {
			add_filter( 'display_post_states', array( self::class, 'states' ), 20, 2 );
			add_action( 'admin_notices', array( self::class, 'editorNotice' ) );
		}
	}

	public static function store(): Store {
		if ( null === self::$store ) {
			self::$store = new Store( self::OPTION, array( 'connections' => array() ), array( self::class, 'sanitize' ), 'adn-share' );
		}
		return self::$store;
	}

	/**
	 * The connections.
	 *
	 * @return list<array{id: string, site: string, key: string, mode: string, categories: list<string>, trusted: int}>
	 */
	public static function all(): array {
		$rows = self::store()->get( 'connections', array() );
		return is_array( $rows ) ? array_values( array_filter( $rows, static fn ( $r ): bool => is_array( $r ) && ! empty( $r['id'] ) ) ) : array();
	}

	/**
	 * One connection.
	 *
	 * @return array{id: string, site: string, key: string, mode: string, categories: list<string>, trusted: int}|null
	 */
	public static function get( string $id ): ?array {
		foreach ( self::all() as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Clean the submitted connections. A blank key keeps the saved one.
	 *
	 * @param array<string, mixed> $input   Submitted.
	 * @param Store                $current Current settings.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $input, Store $current ): array {
		$saved = array();
		foreach ( (array) $current->get( 'connections', array() ) as $row ) {
			if ( is_array( $row ) && ! empty( $row['id'] ) ) {
				$saved[ (string) $row['id'] ] = $row;
			}
		}
		$out   = array();
		$sites = array();
		foreach ( (array) ( $input['connections'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['remove'] ) || count( $out ) >= self::MAX ) {
				continue;
			}
			$site = self::cleanSite( (string) ( $row['site'] ?? '' ) );
			if ( '' === $site ) {
				continue;
			}
			$id  = sanitize_key( (string) ( $row['id'] ?? '' ) );
			$was = $saved[ $id ] ?? null;
			if ( null === $was ) {
				$id = self::newId( array_merge( array_keys( $saved ), array_column( $out, 'id' ) ) );
			}
			if ( isset( $sites[ $site ] ) ) {
				continue; // Already connected.
			}
			$key = trim( sanitize_text_field( (string) ( $row['key'] ?? '' ) ) );
			if ( '' === $key && null !== $was ) {
				$key = (string) $was['key'];
			}
			$mode  = self::MODE_SOME === ( $row['mode'] ?? '' ) ? self::MODE_SOME : self::MODE_ALL;
			$out[] = array(
				'id'         => $id,
				'site'       => $site,
				'key'        => substr( $key, 0, 100 ),
				'mode'       => $mode,
				'categories' => array_values( array_unique( array_filter( array_map( static fn ( $c ): string => sanitize_title( (string) $c ), (array) ( $row['categories'] ?? array() ) ) ) ) ),
				// Whether its ads may keep scripts: decided by whoever saves (see Importer).
				'trusted'    => current_user_can( 'unfiltered_html' ) ? 1 : 0,
			);
			$sites[ $site ] = true;
		}
		return array( 'connections' => $out );
	}

	/** A site address as saved: http(s), no trailing slash. '' if it isn't one. */
	public static function cleanSite( string $site ): string {
		$site = trim( $site );
		if ( '' !== $site && ! preg_match( '#^https?://#i', $site ) ) {
			$site = 'https://' . $site;
		}
		$site = (string) esc_url_raw( $site, array( 'http', 'https' ) );
		return '' !== (string) wp_parse_url( $site, PHP_URL_HOST ) ? untrailingslashit( $site ) : '';
	}

	/**
	 * After the connections are saved: sync the new and changed ones, and delete the ads of removed ones.
	 *
	 * @param array<string, mixed> $old   Before.
	 * @param array<string, mixed> $value After.
	 */
	public static function saved( array $old, array $value ): void {
		$before = array();
		foreach ( (array) ( $old['connections'] ?? array() ) as $row ) {
			if ( is_array( $row ) && ! empty( $row['id'] ) ) {
				$before[ (string) $row['id'] ] = $row;
			}
		}
		self::store()->flush();
		$now = array();
		foreach ( (array) ( $value['connections'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) ) {
				continue;
			}
			$now[ (string) $row['id'] ] = true;
			$was                        = $before[ (string) $row['id'] ] ?? null;
			if ( null === $was || array_diff_key( $was, array( 'trusted' => 1 ) ) != array_diff_key( $row, array( 'trusted' => 1 ) ) ) { // phpcs:ignore Universal.Operators.StrictComparisons -- Order of keys doesn't matter.
				self::sync( $row );
			}
		}
		foreach ( array_keys( $before ) as $id ) {
			if ( ! isset( $now[ $id ] ) ) {
				self::disconnect( (string) $id );
			}
		}
	}

	/** Sync every connection (cron, and "Sync all now"). */
	public static function syncAll(): void {
		if ( get_transient( self::LOCK ) ) {
			return; // Another sync is running.
		}
		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );
		$ids = array();
		foreach ( self::all() as $row ) {
			$ids[] = $row['id'];
			self::sync( $row );
		}
		// Ads left from connections that are gone (e.g. removed while a sync was running).
		foreach ( self::connectionIds() as $id ) {
			if ( ! in_array( $id, $ids, true ) ) {
				self::disconnect( $id );
			}
		}
		delete_transient( self::LOCK );
	}

	/**
	 * Sync one connection.
	 *
	 * @param array<string, mixed> $row Connection.
	 * @return array<string, mixed> Its status.
	 */
	public static function sync( array $row ): array {
		$id     = (string) $row['id'];
		$status = self::status( $id );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$feed = '' === (string) $row['key']
			? new \WP_Error( 'adn_no_key', __( 'Enter the key the other site made for this one.', 'ad-network' ) )
			: Importer::fetch( (string) $row['site'], (string) $row['key'] );

		$status['checked'] = time();
		if ( is_wp_error( $feed ) ) {
			// Its ads stay as they were.
			$status['ok']      = false;
			$status['message'] = $feed->get_error_message();
			self::setStatus( $id, $status );
			return $status;
		}

		$counts = array();
		foreach ( (array) $feed['ads'] as $ad ) {
			foreach ( is_array( $ad ) ? (array) ( $ad['categories'] ?? array() ) : array() as $slug ) {
				$slug            = sanitize_title( (string) $slug );
				$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + 1;
			}
		}
		$categories = array();
		foreach ( (array) ( $feed['categories'] ?? array() ) as $category ) {
			$slug = is_array( $category ) ? sanitize_title( (string) ( $category['slug'] ?? '' ) ) : '';
			if ( '' !== $slug ) {
				$categories[] = array(
					'slug'  => $slug,
					'name'  => sanitize_text_field( (string) ( $category['name'] ?? $slug ) ),
					'count' => (int) ( $counts[ $slug ] ?? 0 ),
				);
			}
		}

		$result = Importer::import(
			$feed,
			array(
				'publish'      => true,
				'connection'   => $id,
				'categories'   => self::MODE_SOME === $row['mode'] ? (array) $row['categories'] : null,
				'allow_active' => ! empty( $row['trusted'] ),
			)
		);

		// Gone from the other site, or no longer in a chosen category.
		$removed = 0;
		$keep    = array_flip( $result['uids'] );
		foreach ( self::ads( $id ) as $ad_id ) {
			if ( ! isset( $keep[ (string) get_post_meta( $ad_id, Importer::META_UID, true ) ] ) ) {
				wp_delete_post( $ad_id, true );
				++$removed;
			}
		}
		self::pruneImages();
		if ( $removed ) {
			Ads::flushCache();
		}

		$status = array_merge(
			$status,
			array(
				'ok'         => true,
				'synced'     => time(),
				'name'       => sanitize_text_field( (string) ( $feed['site']['name'] ?? '' ) ),
				'categories' => $categories,
				'ads'        => count( self::ads( $id ) ),
				'changed'    => $result['created'] + $result['updated'] + $removed,
				'message'    => implode( ' ', array_slice( $result['errors'], 0, 5 ) ),
			)
		);
		self::setStatus( $id, $status );
		return $status;
	}

	/** Delete a connection's ads, their images and its status. */
	public static function disconnect( string $id ): void {
		foreach ( self::ads( $id ) as $ad_id ) {
			wp_delete_post( $ad_id, true );
		}
		self::pruneImages();
		$all = self::statuses();
		unset( $all[ $id ] );
		update_option( self::STATUS_OPTION, $all, false );
		Ads::flushCache();
	}

	/**
	 * A connection's ads here (any status).
	 *
	 * @return list<int>
	 */
	public static function ads( string $id ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'        => Ads::POST_TYPE,
					'post_status'      => 'any',
					'numberposts'      => -1,
					'fields'           => 'ids',
					'meta_key'         => Importer::META_CONNECTION, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value'       => $id, // phpcs:ignore WordPress.DB.SlowDBQuery
					'suppress_filters' => true,
				)
			)
		);
	}

	/**
	 * Connections that have ads here.
	 *
	 * @return list<string>
	 */
	private static function connectionIds(): array {
		global $wpdb;
		return array_map(
			'strval',
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type = %s", Importer::META_CONNECTION, Ads::POST_TYPE ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
	}

	/** Delete images copied for connections that no ad uses any more. */
	public static function pruneImages(): void {
		global $wpdb;
		$images = array_map(
			'intval',
			get_posts(
				array(
					'post_type'        => 'attachment',
					'post_status'      => 'inherit',
					'numberposts'      => -1,
					'fields'           => 'ids',
					'meta_key'         => Importer::META_CONNECTION, // phpcs:ignore WordPress.DB.SlowDBQuery
					'suppress_filters' => true,
				)
			)
		);
		if ( ! $images ) {
			return;
		}
		$used = array_flip( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", Ads::META['image_id'] ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $images as $image ) {
			if ( ! isset( $used[ $image ] ) ) {
				wp_delete_attachment( $image, true );
			}
		}
	}

	/**
	 * Status of every connection.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function statuses(): array {
		$all = get_option( self::STATUS_OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * A connection's status: checked/synced (times), ok, message, name, categories [{slug, name, count}], ads.
	 *
	 * @return array<string, mixed>
	 */
	public static function status( string $id ): array {
		$status = self::statuses()[ $id ] ?? array();
		return is_array( $status ) ? $status : array();
	}

	/**
	 * @param array<string, mixed> $status Status.
	 */
	private static function setStatus( string $id, array $status ): void {
		$all        = self::statuses();
		$all[ $id ] = $status;
		update_option( self::STATUS_OPTION, $all, false );
	}

	/** A connection's name: the other site's name, or its address. */
	public static function name( array $row ): string {
		$name = (string) ( self::status( (string) $row['id'] )['name'] ?? '' );
		return '' !== $name ? $name : (string) preg_replace( '#^https?://#', '', (string) $row['site'] );
	}

	/**
	 * The connection a synced ad came from, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function forAd( int $ad_id ): ?array {
		$id = (string) get_post_meta( $ad_id, Importer::META_CONNECTION, true );
		return '' !== $id ? self::get( $id ) : null;
	}

	/**
	 * "From {site}" beside synced ads in the Ads list.
	 *
	 * @param array<string, string> $states States.
	 * @return array<string, string>
	 */
	public static function states( array $states, \WP_Post $post ): array {
		if ( Ads::POST_TYPE === $post->post_type ) {
			$row = self::forAd( $post->ID );
			if ( null !== $row ) {
				/* translators: %s: site name */
				$states['adn_synced'] = sprintf( __( 'From %s', 'ad-network' ), self::name( $row ) );
			}
		}
		return $states;
	}

	/** On a synced ad's edit screen: where it comes from and what editing it does. */
	public static function editorNotice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || Ads::POST_TYPE !== $screen->post_type || 'post' !== $screen->base ) {
			return;
		}
		$ad_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$row   = $ad_id ? self::forAd( $ad_id ) : null;
		if ( null === $row ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%1$s</p></div>',
			sprintf(
				/* translators: 1: site name, 2: link to Share & import */
				esc_html__( 'This ad is synced from %1$s. Changes you make here are replaced when that site changes the ad. To stop it showing, switch it to Draft (that stays), or choose which of the site\'s categories to take on %2$s.', 'ad-network' ),
				'<strong>' . esc_html( self::name( $row ) ) . '</strong>',
				'<a href="' . esc_url( \AdNetwork\Admin\SharePage::url( \AdNetwork\Admin\SharePage::TAB_CONNECTIONS ) ) . '">' . esc_html__( 'Share & import', 'ad-network' ) . '</a>'
			)
		);
	}

	/**
	 * @param list<string> $taken Ids in use.
	 */
	private static function newId( array $taken ): string {
		do {
			$id = 'c' . bin2hex( random_bytes( 4 ) );
		} while ( in_array( $id, $taken, true ) );
		return $id;
	}
}
