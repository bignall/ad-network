<?php
/**
 * REST API for the front-end loader.
 *
 *   GET  /wp-json/adn/v1/feed    This site's ads, for sites with a sharing key (header X-ADN-Key).
 *   POST /wp-json/adn/v1/serve   {"page":12,"slots":[{"id":"s1","placement":"header","category":"hero","size":"leaderboard"}],
 *                                "seen":{"23":[[3600,"leaderboard","c0"]]},   (views of capped ads: age in seconds, size, version; see Caps)
 *                                "context":{"kinds":["type:post"],"terms":[12,3],"post":42},"device":"mobile"}   (the page, for targeting)
 *   POST /wp-json/adn/v1/event   t={token}&e=view|click   (only with the tracking feature)
 *   POST /wp-json/adn/v1/preview {"ad":12,"html":"…"}   (the ad editor's preview; for people who can edit the ad)
 *
 * Serve and event are public: pages are cached for logged-out visitors, so there's no nonce to check. Event
 * reports are protected by the signed token handed out with each served ad instead.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

use AdNetwork\Serving\Renderer;
use AdNetwork\Serving\Selector;
use AdNetwork\Sources\Sources;
use AdNetwork\Tracking\Events;
use AdNetwork\Tracking\Tokens;
use AdNetwork\Tracking\Visitor;
use AdNetwork\Vendor\Bignall\WPSiteSync\FeedRoute;
use WP_REST_Request;
use WP_REST_Response;

final class Rest {

	public const NAMESPACE = 'adn/v1';
	public const MAX_SLOTS = 20;

	/** How many different ads to try for one slot before leaving it empty. */
	private const ATTEMPTS = 3;

	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/** Whether serves, views and clicks are recorded (the tracking feature and the setting). */
	public static function tracking(): bool {
		return Features::on( Features::TRACKING ) && Visitor::shouldTrack();
	}

	public static function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/serve',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'serve' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'page'  => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
					'context' => array(
						// The page being viewed, for targeting (see Targeting::context()).
						'type'    => 'object',
						'default' => array(),
					),
					'device'  => array(
						'type'    => 'string',
						'default' => '',
						'enum'    => array( '', Targeting::DEVICE_DESKTOP, Targeting::DEVICE_MOBILE ),
					),
					'seen'    => array(
						// The visitor's views of capped ads, from their browser (see Caps).
						'type'    => 'object',
						'default' => array(),
					),
					'exclude' => array(
						// Ads already on the page (from an earlier request), so they aren't repeated.
						'type'     => 'array',
						'default'  => array(),
						'maxItems' => 200,
						'items'    => array( 'type' => 'integer' ),
					),
					'slots' => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => self::MAX_SLOTS,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'id'        => array( 'type' => 'string', 'required' => true, 'maxLength' => 40 ),
								'placement' => array( 'type' => 'string', 'maxLength' => 40 ),
								'category'  => array( 'type' => 'string', 'maxLength' => 200 ),
								'size'      => array( 'type' => 'string', 'maxLength' => 40 ),
								'source'    => array( 'type' => 'string', 'maxLength' => 80 ),
								'count'     => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => Sources::MAX_COUNT ),
								'args'      => array( 'type' => 'object' ),
							),
						),
					),
				),
			)
		);

		// The ad editor's preview of an HTML version, as it will look once saved.
		register_rest_route(
			self::NAMESPACE,
			'/preview',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'preview' ),
				'permission_callback' => static function ( WP_REST_Request $request ): bool {
					$ad = (int) $request['ad'];
					return $ad > 0 ? current_user_can( 'edit_post', $ad ) && Ads::POST_TYPE === get_post_type( $ad ) : current_user_can( 'edit_adn_ads' );
				},
				'args'                => array(
					'ad'   => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
					'html' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 200000,
					),
				),
			)
		);

		// This site's ads, for sites it shares them with (a key from Ads → Share & import).
		FeedRoute::register(
			Sharing\Sync::channel(),
			Sharing\Sync::keys(),
			static fn (): array => Sharing\Feed::build(),
			__( 'This site needs a valid sharing key to share its ads.', 'ad-network' )
		);

		if ( ! Features::on( Features::TRACKING ) ) {
			return;
		}

		register_rest_route(
			self::NAMESPACE,
			'/event',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'event' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					't' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 120,
					),
					'e' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'view', 'click' ),
					),
				),
			)
		);
	}

	/** POST /preview: an HTML version cleaned as saving would, with its shortcodes filled in. */
	public static function preview( WP_REST_Request $request ): WP_REST_Response {
		$allow_active = Settings::scriptsAllowed() && current_user_can( 'unfiltered_html' );
		return new WP_REST_Response( Renderer::preview( (string) $request['html'], $allow_active ) );
	}

	public static function serve( WP_REST_Request $request ): WP_REST_Response {
		$page     = (int) $request['page'];
		$track    = self::tracking();
		// A page set to "No ads" in its Ads box gets none, even in lists picked again in the browser.
		$no_ads   = $page > 0 && ! PostAds::allowsAny( PostAds::get( $page ) );
		$ads      = self::targeted( self::running( Ads::servable(), time(), wp_timezone() ), Targeting::cleanContext( $request['context'] ), (string) $request['device'] );
		/**
		 * Filter the ads this request can pick from, after scheduling and targeting. Add-ons use it to
		 * hold some ads back (Ad Network Credits: members' ads that can't pay now).
		 *
		 * @since 0.25.0
		 * @param list<array<string, mixed>> $ads     Servable ads.
		 * @param WP_REST_Request            $request The request.
		 */
		$ads      = array_values( (array) apply_filters( 'adn_servable_ads', $ads, $request ) );
		$selector = new Selector( self::underCaps( $ads, Caps::views( $request['seen'] ) ) );
		$used     = array_fill_keys( array_filter( array_map( 'absint', (array) $request['exclude'] ) ), true );
		$out      = array();

		foreach ( (array) $request['slots'] as $slot ) {
			$slot_id   = substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $slot['id'] ?? '' ) ), 0, 40 );

			// Content sources: a fresh pick of the list. Not ads, so nothing is tracked.
			$source = Sources::sanitizeKey( (string) ( $slot['source'] ?? '' ) );
			if ( '' !== $source ) {
				if ( '' !== $slot_id && Sources::exists( $source ) ) {
					$args            = Sources::cleanArgs( $source, is_array( $slot['args'] ?? null ) ? $slot['args'] : array() );
					$out[ $slot_id ] = array(
						'source' => $source,
						'html'   => Sources::render( $source, (int) ( $slot['count'] ?? 6 ), $args ),
					);
				}
				continue;
			}

			if ( $no_ads ) {
				continue;
			}
			$size      = sanitize_key( (string) ( $slot['size'] ?? '' ) );
			$category  = sanitize_title( (string) ( $slot['category'] ?? '' ) );
			$placement = sanitize_key( (string) ( $slot['placement'] ?? '' ) );
			if ( '' === $slot_id || ! ( Sizes::isEnabled( $size ) || ( Selector::ANY_SIZE === $size && '' !== $category ) ) ) {
				continue;
			}
			if ( '' !== $category && ! Ads::categoryExists( $category ) ) {
				if ( ! Settings::unknownCategoryShowsAny() ) {
					continue;
				}
				$category = Selector::ALL_ADS;
			}
			$want = array(
				'size'     => $size,
				'category' => $category,
			);

			for ( $i = 0; $i < self::ATTEMPTS; $i++ ) {
				$pick = $selector->fill( array( $slot_id => $want ), array_keys( $used ) )[ $slot_id ];
				if ( null === $pick ) {
					break;
				}
				$ad_id          = $pick['ad'];
				$used[ $ad_id ] = true;
				$html           = Renderer::render( $ad_id, $pick['creative'] );
				if ( '' === $html ) {
					continue;
				}

				$serve_id        = $track ? Events::recordServe( $ad_id, $placement, $page ) : 0;
				$out[ $slot_id ] = array(
					'ad'         => $ad_id,
					'html'       => $html,
					'token'      => $serve_id ? Tokens::issue( $serve_id, $ad_id ) : '',
					'size'       => $pick['size'],
					'version'    => $pick['creative'],
					// Seconds the loader should remember views of this ad for its caps (0: none).
					'cap'        => Caps::window( Caps::get( $ad_id ) ),
					'thirdParty' => Ads::isThirdParty( $ad_id, $pick['creative'] ),
				);
				break;
			}
		}

		$response = new WP_REST_Response( array( 'ads' => (object) $out ) );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}

	/**
	 * Servable ads whose targeting allows the page and device.
	 *
	 * @param list<array<string, mixed>>                              $ads     Servable ads.
	 * @param array{kinds: list<string>, terms: list<int>, post: int} $context The page.
	 * @return list<array<string, mixed>>
	 */
	public static function targeted( array $ads, array $context, string $device ): array {
		return array_values(
			array_filter(
				$ads,
				static fn ( array $ad ): bool => empty( $ad['targeting'] ) || Targeting::matches( Targeting::clean( $ad['targeting'] ), $context, $device )
			)
		);
	}

	/**
	 * Servable ads whose schedule has them running now.
	 *
	 * @param list<array<string, mixed>> $ads Servable ads.
	 * @return list<array<string, mixed>>
	 */
	public static function running( array $ads, int $now, \DateTimeZone $tz ): array {
		return array_values(
			array_filter(
				$ads,
				static fn ( array $ad ): bool => empty( $ad['schedule'] ) || Schedule::isRunning( Schedule::clean( $ad['schedule'] ), $now, $tz )
			)
		);
	}

	/**
	 * Servable ads without the versions the visitor has seen as often as the ad's caps allow, and
	 * without ads that have none left.
	 *
	 * @param list<array<string, mixed>>                                   $ads   Servable ads.
	 * @param array<int, list<array{age: int, size: string, version: string}>> $views Views by ad ID.
	 * @return list<array<string, mixed>>
	 */
	public static function underCaps( array $ads, array $views ): array {
		$out = array();
		foreach ( $ads as $ad ) {
			if ( ! empty( $ad['caps'] ) && isset( $views[ $ad['id'] ] ) ) {
				$ad['creatives'] = Caps::allowed( $ad['creatives'], $ad['caps'], $views[ $ad['id'] ] );
				if ( ! $ad['creatives'] ) {
					continue;
				}
				$ad['sizes'] = array_values( array_unique( array_column( $ad['creatives'], 'size' ) ) );
			}
			$out[] = $ad;
		}
		return $out;
	}

	public static function event( WP_REST_Request $request ): WP_REST_Response {
		$data     = Tokens::verify( (string) $request['t'] );
		$recorded = false;
		if ( $data && Visitor::shouldTrack() ) {
			$event    = 'click' === $request['e'] ? Events::CLICK : Events::VIEW;
			$recorded = Events::recordFollowUp( $data['serve_id'], $data['ad_id'], $event );
		}
		$response = new WP_REST_Response( array( 'recorded' => $recorded ) );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}
}
