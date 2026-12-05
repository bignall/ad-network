<?php
/**
 * Keys that let another site read this site's ads feed. One per site you share with, so each
 * can be revoked on its own. Only a hash is stored; the key is shown once, when it's made.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sharing;

final class Keys {

	public const OPTION = 'adn_share_keys';

	/** Prefix that makes a key recognisable, e.g. adn_3f9c... */
	public const PREFIX = 'adn_';

	/** Record "last used" at most this often, so every feed read doesn't write the database. */
	private const TOUCH_SECONDS = 5 * MINUTE_IN_SECONDS;

	/**
	 * The saved keys (without the keys themselves).
	 *
	 * @return list<array{id: string, label: string, hash: string, created: int, used: int}>
	 */
	public static function all(): array {
		$rows = get_option( self::OPTION, array() );
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : array();
	}

	/**
	 * Make a key. Returns the key itself: show it now, it can't be shown again.
	 */
	public static function create( string $label ): string {
		$key    = self::PREFIX . bin2hex( random_bytes( 20 ) );
		$rows   = self::all();
		$rows[] = array(
			'id'      => bin2hex( random_bytes( 6 ) ),
			'label'   => '' !== trim( $label ) ? sanitize_text_field( $label ) : __( 'Unnamed site', 'ad-network' ),
			'hash'    => self::hash( $key ),
			'created' => time(),
			'used'    => 0,
		);
		update_option( self::OPTION, $rows, false );
		return $key;
	}

	public static function revoke( string $id ): void {
		update_option( self::OPTION, array_values( array_filter( self::all(), static fn ( array $row ): bool => ( $row['id'] ?? '' ) !== $id ) ), false );
	}

	/** Whether a key is one of ours (and note that it was used). */
	public static function verify( string $key ): bool {
		$key = trim( $key );
		if ( ! str_starts_with( $key, self::PREFIX ) || strlen( $key ) > 100 ) {
			return false;
		}
		$hash = self::hash( $key );
		$rows = self::all();
		foreach ( $rows as $i => $row ) {
			if ( hash_equals( (string) ( $row['hash'] ?? '' ), $hash ) ) {
				if ( time() - (int) ( $row['used'] ?? 0 ) > self::TOUCH_SECONDS ) {
					$rows[ $i ]['used'] = time();
					update_option( self::OPTION, $rows, false );
				}
				return true;
			}
		}
		return false;
	}

	/** The key a request carries: X-ADN-Key, or Authorization: Bearer. */
	public static function fromRequest( \WP_REST_Request $request ): string {
		$key = (string) $request->get_header( 'x_adn_key' );
		if ( '' === $key && preg_match( '/^Bearer\s+(\S+)$/i', (string) $request->get_header( 'authorization' ), $m ) ) {
			$key = $m[1];
		}
		return $key;
	}

	private static function hash( string $key ): string {
		return hash_hmac( 'sha256', $key, wp_salt( 'auth' ) );
	}
}
