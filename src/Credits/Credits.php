<?php
/**
 * Credits as members see them: their name, the balance in the admin bar and a Dashboard box.
 *
 * Credits are called "credits" unless the site renames them under Ads → Settings → Members
 * (points, coins...). Everything shown goes through name() and format(), so a new name shows
 * everywhere.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Credits;

use AdNetwork\Admin\CreditsPage;
use AdNetwork\Members;
use AdNetwork\Settings;

final class Credits {

	/** Longest name kept. */
	public const NAME_LENGTH = 30;

	public static function init(): void {
		add_action( 'admin_bar_menu', array( self::class, 'adminBar' ), 80 );
		add_action( 'wp_dashboard_setup', array( self::class, 'dashboard' ) );
	}

	/**
	 * What credits are called, as the site set it.
	 *
	 * @param int $count How many: 1 (or -1) for the singular name.
	 */
	public static function name( int $count = 2 ): string {
		$one   = trim( (string) Settings::get( 'credit_name_one' ) );
		$many  = trim( (string) Settings::get( 'credit_name' ) );
		$one   = '' !== $one ? $one : __( 'credit', 'ad-network' );
		$many  = '' !== $many ? $many : __( 'credits', 'ad-network' );
		return 1 === abs( $count ) ? $one : $many;
	}

	/**
	 * The name for a heading or menu, with a capital letter.
	 *
	 * @param int $count How many.
	 */
	public static function title( int $count = 2 ): string {
		$name = self::name( $count );
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $name, 0, 1 ) ) . mb_substr( $name, 1 ) : ucfirst( $name );
	}

	/**
	 * An amount with its name, e.g. "120 credits", "1 credit", "-5 credits".
	 *
	 * @param int $amount Amount.
	 */
	public static function format( int $amount ): string {
		return number_format_i18n( $amount ) . ' ' . self::name( $amount );
	}

	/**
	 * A change with its sign, e.g. "+25", "−10".
	 *
	 * @param int $amount Amount.
	 */
	public static function signed( int $amount ): string {
		return ( $amount > 0 ? '+' : ( $amount < 0 ? '−' : '' ) ) . number_format_i18n( abs( $amount ) );
	}

	/**
	 * Clean a name typed in the settings.
	 *
	 * @param mixed $name Name.
	 */
	public static function cleanName( mixed $name ): string {
		$name = sanitize_text_field( (string) $name );
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::NAME_LENGTH ) : substr( $name, 0, self::NAME_LENGTH );
	}

	/**
	 * Members' balance in the admin bar, linking to their Credits page.
	 *
	 * @internal Hooked to `admin_bar_menu`.
	 */
	public static function adminBar( \WP_Admin_Bar $bar ): void {
		if ( ! is_user_logged_in() || ! Members::isMember() ) {
			return;
		}
		$balance = Ledger::balance( get_current_user_id() );
		$bar->add_node(
			array(
				'id'    => 'adn-credits',
				'title' => '<span class="ab-icon dashicons dashicons-tickets-alt" aria-hidden="true" style="top:2px"></span><span class="ab-label">' . esc_html( self::format( $balance ) ) . '</span>',
				'href'  => CreditsPage::url(),
				'meta'  => array(
					/* translators: %s: what credits are called, e.g. "credits" */
					'title' => sprintf( __( 'Your %s', 'ad-network' ), self::name() ),
				),
			)
		);
	}

	/**
	 * A Dashboard box for members: their balance and latest entries.
	 *
	 * @internal Hooked to `wp_dashboard_setup`.
	 */
	public static function dashboard(): void {
		if ( ! Members::isMember() ) {
			return;
		}
		wp_add_dashboard_widget(
			'adn_credits',
			/* translators: %s: what credits are called, e.g. "credits" */
			sprintf( __( 'Your %s', 'ad-network' ), self::name() ),
			array( self::class, 'renderDashboard' )
		);
		// First on the Dashboard, above Activity (unless the member has moved it since).
		global $wp_meta_boxes;
		$core = $wp_meta_boxes['dashboard']['normal']['core'] ?? null;
		if ( is_array( $core ) && isset( $core['adn_credits'] ) ) {
			$wp_meta_boxes['dashboard']['normal']['core'] = array( 'adn_credits' => $core['adn_credits'] ) + $core; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The documented way to order Dashboard boxes.
		}
	}

	/** @internal Prints the Dashboard box. */
	public static function renderDashboard(): void {
		$user    = get_current_user_id();
		$balance = Ledger::balance( $user );
		$latest  = Ledger::entries( array( 'user_id' => $user, 'per_page' => 5 ) )['rows'];

		printf(
			'<p class="adn-credits-balance%s"><strong>%s</strong></p>',
			$balance < 0 ? ' adn-credits-balance--low' : '',
			esc_html( self::format( $balance ) )
		);
		if ( ! $latest ) {
			/* translators: %s: what credits are called, e.g. "credits" */
			echo '<p>' . esc_html( sprintf( __( 'No %s yet.', 'ad-network' ), self::name() ) ) . '</p>';
		} else {
			echo '<ul class="adn-credits-latest">';
			foreach ( $latest as $row ) {
				printf(
					'<li><span class="adn-credits-amount%1$s">%2$s</span> %3$s <span class="adn-credits-when">%4$s</span></li>',
					(int) $row->amount < 0 ? ' adn-credits-amount--out' : '',
					esc_html( self::signed( (int) $row->amount ) ),
					esc_html( '' !== (string) $row->note ? (string) $row->note : Ledger::kindLabel( (string) $row->kind ) ),
					esc_html( CreditsPage::when( (string) $row->created_at ) )
				);
			}
			echo '</ul>';
		}
		printf( '<p><a href="%s">%s &rarr;</a></p>', esc_url( CreditsPage::url() ), esc_html__( 'See all', 'ad-network' ) );
	}
}
