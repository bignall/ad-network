<?php
/**
 * Ads → Credits.
 *
 * - Administrators see every member's balance, give or take credits by hand, and read the whole
 *   ledger (or one member's).
 * - Members see their own balance and history.
 *
 * The menu item takes the name credits have on this site.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Admin;

use AdNetwork\Ads;
use AdNetwork\App;
use AdNetwork\Credits\Credits;
use AdNetwork\Credits\Ledger;
use AdNetwork\Credits\Spending;
use AdNetwork\Exchange\Hub;
use AdNetwork\Exchange\Sites;
use AdNetwork\Members;

final class CreditsPage {

	public const SLUG = 'adn-credits';

	/** Seeing every balance and changing them. */
	public const MANAGE = 'manage_options';

	private const ACTION = 'adn_credit_adjust';

	private const GIFT = 'adn_credit_gift';

	private const BUDGETS = 'adn_ad_budgets';

	private const SITE_ADD    = 'adn_site_add';
	private const SITE_REMOVE = 'adn_site_remove';

	private const PER_PAGE = 50;

	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'adjust' ) );
		add_action( 'admin_post_' . self::GIFT, array( self::class, 'gift' ) );
		add_action( 'admin_post_' . self::BUDGETS, array( self::class, 'budgets' ) );
		add_action( 'admin_post_' . self::SITE_ADD, array( self::class, 'addSite' ) );
		add_action( 'admin_post_' . self::SITE_REMOVE, array( self::class, 'removeSite' ) );
	}

	/**
	 * @param array<string, scalar> $args Query args.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg(
			array_merge( array( 'post_type' => Ads::POST_TYPE, 'page' => self::SLUG ), $args ),
			admin_url( 'edit.php' )
		);
	}

	public static function menu(): void {
		if ( current_user_can( self::MANAGE ) ) {
			$cap = self::MANAGE;
		} elseif ( Members::isMember() ) {
			$cap = 'read';
		} else {
			return;
		}
		add_submenu_page( 'edit.php?post_type=' . Ads::POST_TYPE, Credits::title(), Credits::title(), $cap, self::SLUG, array( self::class, 'render' ), 3 );
	}

	public static function assets( string $hook ): void {
		if ( str_ends_with( $hook, '_page_' . self::SLUG ) || 'index.php' === $hook ) {
			wp_enqueue_style( 'adn-admin', App::url( 'assets/admin.css' ), array(), App::version() );
		}
	}

	/**
	 * A ledger time (UTC) in the site's date and time format.
	 *
	 * @param string $gmt `Y-m-d H:i:s` in UTC.
	 */
	public static function when( string $gmt ): string {
		$time = strtotime( $gmt . ' UTC' );
		return false === $time ? '' : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * People who can hold credits: members, and anyone who has a balance from before.
	 *
	 * @return list<\WP_User>
	 */
	public static function holders(): array {
		$roles = array_merge( array( Members::ROLE ), Members::extraRoles() );
		$users = array();
		foreach ( get_users( array( 'role__in' => $roles, 'orderby' => 'display_name' ) ) as $user ) {
			$users[ $user->ID ] = $user;
		}
		foreach ( get_users( array( 'meta_key' => Ledger::BALANCE_META, 'orderby' => 'display_name' ) ) as $user ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin screen.
			$users[ $user->ID ] = $user;
		}
		uasort( $users, static fn ( \WP_User $a, \WP_User $b ) => strcasecmp( $a->display_name, $b->display_name ) );
		return array_values( $users );
	}

	/**
	 * Save a change made by hand.
	 *
	 * @internal Hooked to `admin_post_adn_credit_adjust`.
	 */
	public static function adjust(): void {
		if ( ! current_user_can( self::MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'ad-network' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$user   = absint( $_POST['adn_user'] ?? 0 );
		$amount = (int) ( $_POST['adn_amount'] ?? 0 );
		$way    = sanitize_key( wp_unslash( (string) ( $_POST['adn_way'] ?? 'give' ) ) );
		$note   = sanitize_text_field( wp_unslash( (string) ( $_POST['adn_note'] ?? '' ) ) );
		$below  = ! empty( $_POST['adn_below_zero'] );
		$amount = 'take' === $way ? -abs( $amount ) : abs( $amount );

		$result = Ledger::record( $user, $amount, Ledger::ADJUST, $note, 0, null, $below );
		$back   = array( 'user' => $user );
		if ( is_wp_error( $result ) ) {
			// Kept for a minute so the form comes back as it was typed.
			set_transient(
				'adn_credit_error_' . get_current_user_id(),
				array(
					'message' => $result->get_error_message(),
					'way'     => $amount < 0 ? 'take' : 'give',
					'amount'  => abs( $amount ),
					'note'    => $note,
					'below'   => $below,
				),
				60
			);
			$back['adn_error'] = 1;
		} else {
			$back['adn_done'] = $result;
		}
		wp_safe_redirect( self::url( $back ) );
		exit;
	}

	/**
	 * Give every member the same amount.
	 *
	 * @internal Hooked to `admin_post_adn_credit_gift`.
	 */
	public static function gift(): void {
		if ( ! current_user_can( self::MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'ad-network' ), 403 );
		}
		check_admin_referer( self::GIFT );
		$amount = absint( $_POST['adn_gift_amount'] ?? 0 );
		$note   = sanitize_text_field( wp_unslash( (string) ( $_POST['adn_gift_note'] ?? '' ) ) );
		$given  = 0;
		if ( $amount > 0 ) {
			foreach ( Members::userIds() as $member ) {
				if ( ! is_wp_error( Ledger::record( $member, $amount, Ledger::GIFT, $note ) ) ) {
					++$given;
				}
			}
		}
		wp_safe_redirect( self::url( array( 'adn_gift' => $given, 'adn_each' => $amount ) ) );
		exit;
	}

	/**
	 * Save ads' budgets. Members set their own; administrators anyone's.
	 *
	 * @internal Hooked to `admin_post_adn_ad_budgets`.
	 */
	public static function budgets(): void {
		check_admin_referer( self::BUDGETS );
		$manage = current_user_can( self::MANAGE );
		$me     = get_current_user_id();
		$owner  = 0;
		$in     = isset( $_POST['adn_budget'] ) && is_array( $_POST['adn_budget'] ) ? wp_unslash( $_POST['adn_budget'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is cast below.
		foreach ( $in as $ad_id => $budget ) {
			$ad_id = absint( $ad_id );
			$ad    = get_post( $ad_id );
			if ( ! $ad || Ads::POST_TYPE !== $ad->post_type || ( ! $manage && (int) $ad->post_author !== $me ) ) {
				continue;
			}
			$owner = (int) $ad->post_author;
			Spending::setBudgets( $ad_id, absint( $budget['day'] ?? 0 ), absint( $budget['total'] ?? 0 ) );
			if ( ! empty( $budget['has_exchange'] ) ) {
				update_post_meta( $ad_id, Hub::AD_META, empty( $budget['exchange'] ) ? 0 : 1 );
			}
		}
		$args = array( 'adn_budgets' => 1 );
		if ( $manage && $owner ) {
			$args['user'] = $owner;
		}
		wp_safe_redirect( self::url( $args ) . '#adn-budgets' );
		exit;
	}

	/**
	 * Add a member's website to the exchange.
	 *
	 * @internal Hooked to `admin_post_adn_site_add`.
	 */
	public static function addSite(): void {
		check_admin_referer( self::SITE_ADD );
		$manage = current_user_can( self::MANAGE );
		$user   = $manage ? absint( $_POST['adn_site_user'] ?? 0 ) : get_current_user_id();
		if ( ! Hub::on() || ! $user || ! Members::isMember( $user ) || ( ! $manage && ! Members::isMember() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'ad-network' ), 403 );
		}
		$result = Sites::add(
			$user,
			sanitize_text_field( wp_unslash( (string) ( $_POST['adn_site_name'] ?? '' ) ) ),
			esc_url_raw( wp_unslash( (string) ( $_POST['adn_site_url'] ?? '' ) ) )
		);
		$key  = 'adn_site_msg_' . get_current_user_id();
		$args = $manage ? array( 'user' => $user ) : array();
		if ( is_wp_error( $result ) ) {
			set_transient( $key, array( 'error' => $result->get_error_message() ), 300 );
		} else {
			// The key is shown once, on the next screen.
			set_transient( $key, array( 'key' => $result['key'], 'id' => $result['id'] ), 300 );
		}
		wp_safe_redirect( self::url( $args + array( 'adn_site' => 1 ) ) . '#adn-sites' );
		exit;
	}

	/**
	 * Remove a website from the exchange, paying what it has earned first.
	 *
	 * @internal Hooked to `admin_post_adn_site_remove`.
	 */
	public static function removeSite(): void {
		check_admin_referer( self::SITE_REMOVE );
		$site   = Sites::get( absint( $_POST['adn_site'] ?? 0 ) );
		$manage = current_user_can( self::MANAGE );
		if ( ! $site || ( ! $manage && (int) $site->user_id !== get_current_user_id() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'ad-network' ), 403 );
		}
		Hub::paySite( $site );
		Sites::remove( (int) $site->id );
		wp_safe_redirect( self::url( $manage ? array( 'user' => (int) $site->user_id ) : array() ) . '#adn-sites' );
		exit;
	}

	/**
	 * A member's websites in the exchange, and a form to add one.
	 *
	 * @param int  $user   Member.
	 * @param bool $manage Whether an administrator is looking.
	 */
	private static function renderSites( int $user, bool $manage ): void {
		if ( ! Hub::on() ) {
			return;
		}
		$sites = Sites::of( $user );
		$msg   = get_transient( 'adn_site_msg_' . get_current_user_id() );
		delete_transient( 'adn_site_msg_' . get_current_user_id() );

		echo '<h2 id="adn-sites">' . esc_html( $manage ? __( 'Their sites in the exchange', 'ad-network' ) : __( 'Your sites in the exchange', 'ad-network' ) ) . '</h2>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: percentage, 2: what credits are called */
				__( 'Show this site\'s exchange ads on your own website and earn %1$s%% of what the advertisers pay, in %2$s. Add your website to get a key, then enter it in Ad Network on your website under Ads → Settings → Exchange.', 'ad-network' ),
				number_format_i18n( Hub::share() ),
				Credits::name()
			)
		) . '</p>';

		if ( is_array( $msg ) && isset( $msg['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( (string) $msg['error'] ) . '</p></div>';
		} elseif ( is_array( $msg ) && isset( $msg['key'] ) ) {
			echo '<div class="notice notice-success inline adn-site-key"><p><strong>' . esc_html__( 'Website added. Here is its key, shown only this once:', 'ad-network' ) . '</strong></p>';
			printf( '<p><input type="text" readonly class="large-text code" value="%s" onfocus="this.select()"></p>', esc_attr( (string) $msg['key'] ) );
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: this site's address */
					__( 'On your website, go to Ads → Settings → Exchange, enter this site\'s address (%s) and the key, and save.', 'ad-network' ),
					home_url( '/' )
				)
			) . '</p></div>';
		}

		if ( $sites ) {
			echo '<table class="widefat striped adn-credits-ledger"><thead><tr>';
			echo '<th>' . esc_html__( 'Website', 'ad-network' ) . '</th><th>' . esc_html__( 'Status', 'ad-network' ) . '</th><th class="num">' . esc_html__( 'Earned', 'ad-network' ) . '</th><th></th>';
			echo '</tr></thead><tbody>';
			foreach ( $sites as $site ) {
				if ( empty( $site->joined_at ) ) {
					$status = __( 'Waiting for the key to be entered', 'ad-network' );
				} elseif ( ! empty( $site->seen_at ) ) {
					/* translators: %s: date and time */
					$status = sprintf( __( 'Showing ads (last %s)', 'ad-network' ), self::when( (string) $site->seen_at ) );
				} else {
					$status = __( 'Joined, no ads shown yet', 'ad-network' );
				}
				echo '<tr>';
				printf( '<td><strong>%1$s</strong><br><a href="%2$s">%3$s</a></td>', esc_html( (string) $site->name ), esc_url( (string) $site->url ), esc_html( (string) $site->host ) );
				echo '<td>' . esc_html( $status ) . '</td>';
				echo '<td class="num">' . esc_html( number_format_i18n( self::earnedBy( (int) $site->id ) ) ) . '</td>';
				printf( '<td><form method="post" action="%s" onsubmit="return confirm(this.dataset.confirm)" data-confirm="%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr__( 'Remove this website? Its key stops working at once.', 'ad-network' ) );
				wp_nonce_field( self::SITE_REMOVE );
				printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="adn_site" value="%d">', esc_attr( self::SITE_REMOVE ), (int) $site->id );
				submit_button( __( 'Remove', 'ad-network' ), 'link-delete small', 'submit', false );
				echo '</form></td></tr>';
			}
			echo '</tbody></table>';
		}

		printf( '<form method="post" action="%s" class="adn-site-add">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( self::SITE_ADD );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="adn_site_user" value="%d">', esc_attr( self::SITE_ADD ), $user );
		echo '<p><label for="adn-site-name">' . esc_html__( 'Website name', 'ad-network' ) . '</label><br><input type="text" id="adn-site-name" name="adn_site_name" class="regular-text" maxlength="100"></p>';
		echo '<p><label for="adn-site-url">' . esc_html__( 'Address', 'ad-network' ) . '</label><br><input type="url" id="adn-site-url" name="adn_site_url" class="regular-text" placeholder="https://" required></p>';
		submit_button( __( 'Add website', 'ad-network' ), 'secondary', 'submit-site', false );
		echo '</form>';
	}

	/**
	 * Credits a site has earned in all.
	 *
	 * @param int $site_id Site ID.
	 */
	private static function earnedBy( int $site_id ): int {
		global $wpdb;
		$table = Ledger::table()->tableName();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM `$table` WHERE kind = %s AND ref_id = %d", Ledger::EARN_EXCHANGE, $site_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A member's ads with what they spent and their budgets, to change.
	 *
	 * @param int $user Member.
	 */
	private static function renderBudgets( int $user ): void {
		$ads = Spending::adsOf( $user );
		if ( ! $ads ) {
			return;
		}
		$prices = Spending::prices();
		$name   = Credits::name();
		echo '<h2 id="adn-budgets">' . esc_html__( 'Ads and budgets', 'ad-network' ) . '</h2>';
		if ( $prices['views'] || $prices['click'] ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: price per 1,000 views, e.g. "5 credits", 2: price per click */
					__( 'Ads cost %1$s per 1,000 views and %2$s per click. A budget stops an ad once it has spent that much: the daily one until midnight, the total one until you raise it. Leave a budget empty for none.', 'ad-network' ),
					Credits::format( $prices['views'] ),
					Credits::format( $prices['click'] )
				)
			) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Ads are free to run at the moment. Budgets apply once there are prices.', 'ad-network' ) . '</p>';
		}
		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( self::BUDGETS );
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::BUDGETS ) );
		echo '<table class="widefat striped adn-credits-ledger adn-credits-budgets"><thead><tr>';
		echo '<th>' . esc_html__( 'Ad', 'ad-network' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'ad-network' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Spent today', 'ad-network' ) . '</th>';
		echo '<th>' . esc_html__( 'Daily budget', 'ad-network' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Spent in all', 'ad-network' ) . '</th>';
		echo '<th>' . esc_html__( 'Total budget', 'ad-network' ) . '</th>';
		$exchange = Hub::on();
		if ( $exchange ) {
			echo '<th>' . esc_html__( 'Partner sites', 'ad-network' ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $ads as $ad ) {
			$reason = 'publish' === $ad->post_status ? Spending::blocked( $ad->ID ) : '';
			$status = '' !== $reason ? Spending::reasonLabel( $reason ) : ( 'publish' === $ad->post_status ? __( 'Running', 'ad-network' ) : (string) get_post_status_object( $ad->post_status )->label );
			$day    = (int) get_post_meta( $ad->ID, Spending::BUDGET_DAY, true );
			$total  = (int) get_post_meta( $ad->ID, Spending::BUDGET_TOTAL, true );
			echo '<tr>';
			echo '<td>' . esc_html( get_the_title( $ad ) ) . '</td>';
			printf( '<td class="%s">%s</td>', '' !== $reason ? 'adn-credits-balance--low' : '', esc_html( $status ) );
			echo '<td class="num">' . esc_html( self::thousandths( Spending::spentToday( $ad->ID ) ) ) . '</td>';
			printf(
				'<td><input type="number" min="0" step="1" class="small-text" name="adn_budget[%1$d][day]" value="%2$s" aria-label="%3$s"> %4$s</td>',
				(int) $ad->ID,
				$day ? esc_attr( (string) $day ) : '',
				/* translators: %s: ad name */
				esc_attr( sprintf( __( 'Daily budget for %s', 'ad-network' ), get_the_title( $ad ) ) ),
				esc_html( $name )
			);
			echo '<td class="num">' . esc_html( self::thousandths( (int) get_post_meta( $ad->ID, Spending::TOTAL, true ) ) ) . '</td>';
			printf(
				'<td><input type="number" min="0" step="1" class="small-text" name="adn_budget[%1$d][total]" value="%2$s" aria-label="%3$s"> %4$s</td>',
				(int) $ad->ID,
				$total ? esc_attr( (string) $total ) : '',
				/* translators: %s: ad name */
				esc_attr( sprintf( __( 'Total budget for %s', 'ad-network' ), get_the_title( $ad ) ) ),
				esc_html( $name )
			);
			if ( $exchange ) {
				printf(
					'<td><input type="hidden" name="adn_budget[%1$d][has_exchange]" value="1"><label><input type="checkbox" name="adn_budget[%1$d][exchange]" value="1" %2$s> %3$s</label></td>',
					(int) $ad->ID,
					checked( (bool) get_post_meta( $ad->ID, Hub::AD_META, true ), true, false ),
					esc_html__( 'Also show', 'ad-network' )
				);
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		if ( $exchange ) {
			echo '<p class="description">' . esc_html__( '"Also show" puts an ad on partner sites in this site\'s exchange too. It pays the same prices there, from the same budgets. HTML ads with third-party code, and ads limited to some of this site\'s pages, stay on this site.', 'ad-network' ) . '</p>';
		}
		submit_button( $exchange ? __( 'Save', 'ad-network' ) : __( 'Save budgets', 'ad-network' ) );
		echo '</form>';
	}

	/**
	 * Thousandths of a credit as a number with up to one decimal, e.g. "12.4".
	 *
	 * @param int $thousandths Thousandths.
	 */
	public static function thousandths( int $thousandths ): string {
		return number_format_i18n( $thousandths / 1000, 0 === $thousandths % 1000 ? 0 : 1 );
	}

	public static function render(): void {
		$manage = current_user_can( self::MANAGE );
		if ( ! $manage && ! Members::isMember() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'ad-network' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Filters and notices only.
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$user = $manage ? absint( $_GET['user'] ?? 0 ) : get_current_user_id();
		$done = absint( $_GET['adn_done'] ?? 0 );
		$fail = ! empty( $_GET['adn_error'] );
		$gift = isset( $_GET['adn_gift'] ) ? absint( $_GET['adn_gift'] ) : null;
		$each = absint( $_GET['adn_each'] ?? 0 );
		$saved_budgets = ! empty( $_GET['adn_budgets'] );
		// phpcs:enable
		$typed = array();
		if ( $fail ) {
			$typed = get_transient( 'adn_credit_error_' . get_current_user_id() );
			$typed = is_array( $typed ) ? $typed : array();
			delete_transient( 'adn_credit_error_' . get_current_user_id() );
		}

		echo '<div class="wrap adn-credits">';
		echo '<h1>' . esc_html( Credits::title() ) . '</h1>';

		if ( $done ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'ad-network' ) . '</p></div>';
		}
		if ( $saved_budgets ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Budgets saved.', 'ad-network' ) . '</p></div>';
		}
		if ( null !== $gift ) {
			$text = $gift
				? sprintf(
					/* translators: 1: amount, e.g. "50 credits", 2: number of members */
					_n( 'Gave %1$s to %2$s member.', 'Gave %1$s to %2$s members.', $gift, 'ad-network' ),
					Credits::format( $each ),
					number_format_i18n( $gift )
				)
				: __( 'Nothing was given: there are no members, or the amount was empty.', 'ad-network' );
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', $gift ? 'success' : 'warning', esc_html( $text ) );
		}
		if ( $fail ) {
			$message = (string) ( $typed['message'] ?? '' );
			echo '<div class="notice notice-error"><p>' . esc_html( '' !== $message ? $message : __( 'Nothing was saved.', 'ad-network' ) ) . '</p></div>';
		}

		if ( $manage ) {
			self::renderManager( $user, $page, $done, $typed );
		} else {
			self::renderMember( $user, $page );
		}
		echo '</div>';
	}

	/**
	 * What a member sees: their balance and history.
	 *
	 * @param int $user User ID.
	 * @param int $page Page of history.
	 */
	private static function renderMember( int $user, int $page ): void {
		$balance = Ledger::balance( $user );
		printf(
			'<div class="adn-credits-card"><span class="adn-credits-card__label">%1$s</span><span class="adn-credits-card__value%2$s">%3$s</span></div>',
			esc_html__( 'Your balance', 'ad-network' ),
			$balance < 0 ? ' adn-credits-balance--low' : '',
			esc_html( Credits::format( $balance ) )
		);
		$owed = (int) get_user_meta( $user, Spending::USER_OWED, true );
		if ( $owed > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: amount, e.g. "12.4" */
					__( 'Spent since the last update: %s more. It comes off your balance within the hour.', 'ad-network' ),
					self::thousandths( $owed )
				)
			) . '</p>';
		}
		self::renderBudgets( $user );
		self::renderSites( $user, false );
		echo '<h2>' . esc_html__( 'History', 'ad-network' ) . '</h2>';
		/* translators: %s: what credits are called, e.g. "credits" */
		echo '<p class="description">' . esc_html( sprintf( __( 'Every change to your %s, newest first.', 'ad-network' ), Credits::name() ) ) . '</p>';
		self::renderLedger( array( 'user_id' => $user ), $page, false, 0 );
	}

	/**
	 * What an administrator sees: the form, balances and the ledger.
	 *
	 * @param int $user Member to show, or 0 for all.
	 * @param int $page Page of the ledger.
	 * @param int                  $done  Entry just saved, to highlight.
	 * @param array<string, mixed> $typed What was typed in the form, after a change was refused.
	 */
	private static function renderManager( int $user, int $page, int $done, array $typed ): void {
		$take = 'take' === ( $typed['way'] ?? '' );
		$holders = self::holders();

		echo '<div class="adn-credits-top">';

		// Give or take.
		echo '<div class="adn-credits-panel">';
		/* translators: %s: what credits are called, e.g. "credits" */
		echo '<h2>' . esc_html( sprintf( __( 'Give or take %s', 'ad-network' ), Credits::name() ) ) . '</h2>';
		if ( ! $holders ) {
			echo '<p>' . wp_kses(
				sprintf(
					/* translators: %s: link to the Members settings */
					__( 'There are no members yet. Give someone the Advertiser role, or choose roles that can advertise under <a href="%s">Settings → Members</a>.', 'ad-network' ),
					esc_url( SettingsPage::url( 'adn-members' ) )
				),
				array( 'a' => array( 'href' => true ) )
			) . '</p>';
		} else {
			printf( '<form method="post" action="%s" class="adn-credits-form">', esc_url( admin_url( 'admin-post.php' ) ) );
			wp_nonce_field( self::ACTION );
			printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::ACTION ) );

			echo '<p><label for="adn-user">' . esc_html__( 'Member', 'ad-network' ) . '</label><br><select id="adn-user" name="adn_user" required><option value="">' . esc_html__( 'Choose…', 'ad-network' ) . '</option>';
			foreach ( $holders as $holder ) {
				printf(
					'<option value="%1$d" %2$s>%3$s (%4$s)</option>',
					(int) $holder->ID,
					selected( $user, (int) $holder->ID, false ),
					esc_html( $holder->display_name ),
					esc_html( Credits::format( Ledger::balance( (int) $holder->ID ) ) )
				);
			}
			echo '</select></p>';

			echo '<fieldset class="adn-credits-way"><legend class="screen-reader-text">' . esc_html__( 'Give or take', 'ad-network' ) . '</legend>';
			echo '<label><input type="radio" name="adn_way" value="give" ' . checked( ! $take, true, false ) . '> ' . esc_html__( 'Give', 'ad-network' ) . '</label> ';
			echo '<label><input type="radio" name="adn_way" value="take" ' . checked( $take, true, false ) . '> ' . esc_html__( 'Take', 'ad-network' ) . '</label>';
			echo '</fieldset>';

			echo '<p><label for="adn-amount">' . esc_html__( 'Amount', 'ad-network' ) . '</label><br><input type="number" id="adn-amount" name="adn_amount" min="1" step="1" required class="small-text" value="' . esc_attr( (string) ( $typed['amount'] ?? '' ) ) . '"> ' . esc_html( Credits::name() ) . '</p>';
			printf(
				'<p><label for="adn-note">%1$s</label><br><input type="text" id="adn-note" name="adn_note" maxlength="%2$d" class="regular-text" placeholder="%3$s" value="%4$s"></p>',
				esc_html__( 'Note (the member sees it)', 'ad-network' ),
				(int) Ledger::NOTE_LENGTH,
				esc_attr__( 'e.g. Welcome bonus', 'ad-network' ),
				esc_attr( (string) ( $typed['note'] ?? '' ) )
			);
			echo '<p><label><input type="checkbox" name="adn_below_zero" value="1" ' . checked( ! empty( $typed['below'] ), true, false ) . '> ' . esc_html__( 'Allow taking the balance below zero', 'ad-network' ) . '</label></p>';
			submit_button( __( 'Save', 'ad-network' ), 'primary', 'submit', false );
			echo '</form>';

			$count = count( Members::userIds() );
			/* translators: %s: what credits are called, e.g. "credits" */
			echo '<h3 class="adn-credits-subhead">' . esc_html( sprintf( __( 'Give %s to everyone', 'ad-network' ), Credits::name() ) ) . '</h3>';
			printf( '<form method="post" action="%s" class="adn-credits-form adn-credits-gift">', esc_url( admin_url( 'admin-post.php' ) ) );
			wp_nonce_field( self::GIFT );
			printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::GIFT ) );
			echo '<p><label for="adn-gift-amount">' . esc_html__( 'Each member gets', 'ad-network' ) . '</label><br><input type="number" id="adn-gift-amount" name="adn_gift_amount" min="1" step="1" required class="small-text"> ' . esc_html( Credits::name() ) . '</p>';
			printf(
				'<p><label for="adn-gift-note">%1$s</label><br><input type="text" id="adn-gift-note" name="adn_gift_note" maxlength="%2$d" class="regular-text" placeholder="%3$s"></p>',
				esc_html__( 'Note (members see it)', 'ad-network' ),
				(int) Ledger::NOTE_LENGTH,
				esc_attr__( 'e.g. Holiday bonus', 'ad-network' )
			);
			submit_button(
				sprintf(
					/* translators: %s: number of members */
					_n( 'Give to %s member', 'Give to %s members', $count, 'ad-network' ),
					number_format_i18n( $count )
				),
				'secondary',
				'submit-gift',
				false,
				$count ? array() : array( 'disabled' => 'disabled' )
			);
			echo '</form>';
		}
		echo '</div>';

		// Balances.
		echo '<div class="adn-credits-panel">';
		echo '<h2>' . esc_html__( 'Balances', 'ad-network' ) . '</h2>';
		if ( $holders ) {
			$total = 0;
			echo '<table class="widefat striped adn-credits-balances"><thead><tr><th>' . esc_html__( 'Member', 'ad-network' ) . '</th><th class="num">' . esc_html__( 'Balance', 'ad-network' ) . '</th></tr></thead><tbody>';
			foreach ( $holders as $holder ) {
				$balance = Ledger::balance( (int) $holder->ID );
				$total  += $balance;
				printf(
					'<tr%1$s><td><a href="%2$s">%3$s</a></td><td class="num%4$s">%5$s</td></tr>',
					$user === (int) $holder->ID ? ' class="adn-credits-current"' : '',
					esc_url( self::url( array( 'user' => (int) $holder->ID ) ) ),
					esc_html( $holder->display_name ),
					$balance < 0 ? ' adn-credits-balance--low' : '',
					esc_html( number_format_i18n( $balance ) )
				);
			}
			printf( '</tbody><tfoot><tr><th>%1$s</th><th class="num">%2$s</th></tr></tfoot></table>', esc_html__( 'All members', 'ad-network' ), esc_html( number_format_i18n( $total ) ) );
		} else {
			echo '<p>' . esc_html__( 'None yet.', 'ad-network' ) . '</p>';
		}
		echo '</div>';

		echo '</div>';

		if ( $user ) {
			self::renderBudgets( $user );
			if ( Members::isMember( $user ) ) {
				self::renderSites( $user, true );
			}
		}

		// Ledger.
		if ( $user ) {
			$who = get_userdata( $user );
			echo '<h2>' . esc_html(
				sprintf(
					/* translators: %s: member's name */
					__( 'History: %s', 'ad-network' ),
					$who ? $who->display_name : sprintf( /* translators: %d: user ID */ __( 'Deleted user #%d', 'ad-network' ), $user )
				)
			) . ' <a class="page-title-action" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Everyone', 'ad-network' ) . '</a></h2>';
		} else {
			echo '<h2>' . esc_html__( 'History', 'ad-network' ) . '</h2>';
		}
		self::renderLedger( array( 'user_id' => $user ), $page, true, $done );
	}

	/**
	 * A page of ledger entries.
	 *
	 * @param array{user_id?: int} $filter Filter.
	 * @param int                  $page   Page.
	 * @param bool                 $manage Whether it's the administrator's view (member and "by" columns).
	 * @param int                  $done   Entry to highlight.
	 */
	private static function renderLedger( array $filter, int $page, bool $manage, int $done ): void {
		$result = Ledger::entries( $filter + array( 'page' => $page, 'per_page' => self::PER_PAGE ) );
		if ( ! $result['rows'] ) {
			echo '<p>' . esc_html__( 'Nothing yet.', 'ad-network' ) . '</p>';
			return;
		}
		$all_users = $manage && empty( $filter['user_id'] );

		echo '<table class="widefat striped adn-credits-ledger"><thead><tr>';
		echo '<th>' . esc_html__( 'Date', 'ad-network' ) . '</th>';
		if ( $all_users ) {
			echo '<th>' . esc_html__( 'Member', 'ad-network' ) . '</th>';
		}
		echo '<th>' . esc_html__( 'What', 'ad-network' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Change', 'ad-network' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Balance', 'ad-network' ) . '</th>';
		if ( $manage ) {
			echo '<th>' . esc_html__( 'By', 'ad-network' ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $result['rows'] as $row ) {
			$amount = (int) $row->amount;
			$what   = esc_html( Ledger::kindLabel( (string) $row->kind ) );
			if ( '' !== (string) $row->note ) {
				$what .= '<br><span class="adn-credits-note">' . esc_html( (string) $row->note ) . '</span>';
			}
			printf( '<tr%s>', $done === (int) $row->id ? ' class="adn-credits-current"' : '' );
			echo '<td>' . esc_html( self::when( (string) $row->created_at ) ) . '</td>';
			if ( $all_users ) {
				echo '<td>' . self::userLink( (int) $row->user_id ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in userLink().
			}
			echo '<td>' . $what . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			printf( '<td class="num adn-credits-amount%s">%s</td>', $amount < 0 ? ' adn-credits-amount--out' : '', esc_html( Credits::signed( $amount ) ) );
			printf( '<td class="num%s">%s</td>', (int) $row->balance < 0 ? ' adn-credits-balance--low' : '', esc_html( number_format_i18n( (int) $row->balance ) ) );
			if ( $manage ) {
				echo '<td>' . ( (int) $row->by_user ? esc_html( self::userName( (int) $row->by_user ) ) : esc_html__( 'Automatic', 'ad-network' ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $result['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $page,
						'total'   => $pages,
					)
				)
			) . '</div></div>';
		}
	}

	private static function userName( int $id ): string {
		$user = get_userdata( $id );
		/* translators: %d: user ID */
		return $user ? $user->display_name : sprintf( __( 'Deleted user #%d', 'ad-network' ), $id );
	}

	private static function userLink( int $id ): string {
		return sprintf( '<a href="%s">%s</a>', esc_url( self::url( array( 'user' => $id ) ) ), esc_html( self::userName( $id ) ) );
	}
}
