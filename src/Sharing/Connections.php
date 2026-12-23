<?php
/**
 * Connected sites: a copy of another site's ads, kept up to date.
 *
 * Each connection is another site's address and a key it made (Ads → Share & import there), and
 * which of its categories to take: all of them, or only some. Every 15 minutes, when a connection is
 * saved, and with "Sync now", this site reads that site's feed and imports its ads (see AdsReceiver
 * and Importer): new ones are added and published, changed ones updated, and ones that are gone (or
 * no longer in a chosen category) deleted. Their images are copied into the media library and
 * removed when no longer used.
 *
 * Synced ads are ordinary ads here, in categories with the same slugs as on the other site, so
 * they take turns with this site's own ads by rating. Pausing one (Draft) sticks; edits made here
 * last until the other site changes the ad. They aren't shared on from this site's own feed.
 *
 * If a site can't be reached, its ads stay as they were and the page shows the error.
 *
 * The connections, syncing and status are WP Site Sync's (see Sync); this class adds what's about ads.
 * Settings: option adn_share, { connections: [ { id, site, key, mode: all|some, categories, trusted } ] }.
 * Status of each (last sync, its categories): option adn_share_status.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sharing;

use AdNetwork\Ads;

final class Connections {

	public const OPTION        = 'adn_share';
	public const STATUS_OPTION = 'adn_share_status';

	/** Cron. */
	public const HOOK     = 'adn_sync_connections';
	public const SCHEDULE = 'adn_quarter_hour';
	public const INTERVAL = 15 * MINUTE_IN_SECONDS;

	public const MODE_ALL  = 'all';
	public const MODE_SOME = 'some';

	public static function init(): void {
		// On init, so its translated messages aren't loaded too early.
		add_action( 'init', static fn () => Sync::connections()->init(), 0 );
		if ( is_admin() ) {
			add_filter( 'display_post_states', array( self::class, 'states' ), 20, 2 );
			add_action( 'admin_notices', array( self::class, 'editorNotice' ) );
		}
	}

	/**
	 * One connection.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		return Sync::connections()->get( $id );
	}

	/** A connection's name: the other site's name, or its address. */
	public static function name( array $row ): string {
		return Sync::connections()->name( $row );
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
	public static function connectionIds(): array {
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
}
