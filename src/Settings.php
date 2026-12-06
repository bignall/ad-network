<?php
/**
 * Plugin settings, stored in one option through WP Foundation's Settings.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

use AdNetwork\Vendor\Bignall\WPFoundation\Settings\Settings as Store;

final class Settings {

	public const OPTION = 'adn_settings';
	public const GROUP  = 'adn-settings';

	/** Raw events are kept at least this long; older days live on in the daily totals. */
	public const MIN_RETENTION_DAYS = 7;

	private static ?Store $store = null;

	/** The settings object, shared with WP Foundation (which adds, registers and removes it). */
	public static function store(): Store {
		if ( null === self::$store ) {
			self::$store = new Store( self::OPTION, self::defaults(), array( self::class, 'sanitize' ), self::GROUP );
		}
		return self::$store;
	}

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return array(
			'sizes'             => Sizes::defaultEnabled(),
			'custom_sizes'      => array(),
			'placements'        => array(),
			'custom_placements' => array(),
			'custom_sources'    => array(),
			'sources'           => array(),
			'allow_scripts'     => 0,
			'label'             => 'Advertisement',
			'new_tab'           => 1,
			'unknown_any'       => 1,
			'content_types'     => array( 'post' ),
			'track'             => 1,
			'ignore_bots'       => 1,
			'track_admins'      => 0,
			'retention_days'    => 90,
			'todo_tasks'        => 1,
			'remove_data'       => 0,
			'advertiser_roles'  => array(),
			'review_email'      => '',
			'credit_name'       => '',
			'credit_name_one'   => '',
			'earn_signup'       => 0,
			'earn_visit'        => 0,
			'earn_comment'      => 0,
			'earn_post'         => 0,
			'earn_daily_limit'  => 0,
			'earn_views'        => 0,
			'earn_click'        => 0,
			'allowance_amount'  => 0,
			'allowance_every'   => 'month',
			'allowance_days'    => 30,
			'price_views'       => 0,
			'price_click'       => 0,
			'low_balance'       => 0,
			'exchange_on'       => 0,
			'exchange_share'    => 70,
			'exchange_mix'      => 0,
			'exchange_hub'      => '',
			'exchange_key'      => '', // Sent to the exchange when saved; never kept here.
			'exchange_leave'    => 0,
		);
	}

	/** @return array<string, mixed> */
	public static function all(): array {
		return self::store()->all();
	}

	public static function get( string $key ): mixed {
		return self::store()->get( $key );
	}

	public static function flush(): void {
		self::store()->flush();
	}

	/**
	 * Whether HTML ads may contain scripts, iframes and other third-party ad code. Site-wide switch;
	 * saving such code also needs the unfiltered_html capability.
	 */
	public static function scriptsAllowed(): bool {
		return (bool) self::get( 'allow_scripts' );
	}

	/** Whether a spot whose category doesn't exist shows any ad (of its size) instead of nothing. */
	public static function unknownCategoryShowsAny(): bool {
		return (bool) self::get( 'unknown_any' );
	}

	public static function init(): void {
		// Registration and cache flushing are WP Foundation's; which ads are servable is ours.
		add_action( 'update_option_' . self::OPTION, array( Ads::class, 'flushCache' ) );
	}

	/**
	 * Clean the submitted settings form.
	 *
	 * @param array<string, mixed> $input   Submitted settings.
	 * @param Store                $current Current settings.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $input, Store $current ): array {
		$out = self::defaults();

		// Custom sizes and placements first: the rest of the form may use ones added in this save.
		$out['custom_sizes']      = Sizes::sanitizeCustom( $input['custom_sizes'] ?? array() );
		$out['custom_placements'] = Placements::sanitizeCustom( $input['custom_placements'] ?? array() );

		$sizes        = Sizes::all( $out['custom_sizes'] );
		$out['sizes'] = array_values( array_intersect( array_map( 'strval', (array) ( $input['sizes'] ?? array() ) ), array_keys( $sizes ) ) );
		// A custom size is turned on when it's added.
		$before = array_column( (array) $current->get( 'custom_sizes' ), 'key' );
		foreach ( $out['custom_sizes'] as $size ) {
			if ( ! in_array( $size['key'], $before, true ) && ! in_array( $size['key'], $out['sizes'], true ) ) {
				$out['sizes'][] = $size['key'];
			}
		}

		$enabled = array_flip( $out['sizes'] );
		foreach ( Placements::all( $out['custom_placements'] ) as $key => $placement ) {
			$in       = is_array( $input['placements'][ $key ] ?? null ) ? $input['placements'][ $key ] : array();
			$category = sanitize_title( (string) ( $in['category'] ?? '' ) );
			$config   = array(
				'enabled'  => empty( $in['enabled'] ) ? 0 : 1,
				'category' => Ads::categoryExists( $category ) ? $category : '',
			);
			foreach ( array( 'desktop', 'mobile' ) as $device ) {
				$size              = sanitize_key( (string) ( $in[ $device ] ?? '' ) );
				$any               = Serving\Selector::ANY_SIZE === $size && '' !== $config['category'];
				$config[ $device ] = isset( $enabled[ $size ] ) || $any ? $size : ( 'mobile' === $device ? '' : (string) $placement['defaults']['desktop'] );
			}
			if ( array_key_exists( 'paragraph', $placement['defaults'] ) ) {
				$config['paragraph'] = max( 1, min( 50, (int) ( $in['paragraph'] ?? $placement['defaults']['paragraph'] ) ) );
			}
			if ( array_key_exists( 'every', $placement['defaults'] ) ) {
				$config['every'] = max( 1, min( 50, (int) ( $in['every'] ?? $placement['defaults']['every'] ) ) );
			}
			$config += Placements::cleanFloat( $in, $placement['defaults'] );
			// A placement added in this save starts on, with its defaults.
			if ( isset( $placement['custom'] ) && ! isset( $input['placements'][ $key ] ) ) {
				$config = $placement['defaults'];
			}
			$out['placements'][ $key ] = $config;
		}

		$out['custom_sources'] = Sources\CustomSources::sanitize( $input['custom_sources'] ?? array() );
		$out['sources']        = Sources\Sources::sanitizeSettings( $input['sources'] ?? array(), (array) $current->get( 'sources' ) );
		// Forget the settings of sources made here and since removed (theirs are the keys without a "/").
		$mine = array_flip( array_column( $out['custom_sources'], 'key' ) );
		foreach ( array_keys( $out['sources'] ) as $key ) {
			if ( ! str_contains( (string) $key, '/' ) && ! isset( $mine[ $key ] ) ) {
				unset( $out['sources'][ $key ] );
			}
		}

		$roles                   = array_keys( Members::roleChoices() );
		$out['advertiser_roles'] = array_values( array_intersect( array_map( 'strval', (array) ( $input['advertiser_roles'] ?? array() ) ), $roles ) );
		$out['review_email']     = (string) sanitize_email( (string) ( $input['review_email'] ?? '' ) );
		$out['credit_name']      = Credits\Credits::cleanName( $input['credit_name'] ?? '' );
		$out['credit_name_one']  = Credits\Credits::cleanName( $input['credit_name_one'] ?? '' );
		foreach ( array( 'earn_signup', 'earn_visit', 'earn_comment', 'earn_post', 'earn_daily_limit', 'earn_views', 'earn_click', 'allowance_amount', 'price_views', 'price_click', 'low_balance' ) as $key ) {
			$out[ $key ] = max( 0, min( 1000000, (int) ( $input[ $key ] ?? 0 ) ) );
		}
		// The exchange: running one here, and this site's part in another's.
		$out['exchange_on']    = empty( $input['exchange_on'] ) ? 0 : 1;
		$out['exchange_share'] = max( 0, min( 100, (int) ( $input['exchange_share'] ?? 70 ) ) );
		$out['exchange_mix']   = max( 0, min( 100, (int) ( $input['exchange_mix'] ?? 0 ) ) );
		$out['exchange_hub']   = esc_url_raw( trim( (string) ( $input['exchange_hub'] ?? $current->get( 'exchange_hub' ) ) ) );
		if ( ! empty( $input['exchange_leave'] ) ) {
			Exchange\Partner::leave();
		}
		$key = trim( (string) ( $input['exchange_key'] ?? '' ) );
		if ( '' !== $key ) {
			$joined = Exchange\Partner::join( $out['exchange_hub'], $key );
			if ( is_wp_error( $joined ) ) {
				add_settings_error( self::OPTION, 'adn_exchange', $joined->get_error_message() );
			} else {
				/* translators: 1: this site's name in the exchange, 2: the exchange site's name */
				add_settings_error( self::OPTION, 'adn_exchange', sprintf( __( 'Joined the exchange on %2$s as %1$s.', 'ad-network' ), $joined['name'], $joined['hub'] ), 'success' );
			}
		}
		$every                  = sanitize_key( (string) ( $input['allowance_every'] ?? '' ) );
		$out['allowance_every'] = in_array( $every, Credits\Allowance::PERIODS, true ) ? $every : 'month';
		$out['allowance_days']  = max( 1, min( 3650, (int) ( $input['allowance_days'] ?? 30 ) ) );

		$out['content_types'] = array_values( array_filter( array_map( 'sanitize_key', (array) ( $input['content_types'] ?? array() ) ), 'post_type_exists' ) );
		$out['label']         = sanitize_text_field( (string) ( $input['label'] ?? '' ) );

		$out['retention_days'] = max( self::MIN_RETENTION_DAYS, min( 3650, (int) ( $input['retention_days'] ?? self::defaults()['retention_days'] ) ) );

		foreach ( array( 'new_tab', 'unknown_any', 'remove_data' ) as $flag ) {
			$out[ $flag ] = empty( $input[ $flag ] ) ? 0 : 1;
		}
		// Settings for optional features keep their saved values while the feature is off, since
		// its fields aren't on the form.
		$optional = array(
			'track'        => Features::TRACKING,
			'ignore_bots'  => Features::TRACKING,
			'track_admins' => Features::TRACKING,
			'todo_tasks'   => Features::TODO,
		);
		foreach ( $optional as $flag => $feature ) {
			$out[ $flag ] = Features::on( $feature ) ? ( empty( $input[ $flag ] ) ? 0 : 1 ) : (int) $current->get( $flag );
		}
		if ( ! Features::on( Features::TRACKING ) ) {
			$out['retention_days'] = (int) $current->get( 'retention_days' );
		}

		// Only someone who could paste scripts themselves may let ads carry them.
		$out['allow_scripts'] = current_user_can( 'unfiltered_html' )
			? ( empty( $input['allow_scripts'] ) ? 0 : 1 )
			: (int) $current->get( 'allow_scripts' );

		return $out;
	}
}
