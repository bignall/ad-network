<?php
/**
 * Partner sites: members add their websites to this site's exchange and get a key for each.
 *
 * A site's key is shown once, when it's added; only a hash is kept. The partner site pastes it
 * into its own Ad Network (Ads → Settings → Exchange) to join. Each site belongs to the member who
 * added it, and what it earns goes to that member's balance.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Exchange;

final class Sites {

	/** Keys look like `adnx_12_<32 letters and digits>`. */
	public const KEY_PREFIX = 'adnx_';

	private static ?SitesTable $table = null;

	public static function table(): SitesTable {
		return self::$table ??= new SitesTable();
	}

	private static function name(): string {
		return self::table()->tableName();
	}

	/**
	 * A web address's host, lower case and without "www.", for matching a site to its pages.
	 *
	 * @param string $url Address.
	 */
	public static function hostOf( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * The hash kept for a key.
	 *
	 * @param string $key Key.
	 */
	public static function hash( string $key ): string {
		return hash_hmac( 'sha256', $key, wp_salt( 'auth' ) );
	}

	/**
	 * Add a site for a member.
	 *
	 * @param int    $user_id Member.
	 * @param string $name    Site name.
	 * @param string $url     Site address.
	 * @return array{id: int, key: string}|\WP_Error The new site and its key (shown once).
	 */
	public static function add( int $user_id, string $name, string $url ): array|\WP_Error {
		global $wpdb;
		$url  = esc_url_raw( trim( $url ) );
		$host = self::hostOf( $url );
		if ( '' === $host || ! preg_match( '#^https?://#i', $url ) ) {
			return new \WP_Error( 'adn_site_url', __( 'Enter the site\'s address, starting with https://.', 'ad-network' ) );
		}
		if ( self::hostOf( home_url() ) === $host ) {
			return new \WP_Error( 'adn_site_self', __( 'That\'s this site. Add a different website.', 'ad-network' ) );
		}
		$taken = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . self::name() . '` WHERE host = %s', $host ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( $taken ) {
			return new \WP_Error( 'adn_site_taken', __( 'That site is already in the exchange.', 'ad-network' ) );
		}
		$name = sanitize_text_field( $name );
		$ok   = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::name(),
			array(
				'user_id'    => $user_id,
				'name'       => substr( '' !== $name ? $name : $host, 0, 100 ),
				'url'        => substr( $url, 0, 255 ),
				'host'       => substr( $host, 0, 190 ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
		if ( ! $ok ) {
			return new \WP_Error( 'adn_site_db', __( 'The site couldn\'t be saved.', 'ad-network' ) );
		}
		$id  = (int) $wpdb->insert_id;
		$key = self::KEY_PREFIX . $id . '_' . wp_generate_password( 32, false );
		$wpdb->update( self::name(), array( 'key_hash' => self::hash( $key ) ), array( 'id' => $id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array(
			'id'  => $id,
			'key' => $key,
		);
	}

	/**
	 * A site, or null.
	 *
	 * @param int $id Site ID.
	 */
	public static function get( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM `' . self::name() . '` WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return $row ?: null;
	}

	/**
	 * The site a key belongs to, or null.
	 *
	 * @param string $key Key.
	 */
	public static function byKey( string $key ): ?object {
		if ( ! preg_match( '/^' . self::KEY_PREFIX . '(\d+)_[A-Za-z0-9]{32}$/', trim( $key ), $m ) ) {
			return null;
		}
		$site = self::get( (int) $m[1] );
		return $site && hash_equals( (string) $site->key_hash, self::hash( trim( $key ) ) ) ? $site : null;
	}

	/**
	 * A member's sites (or everyone's, for 0).
	 *
	 * @param int $user_id Member, or 0 for all.
	 * @return list<object>
	 */
	public static function of( int $user_id = 0 ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $user_id
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . self::name() . '` WHERE user_id = %d ORDER BY name', $user_id ) )
			: $wpdb->get_results( 'SELECT * FROM `' . self::name() . '` ORDER BY name' );
		// phpcs:enable
		return array_values( (array) $rows );
	}

	/**
	 * Remove a site. Its key stops working at once.
	 *
	 * @param int $id Site ID.
	 */
	public static function remove( int $id ): void {
		global $wpdb;
		$wpdb->delete( self::name(), array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Note that a site joined (its key was used) or was seen serving.
	 *
	 * @param int  $id     Site ID.
	 * @param bool $joined Whether it just joined.
	 */
	public static function touch( int $id, bool $joined = false ): void {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$data = $joined ? array( 'joined_at' => $now, 'seen_at' => $now ) : array( 'seen_at' => $now );
		$wpdb->update( self::name(), $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Add to what a site has earned but not been paid, in one SQL statement.
	 *
	 * @param int $id     Site ID.
	 * @param int $owed   Thousandths of a credit.
	 * @param int $views  Views.
	 * @param int $clicks Clicks.
	 */
	public static function addOwed( int $id, int $owed, int $views, int $clicks ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE `' . self::name() . '` SET owed = owed + %d, owed_views = owed_views + %d, owed_clicks = owed_clicks + %d WHERE id = %d', $owed, $views, $clicks, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Sites owed at least one credit.
	 *
	 * @return list<object>
	 */
	public static function owed(): array {
		global $wpdb;
		return array_values( (array) $wpdb->get_results( 'SELECT * FROM `' . self::name() . '` WHERE owed >= 1000' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}
}
