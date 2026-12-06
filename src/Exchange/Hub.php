<?php
/**
 * This site as an exchange hub: partner sites show members' ads, and earn a share of what the
 * advertisers pay.
 *
 * - **Turning it on:** Ads → Settings → Exchange → "Run an exchange on this site", with the share
 *   partners earn (70% by default). It needs tracking, because the hub counts every view and click
 *   of exchange ads itself.
 * - **Joining:** a member adds their website under Ads → Credits and gets a key. Their site's Ad
 *   Network sends it to `POST /adn/v1/exchange/join` once; the hub checks the key and that the site's
 *   address matches, and answers with the site's number and where to load ads from.
 * - **Serving:** the partner's pages ask `POST /adn/v1/exchange/serve` for ads. Only browsers on the
 *   partner's own address are answered (their Origin). The hub picks from members' ads marked "Also
 *   show on partner sites" that can pay, never the site owner's own ads, never third-party code, and
 *   not ads limited by "Only show on" targeting (that's about this site's pages). Each serve is
 *   recorded here with the placement `x:{site}`, and the ad's views and clicks are reported back to
 *   this hub, so its counts are the only ones that matter.
 * - **Paying:** each view or click of an exchange ad charges the advertiser as usual (Spending), and
 *   adds the partner's share to what its site is owed. Every hour, each site's whole credits become
 *   one entry in its member's history, with fractions carried over.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Exchange;

use AdNetwork\Ads;
use AdNetwork\Caps;
use AdNetwork\Credits\Ledger;
use AdNetwork\Credits\Spending;
use AdNetwork\Features;
use AdNetwork\Rest;
use AdNetwork\Schedule;
use AdNetwork\Serving\Renderer;
use AdNetwork\Serving\Selector;
use AdNetwork\Settings;
use AdNetwork\Sizes;
use AdNetwork\Targeting;
use AdNetwork\Tracking\Events;
use AdNetwork\Tracking\Tokens;
use WP_REST_Request;
use WP_REST_Response;

final class Hub {

	/** Ad meta: the member wants this ad shown on partner sites too. */
	public const AD_META = '_adn_exchange';

	/** Placement recorded for a serve on partner site N: `x:N`. */
	public const PLACEMENT = 'x:';

	/** Most spots one request can ask for. */
	private const MAX_SLOTS = 20;

	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'adn_event_recorded', array( self::class, 'onEvent' ), 20, 3 );
	}

	/** Whether this site runs an exchange. */
	public static function on(): bool {
		return (bool) Settings::get( 'exchange_on' );
	}

	/** Whether it can serve: on, and counting views and clicks. */
	public static function serving(): bool {
		return self::on() && Features::on( Features::TRACKING );
	}

	/** The share partners earn, as a percentage. */
	public static function share(): int {
		return max( 0, min( 100, (int) Settings::get( 'exchange_share' ) ) );
	}

	/**
	 * A partner's share of a cost, in thousandths of a credit.
	 *
	 * @param int $cost    Thousandths the advertiser pays.
	 * @param int $percent Share.
	 */
	public static function shareOf( int $cost, int $percent ): int {
		return intdiv( max( 0, $cost ) * max( 0, min( 100, $percent ) ), 100 );
	}

	/**
	 * Whether a request's Origin is the partner's own address.
	 *
	 * @param string $origin Origin header.
	 * @param string $host   The site's host (without www.).
	 */
	public static function originMatches( string $origin, string $host ): bool {
		return '' !== $host && Sites::hostOf( $origin ) === $host;
	}

	public static function routes(): void {
		register_rest_route(
			Rest::NAMESPACE,
			'/exchange/join',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'join' ),
				'permission_callback' => '__return_true', // The key is checked in the callback.
				'args'                => array(
					'url' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			Rest::NAMESPACE,
			'/exchange/serve',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'serve' ),
				'permission_callback' => '__return_true', // Public, like the site's own ads.
				'args'                => array(
					'site'    => array(
						'type'     => 'integer',
						'required' => true,
					),
					'slots'   => array(
						'type'     => 'array',
						'required' => true,
					),
					'device'  => array(
						'type'    => 'string',
						'default' => 'desktop',
					),
					'exclude' => array(
						'type'    => 'array',
						'default' => array(),
					),
					'seen'    => array(
						'type'    => 'object',
						'default' => array(),
					),
				),
			)
		);
	}

	/**
	 * A partner site joins with its key.
	 *
	 * @param WP_REST_Request $request Request: the key in X-ADN-Key, the site's address in url.
	 */
	public static function join( WP_REST_Request $request ): WP_REST_Response {
		if ( ! self::on() ) {
			return new WP_REST_Response( array( 'message' => __( 'This site doesn\'t run an exchange.', 'ad-network' ) ), 404 );
		}
		$site = Sites::byKey( (string) $request->get_header( 'x_adn_key' ) );
		if ( ! $site ) {
			return new WP_REST_Response( array( 'message' => __( 'The exchange didn\'t accept the key. Check it under Ads → Credits on the exchange site.', 'ad-network' ) ), 403 );
		}
		if ( Sites::hostOf( (string) $request['url'] ) !== (string) $site->host ) {
			return new WP_REST_Response(
				array(
					/* translators: %s: the address the key was made for */
					'message' => sprintf( __( 'This key is for %s. Use it on that site, or add this site under Ads → Credits on the exchange.', 'ad-network' ), $site->host ),
				),
				403
			);
		}
		Sites::touch( (int) $site->id, true );
		return new WP_REST_Response(
			array(
				'site'     => (int) $site->id,
				'name'     => (string) $site->name,
				'hub'      => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'hubUrl'   => home_url( '/' ),
				'endpoint' => rest_url( Rest::NAMESPACE ),
				'serving'  => self::serving(),
			)
		);
	}

	/**
	 * Ads for a partner site's spots.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function serve( WP_REST_Request $request ): WP_REST_Response {
		$out  = array();
		$site = self::serving() ? Sites::get( (int) $request['site'] ) : null;
		if ( $site && ! empty( $site->joined_at ) && self::originMatches( (string) $request->get_header( 'origin' ), (string) $site->host ) ) {
			$device   = 'mobile' === $request['device'] ? 'mobile' : 'desktop';
			$ads      = self::candidates( Ads::servable(), (int) $site->user_id, $device );
			$selector = new Selector( Rest::underCaps( $ads, Caps::views( $request['seen'] ) ) );
			$used     = array_fill_keys( array_filter( array_map( 'absint', (array) $request['exclude'] ) ), true );

			foreach ( array_slice( (array) $request['slots'], 0, self::MAX_SLOTS ) as $slot ) {
				$slot_id = substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $slot['id'] ?? '' ) ), 0, 40 );
				$size    = sanitize_key( (string) ( $slot['size'] ?? '' ) );
				if ( '' === $slot_id || ! Sizes::exists( $size ) ) {
					continue;
				}
				$pick = $selector->fill(
					array(
						$slot_id => array(
							'size'     => $size,
							'category' => Selector::ALL_ADS,
						),
					),
					array_keys( $used )
				)[ $slot_id ];
				if ( null === $pick ) {
					continue;
				}
				$used[ $pick['ad'] ] = true;
				$html                = Renderer::render( $pick['ad'], $pick['creative'] );
				$serve_id            = '' !== $html ? Events::recordServe( $pick['ad'], self::PLACEMENT . $site->id, 0 ) : 0;
				if ( ! $serve_id ) {
					continue;
				}
				$out[ $slot_id ] = array(
					'ad'       => $pick['ad'],
					'html'     => $html,
					'token'    => Tokens::issue( $serve_id, $pick['ad'] ),
					'size'     => $pick['size'],
					'version'  => $pick['creative'],
					'cap'      => Caps::window( Caps::get( $pick['ad'] ) ),
					// Views and clicks are reported here, not to the partner.
					'endpoint' => rest_url( Rest::NAMESPACE ),
				);
			}
			if ( $out ) {
				Sites::touch( (int) $site->id );
			}
		}
		$response = new WP_REST_Response( array( 'ads' => (object) $out ) );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}

	/**
	 * Servable ads that can go to a partner site.
	 *
	 * @param list<array<string, mixed>> $ads    Servable ads.
	 * @param int                        $owner  The partner site's member: their own ads stay off it.
	 * @param string                     $device desktop or mobile.
	 * @return list<array<string, mixed>>
	 */
	public static function candidates( array $ads, int $owner, string $device ): array {
		$now = time();
		$tz  = wp_timezone();
		$out = array();
		foreach ( $ads as $ad ) {
			$id = (int) $ad['id'];
			if ( ! get_post_meta( $id, self::AD_META, true ) || ! Spending::byMember( $id ) || (int) get_post_field( 'post_author', $id ) === $owner ) {
				continue;
			}
			if ( ! empty( $ad['schedule'] ) && ! Schedule::isRunning( Schedule::clean( $ad['schedule'] ), $now, $tz ) ) {
				continue;
			}
			if ( ! empty( $ad['targeting'] ) ) {
				$targeting = Targeting::clean( $ad['targeting'] );
				$limited   = $targeting['include']['kinds'] || $targeting['include']['terms'] || $targeting['include']['posts'];
				if ( $limited || $targeting['missing'] || ( '' !== $targeting['device'] && $targeting['device'] !== $device ) ) {
					continue;
				}
			}
			// No third-party code on other people's sites.
			$ad['creatives'] = array_values( array_filter( $ad['creatives'], static fn ( array $c ): bool => ! Ads::isThirdParty( $id, (string) $c['id'] ) ) );
			if ( ! $ad['creatives'] ) {
				continue;
			}
			$ad['sizes'] = array_values( array_unique( array_column( $ad['creatives'], 'size' ) ) );
			$out[]       = $ad;
		}
		return Spending::affordable( $out );
	}

	/**
	 * Add the partner's share of a view or click on its site to what the site is owed.
	 *
	 * @internal Hooked to `adn_event_recorded`, after Spending has charged the advertiser.
	 *
	 * @param int $ad_id    Ad ID.
	 * @param int $event    Events::VIEW or Events::CLICK.
	 * @param int $serve_id The serve.
	 */
	public static function onEvent( $ad_id, $event, $serve_id ): void {
		global $wpdb;
		$event = (int) $event;
		if ( ! in_array( $event, array( Events::VIEW, Events::CLICK ), true ) || ! Spending::isPaid( (int) $ad_id ) ) {
			return;
		}
		$placement = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT placement FROM `' . Events::table() . '` WHERE id = %d', (int) $serve_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( ! str_starts_with( $placement, self::PLACEMENT ) ) {
			return;
		}
		$share = self::shareOf( Spending::cost( $event, Spending::prices() ), self::share() );
		Sites::addOwed( (int) substr( $placement, strlen( self::PLACEMENT ) ), $share, Events::VIEW === $event ? 1 : 0, Events::CLICK === $event ? 1 : 0 );
	}

	/**
	 * Pay partner sites what they've earned. Runs hourly.
	 *
	 * @return int Credits paid.
	 */
	public static function pay(): int {
		$paid = 0;
		foreach ( Sites::owed() as $site ) {
			$paid += self::paySite( $site );
		}
		return $paid;
	}

	/**
	 * Pay one site its whole credits owed.
	 *
	 * @param object $site Site row.
	 */
	public static function paySite( object $site ): int {
		$credits = intdiv( (int) $site->owed, 1000 );
		if ( $credits <= 0 ) {
			return 0;
		}
		$views  = (int) $site->owed_views;
		$clicks = (int) $site->owed_clicks;
		// Settle first, so a second run can't pay the same views again.
		Sites::addOwed( (int) $site->id, -$credits * 1000, -$views, -$clicks );
		$note = sprintf(
			/* translators: 1: site name, 2: views, 3: clicks */
			_n( '%1$s: %2$s views, %3$s click', '%1$s: %2$s views, %3$s clicks', $clicks, 'ad-network' ),
			(string) $site->name,
			number_format_i18n( $views ),
			number_format_i18n( $clicks )
		);
		$id = Ledger::record( (int) $site->user_id, $credits, Ledger::EARN_EXCHANGE, $note, (int) $site->id, 0 );
		return is_wp_error( $id ) ? 0 : $credits;
	}
}
