<?php
/**
 * This site as a partner in another site's exchange: it shows the exchange's ads and its owner
 * earns credits there. Partners need nothing else: running an exchange, and credits, are the Ad
 * Network Credits add-on's (on the exchange site).
 *
 * Joining: under Ads → Settings → Exchange, enter the exchange site's address and the key from its
 * Ads → Credits page. Saving sends the key to the exchange once; what it answers (this site's number
 * there and where to load ads from) is kept in the `adn_exchange_partner` option.
 *
 * Showing: the loader asks the exchange for ads for spots this site has nothing for, and, if a share
 * is set, for that share of spots first. Exchange ads report their views and clicks to the exchange,
 * which counts them and pays this site's owner there. Nothing is counted or stored here.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Exchange;

use AdNetwork\Rest;
use AdNetwork\Settings;

final class Partner {

	/** Option: the exchange this site joined. */
	public const OPTION = 'adn_exchange_partner';

	private const TIMEOUT = 15;

	/**
	 * The exchange this site joined, or null.
	 *
	 * @return array{site: int, name: string, hub: string, hubUrl: string, endpoint: string, key: string, joined: int}|null
	 */
	public static function joined(): ?array {
		$saved = get_option( self::OPTION );
		return is_array( $saved ) && ! empty( $saved['site'] ) && ! empty( $saved['endpoint'] ) ? $saved : null;
	}

	/** Share of spots offered to the exchange first, as a percentage (0: only empty spots). */
	public static function mix(): int {
		return max( 0, min( 100, (int) Settings::get( 'exchange_mix' ) ) );
	}

	/**
	 * What the loader needs, or null when this site isn't in an exchange.
	 *
	 * @return array{endpoint: string, site: int, mix: int}|null
	 */
	public static function config(): ?array {
		$joined = self::joined();
		return $joined ? array(
			'endpoint' => esc_url_raw( (string) $joined['endpoint'] ),
			'site'     => (int) $joined['site'],
			'mix'      => self::mix(),
		) : null;
	}

	/**
	 * The exchange as the loader's remote ad server, or null when this site isn't in one.
	 *
	 * @param array{endpoint: string, site: int, mix: int}|null $exchange config(), or null for this site's.
	 * @return array{url: string, params: array{site: int}, mix: int}|null
	 */
	public static function remote( ?array $exchange = null ): ?array {
		$exchange = func_num_args() ? $exchange : self::config();
		if ( ! $exchange || '' === $exchange['endpoint'] ) {
			return null;
		}
		return array(
			'url'    => untrailingslashit( $exchange['endpoint'] ) . '/exchange/serve',
			'params' => array( 'site' => (int) $exchange['site'] ),
			'mix'    => (int) $exchange['mix'],
		);
	}

	/**
	 * 0.26.0: the partner settings come back from the Ad Network Credits add-on (1.0.0 kept them in
	 * its own option), unless Ad Network still has its own.
	 *
	 * @internal The 0.26.0 migration.
	 */
	public static function takeBack(): void {
		$addon = get_option( 'adn_credits_settings' );
		$mine  = get_option( Settings::OPTION );
		if ( ! is_array( $addon ) || ! is_array( $mine ) ) {
			return;
		}
		$changed = false;
		foreach ( array( 'exchange_hub' => '', 'exchange_mix' => 0 ) as $key => $default ) {
			if ( isset( $addon[ $key ] ) && (string) $addon[ $key ] !== (string) $default && (string) ( $mine[ $key ] ?? $default ) === (string) $default ) {
				$mine[ $key ] = $addon[ $key ];
				$changed      = true;
			}
		}
		if ( $changed ) {
			update_option( Settings::OPTION, $mine );
			Settings::flush();
		}
	}

	/**
	 * Join an exchange with a key from it.
	 *
	 * @param string $hub Exchange site's address.
	 * @param string $key Key.
	 * @return array<string, mixed>|\WP_Error What was saved.
	 */
	public static function join( string $hub, string $key ): array|\WP_Error {
		$hub = esc_url_raw( trim( $hub ) );
		if ( '' === $hub || ! preg_match( '#^https?://#i', $hub ) ) {
			return new \WP_Error( 'adn_exchange_url', __( 'Enter the exchange site\'s address, starting with https://.', 'ad-network' ) );
		}
		if ( Sites::hostOf( $hub ) === Sites::hostOf( home_url() ) ) {
			return new \WP_Error( 'adn_exchange_self', __( 'That\'s this site. Enter the address of the site that runs the exchange.', 'ad-network' ) );
		}
		$args     = array(
			'timeout' => self::TIMEOUT,
			'headers' => array(
				'X-ADN-Key'    => trim( $key ),
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
			),
			'body'    => wp_json_encode( array( 'url' => home_url( '/' ) ) ),
		);
		$response = null;
		foreach ( array( trailingslashit( $hub ) . 'wp-json/' . Rest::NAMESPACE . '/exchange/join', add_query_arg( 'rest_route', '/' . Rest::NAMESPACE . '/exchange/join', trailingslashit( $hub ) ) ) as $url ) {
			$response = self::post( $url, $args );
			if ( is_wp_error( $response ) ) {
				/* translators: %s: error message */
				return new \WP_Error( 'adn_exchange_http', sprintf( __( 'Couldn\'t reach the exchange: %s', 'ad-network' ), $response->get_error_message() ) );
			}
			if ( 404 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				break;
			}
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body = is_array( $body ) ? $body : array();
		if ( 200 !== $code || empty( $body['site'] ) || empty( $body['endpoint'] ) ) {
			$message = isset( $body['message'] ) && is_string( $body['message'] ) ? sanitize_text_field( $body['message'] ) : '';
			return new \WP_Error(
				'adn_exchange_join',
				'' !== $message ? $message : (
					404 === $code
						? __( 'That site doesn\'t run an exchange. It needs Ad Network with the Ad Network Credits add-on, and the exchange turned on.', 'ad-network' )
						/* translators: %d: HTTP status code */
						: sprintf( __( 'The exchange answered with an error (%d).', 'ad-network' ), $code )
				)
			);
		}
		$saved = array(
			'site'     => (int) $body['site'],
			'name'     => sanitize_text_field( (string) ( $body['name'] ?? '' ) ),
			'hub'      => sanitize_text_field( (string) ( $body['hub'] ?? '' ) ),
			'hubUrl'   => esc_url_raw( (string) ( $body['hubUrl'] ?? $hub ) ),
			'endpoint' => esc_url_raw( (string) $body['endpoint'] ),
			'key'      => trim( $key ),
			'joined'   => time(),
		);
		update_option( self::OPTION, $saved, false );
		return $saved;
	}

	/** Leave the exchange: this site stops showing its ads. */
	public static function leave(): void {
		delete_option( self::OPTION );
	}

	/**
	 * POST to the exchange. Private-network addresses are allowed on local and development sites, as
	 * for sharing (the adn_share_allow_local filter).
	 *
	 * @param array<string, mixed> $args Request args.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function post( string $url, array $args ) {
		$local = (bool) apply_filters( 'adn_share_allow_local', in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) );
		return $local ? wp_remote_post( $url, $args ) : wp_safe_remote_post( $url, $args );
	}
}
