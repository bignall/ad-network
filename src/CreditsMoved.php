<?php
/**
 * Credits and the exchange moved to the Ad Network Credits add-on in 0.25.0.
 *
 * Nothing of theirs is deleted: the ledger and partner-site tables, options, user meta and ad meta
 * stay for the add-on, which uses the same names. Their settings were part of `adn_settings`; on
 * upgrade they're copied to `adn_credits_carryover` for the add-on to take, because the next save
 * of Ad Network's settings drops keys it no longer knows.
 *
 * A site that used them sees a notice on Ad Network's screens until the add-on is active or the
 * notice is dismissed.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

final class CreditsMoved {

	/** Option: credits and exchange settings from before 0.25.0, for the add-on. */
	public const CARRYOVER = 'adn_credits_carryover';

	/** Option: show the "moved" notice. */
	public const NOTICE = 'adn_credits_moved_notice';

	private const DISMISS = 'adn_credits_moved_dismiss';

	/** The settings that moved, with their old defaults. */
	public const KEYS = array(
		'credit_name'      => '',
		'credit_name_one'  => '',
		'earn_signup'      => 0,
		'earn_visit'       => 0,
		'earn_comment'     => 0,
		'earn_post'        => 0,
		'earn_daily_limit' => 0,
		'earn_views'       => 0,
		'earn_click'       => 0,
		'allowance_amount' => 0,
		'allowance_every'  => 'month',
		'allowance_days'   => 30,
		'price_views'      => 0,
		'price_click'      => 0,
		'low_balance'      => 0,
		'exchange_on'      => 0,
		'exchange_share'   => 70,
		'exchange_mix'     => 0,
		'exchange_hub'     => '',
	);

	public static function init(): void {
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::DISMISS, array( self::class, 'dismiss' ) );
	}

	/**
	 * Put the old settings aside, and remember whether the site used credits or the exchange.
	 *
	 * @internal The 0.25.0 migration.
	 */
	public static function carryOver(): void {
		$saved = get_option( Settings::OPTION );
		$saved = is_array( $saved ) ? $saved : array();
		$moved = self::pick( $saved );
		if ( $moved && false === get_option( self::CARRYOVER ) ) {
			update_option( self::CARRYOVER, $moved, false );
		}
		if ( self::used( $moved ) ) {
			update_option( self::NOTICE, 1, false );
		}
	}

	/**
	 * The moved keys found in a settings array.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return array<string, mixed>
	 */
	public static function pick( array $settings ): array {
		return array_intersect_key( $settings, self::KEYS );
	}

	/**
	 * Whether the site used credits or the exchange: a setting changed from its default, a partner
	 * site joined, or anything in the ledger.
	 *
	 * @param array<string, mixed> $moved Moved settings.
	 */
	public static function used( array $moved ): bool {
		foreach ( $moved as $key => $value ) {
			if ( (string) $value !== (string) self::KEYS[ $key ] ) {
				return true;
			}
		}
		if ( get_option( 'adn_exchange_partner' ) ) {
			return true;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'adn_ledger';
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return false;
		}
		return (bool) $wpdb->get_var( "SELECT id FROM `{$table}` LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/** Whether the add-on is running. */
	public static function addonActive(): bool {
		return class_exists( '\\AdNetworkCredits\\App' );
	}

	/**
	 * @internal Hooked to `admin_notices`.
	 */
	public static function notice(): void {
		if ( ! get_option( self::NOTICE ) || self::addonActive() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ( Ads::POST_TYPE !== $screen->post_type && 'plugins' !== $screen->id && 'dashboard' !== $screen->id ) ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS );
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Credits and the exchange have moved to the Ad Network Credits add-on. Install and activate it to keep using them. Nothing has been deleted: balances, history, budgets, partner sites and their settings are all kept for it.', 'ad-network' )
			. ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Don\'t show again', 'ad-network' ) . '</a></p></div>';
	}

	/**
	 * @internal Hooked to `admin_post_adn_credits_moved_dismiss`.
	 */
	public static function dismiss(): void {
		check_admin_referer( self::DISMISS );
		if ( current_user_can( 'manage_options' ) ) {
			delete_option( self::NOTICE );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
