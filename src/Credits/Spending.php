<?php
/**
 * Members pay credits for their ads: a price per 1,000 views and per click, set for the whole
 * site under Ads → Settings → Credits.
 *
 * How it works:
 *
 * - **Counting.** Each view or click of a member's ad adds its price, in thousandths of a credit,
 *   to what the ad owes and to what it has spent today and in all (post meta), and to what the
 *   member owes (user meta). The additions are single SQL updates, so busy pages can't lose any.
 * - **Billing.** Every hour, each ad's whole credits owed become one ledger entry ("“Spring sale”:
 *   1,240 views, 3 clicks"), with fractions carried over. A charge never takes a balance below
 *   zero: what can't be paid is let go.
 * - **Pausing.** An ad isn't served while its member has nothing left to spend (their balance less
 *   what they owe), while it has spent its daily budget (until midnight) or its total budget, or,
 *   when prices are set, while tracking is off (nothing could be counted). It's checked every time
 *   ads are picked, so a pause is immediate and so is starting again.
 * - **Emails.** A member is told once when their balance falls below the warning level, and once
 *   when their ads pause for lack of credits. Each can come again after the balance goes back up.
 *
 * Ads by editors and administrators are free. With both prices at 0, members' ads are free too.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Credits;

use AdNetwork\Ads;
use AdNetwork\Features;
use AdNetwork\Members;
use AdNetwork\Settings;
use AdNetwork\Tracking\Events;

final class Spending {

	/** Ad meta: thousandths of a credit owed, and the views and clicks they're for. */
	public const OWED        = '_adn_owed';
	public const OWED_VIEWS  = '_adn_owed_views';
	public const OWED_CLICKS = '_adn_owed_clicks';

	/** Ad meta: thousandths spent today (with the day in DAY_KEY) and in all. */
	public const DAY       = '_adn_spent_day';
	public const DAY_KEY   = '_adn_spent_day_key';
	public const TOTAL     = '_adn_spent_total';

	/** Ad meta: budgets, in credits (0 for none). */
	public const BUDGET_DAY   = '_adn_budget_day';
	public const BUDGET_TOTAL = '_adn_budget_total';

	/** User meta: thousandths owed across the member's ads, and which emails were sent. */
	public const USER_OWED = '_adn_owed';
	private const SENT_LOW = '_adn_sent_low';
	private const SENT_OUT = '_adn_sent_out';

	/** Why an ad isn't running. */
	public const NO_TRACKING = 'tracking';
	public const NO_CREDITS  = 'credits';
	public const DAILY_SPENT = 'daily';
	public const TOTAL_SPENT = 'total';

	/** Sends the "paused" email outside the visitor's request. */
	public const NOTIFY = 'adn_credits_notify';

	/** @var array<int, bool> Whether each user is a member, for this request. */
	private static array $members = array();

	public static function init(): void {
		add_action( 'adn_event_recorded', array( self::class, 'onEvent' ), 10, 2 );
		add_action( 'adn_ledger_recorded', array( self::class, 'onLedger' ) );
		add_action( self::NOTIFY, array( self::class, 'notify' ), 10, 2 );
		add_filter( 'display_post_states', array( self::class, 'states' ), 30, 2 );
	}

	/**
	 * Why a running ad isn't being shown, on the Ads list.
	 *
	 * @internal Hooked to `display_post_states`.
	 *
	 * @param array<string, string> $states States.
	 * @param \WP_Post              $post   Post.
	 * @return array<string, string>
	 */
	public static function states( array $states, \WP_Post $post ): array {
		if ( Ads::POST_TYPE === $post->post_type && 'publish' === $post->post_status ) {
			$reason = self::blocked( $post->ID );
			if ( '' !== $reason ) {
				$states['adn_spend'] = self::reasonLabel( $reason );
			}
		}
		return $states;
	}

	/** @return array{views: int, click: int} Credits per 1,000 views and per click. */
	public static function prices(): array {
		return array(
			'views' => max( 0, (int) Settings::get( 'price_views' ) ),
			'click' => max( 0, (int) Settings::get( 'price_click' ) ),
		);
	}

	/**
	 * What one event costs, in thousandths of a credit.
	 *
	 * @param int                             $event  Events::VIEW or Events::CLICK.
	 * @param array{views: int, click: int} $prices Prices.
	 */
	public static function cost( int $event, array $prices ): int {
		return Events::CLICK === $event ? $prices['click'] * 1000 : $prices['views'];
	}

	/**
	 * Why an ad can't run, or '' if it can. Pure, for testing.
	 *
	 * @param bool $tracking  Whether views and clicks are counted.
	 * @param int  $available Thousandths the member has left to spend.
	 * @param int  $day       Thousandths the ad spent today.
	 * @param int  $day_cap   Daily budget, in credits (0 for none).
	 * @param int  $total     Thousandths the ad spent in all.
	 * @param int  $total_cap Total budget, in credits (0 for none).
	 */
	public static function reason( bool $tracking, int $available, int $day, int $day_cap, int $total, int $total_cap ): string {
		if ( ! $tracking ) {
			return self::NO_TRACKING;
		}
		if ( $total_cap > 0 && $total >= $total_cap * 1000 ) {
			return self::TOTAL_SPENT;
		}
		if ( $day_cap > 0 && $day >= $day_cap * 1000 ) {
			return self::DAILY_SPENT;
		}
		return $available <= 0 ? self::NO_CREDITS : '';
	}

	/**
	 * Whether an ad pays to run: a member's ad, with a price set.
	 *
	 * @param int $ad_id Ad ID.
	 */
	public static function isPaid( int $ad_id ): bool {
		$prices = self::prices();
		return ( $prices['views'] || $prices['click'] ) && self::byMember( $ad_id );
	}

	/**
	 * Whether an ad is a member's.
	 *
	 * @param int $ad_id Ad ID.
	 */
	public static function byMember( int $ad_id ): bool {
		$author = (int) get_post_field( 'post_author', $ad_id );
		if ( ! $author ) {
			return false;
		}
		if ( ! isset( self::$members[ $author ] ) ) {
			self::$members[ $author ] = Members::isMember( $author );
		}
		return self::$members[ $author ];
	}

	/**
	 * Thousandths a member can still spend: their balance less what they owe.
	 *
	 * @param int $user_id Member.
	 */
	public static function available( int $user_id ): int {
		return Ledger::balance( $user_id ) * 1000 - (int) get_user_meta( $user_id, self::USER_OWED, true );
	}

	/**
	 * Thousandths an ad spent today.
	 *
	 * @param int $ad_id Ad ID.
	 */
	public static function spentToday( int $ad_id ): int {
		return get_post_meta( $ad_id, self::DAY_KEY, true ) === wp_date( 'Y-m-d' ) ? (int) get_post_meta( $ad_id, self::DAY, true ) : 0;
	}

	/**
	 * Why a paid ad isn't running now, or '' if it is (or isn't paid).
	 *
	 * @param int $ad_id Ad ID.
	 */
	public static function blocked( int $ad_id ): string {
		if ( ! self::isPaid( $ad_id ) ) {
			return '';
		}
		return self::reason(
			Features::on( Features::TRACKING ),
			self::available( (int) get_post_field( 'post_author', $ad_id ) ),
			self::spentToday( $ad_id ),
			(int) get_post_meta( $ad_id, self::BUDGET_DAY, true ),
			(int) get_post_meta( $ad_id, self::TOTAL, true ),
			(int) get_post_meta( $ad_id, self::BUDGET_TOTAL, true )
		);
	}

	/**
	 * What a reason means, for screens.
	 *
	 * @param string $reason A reason from blocked().
	 */
	public static function reasonLabel( string $reason ): string {
		switch ( $reason ) {
			case self::NO_TRACKING:
				return __( 'Waiting for tracking', 'ad-network' );
			case self::NO_CREDITS:
				/* translators: %s: what credits are called, e.g. "credits" */
				return sprintf( __( 'Out of %s', 'ad-network' ), Credits::name() );
			case self::DAILY_SPENT:
				return __( 'Daily budget spent', 'ad-network' );
			case self::TOTAL_SPENT:
				return __( 'Budget spent', 'ad-network' );
		}
		return '';
	}

	/**
	 * Servable ads that can pay to run now.
	 *
	 * @param list<array<string, mixed>> $ads Servable ads.
	 * @return list<array<string, mixed>>
	 */
	public static function affordable( array $ads ): array {
		$prices = self::prices();
		if ( ! $prices['views'] && ! $prices['click'] ) {
			return $ads;
		}
		return array_values( array_filter( $ads, static fn ( array $ad ): bool => '' === self::blocked( (int) $ad['id'] ) ) );
	}

	// ----- Counting --------------------------------------------------------------------------------

	/**
	 * Count what a view or click of a member's ad costs.
	 *
	 * @internal Hooked to `adn_event_recorded`.
	 *
	 * @param int $ad_id Ad ID.
	 * @param int $event Events::VIEW or Events::CLICK.
	 */
	public static function onEvent( $ad_id, $event ): void {
		$ad_id = (int) $ad_id;
		$event = (int) $event;
		if ( ! in_array( $event, array( Events::VIEW, Events::CLICK ), true ) || ! self::isPaid( $ad_id ) ) {
			return;
		}
		$cost = self::cost( $event, self::prices() );
		if ( $cost <= 0 ) {
			return;
		}
		$author = (int) get_post_field( 'post_author', $ad_id );

		self::add( 'post', $ad_id, self::OWED, $cost );
		self::add( 'post', $ad_id, Events::CLICK === $event ? self::OWED_CLICKS : self::OWED_VIEWS, 1 );
		self::add( 'post', $ad_id, self::TOTAL, $cost );
		$today = wp_date( 'Y-m-d' );
		if ( get_post_meta( $ad_id, self::DAY_KEY, true ) !== $today ) {
			update_post_meta( $ad_id, self::DAY_KEY, $today );
			update_post_meta( $ad_id, self::DAY, 0 );
		}
		self::add( 'post', $ad_id, self::DAY, $cost );
		self::add( 'user', $author, self::USER_OWED, $cost );

		// Ran out: tell them, once, outside this visitor's request.
		if ( self::available( $author ) <= 0 && ! get_user_meta( $author, self::SENT_OUT, true ) ) {
			update_user_meta( $author, self::SENT_OUT, time() );
			wp_schedule_single_event( time(), self::NOTIFY, array( $author, 'out' ) );
		}
	}

	/**
	 * Add to a number in post or user meta in one SQL statement.
	 *
	 * @param string $type   'post' or 'user'.
	 * @param int    $id     Post or user ID.
	 * @param string $key    Meta key.
	 * @param int    $amount Amount (negative takes away).
	 */
	public static function add( string $type, int $id, string $key, int $amount ): void {
		global $wpdb;
		if ( ! $id || ! $amount ) {
			return;
		}
		$table  = 'user' === $type ? $wpdb->usermeta : $wpdb->postmeta;
		$column = 'user' === $type ? 'user_id' : 'post_id';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Core meta tables; names can't be placeholders.
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE `$table` SET meta_value = CAST(meta_value AS SIGNED) + %d WHERE $column = %d AND meta_key = %s", $amount, $id, $key ) );
		// phpcs:enable
		if ( ! $rows ) {
			add_metadata( $type, $id, $key, $amount, true );
		}
		wp_cache_delete( $id, $type . '_meta' );
	}

	// ----- Billing ---------------------------------------------------------------------------------

	/**
	 * Turn what ads owe into ledger entries. Runs hourly.
	 *
	 * @return int Credits charged.
	 */
	public static function bill(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$ads     = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND CAST(meta_value AS SIGNED) >= 1000", self::OWED ) );
		$charged = 0;
		$members = array();
		foreach ( array_map( 'intval', $ads ) as $ad_id ) {
			$owed    = (int) get_post_meta( $ad_id, self::OWED, true );
			$credits = intdiv( $owed, 1000 );
			$author  = (int) get_post_field( 'post_author', $ad_id );
			if ( $credits <= 0 || ! $author ) {
				continue;
			}
			$views  = (int) get_post_meta( $ad_id, self::OWED_VIEWS, true );
			$clicks = (int) get_post_meta( $ad_id, self::OWED_CLICKS, true );

			// Settle first, so a second run can't charge the same views again.
			self::add( 'post', $ad_id, self::OWED, -$credits * 1000 );
			self::add( 'post', $ad_id, self::OWED_VIEWS, -$views );
			self::add( 'post', $ad_id, self::OWED_CLICKS, -$clicks );
			self::add( 'user', $author, self::USER_OWED, -$credits * 1000 );

			$pay = min( $credits, Ledger::balance( $author ) ); // What can't be paid is let go.
			if ( $pay > 0 ) {
				$note = sprintf(
					/* translators: 1: ad name, 2: views, 3: clicks */
					_n( '“%1$s”: %2$s views, %3$s click', '“%1$s”: %2$s views, %3$s clicks', $clicks, 'ad-network' ),
					get_the_title( $ad_id ),
					number_format_i18n( $views ),
					number_format_i18n( $clicks )
				);
				if ( ! is_wp_error( Ledger::record( $author, -$pay, Ledger::SPEND, $note, $ad_id, 0 ) ) ) {
					$charged += $pay;
				}
			}
			$members[ $author ] = true;
		}
		foreach ( array_keys( $members ) as $member ) {
			self::checkLow( $member );
		}
		return $charged;
	}

	// ----- Emails ----------------------------------------------------------------------------------

	/**
	 * Warn a member whose balance fell below the warning level.
	 *
	 * @param int $user_id Member.
	 */
	public static function checkLow( int $user_id ): void {
		$level = max( 0, (int) Settings::get( 'low_balance' ) );
		if ( ! $level || get_user_meta( $user_id, self::SENT_LOW, true ) || self::available( $user_id ) <= 0 ) {
			return;
		}
		if ( Ledger::balance( $user_id ) < $level ) {
			update_user_meta( $user_id, self::SENT_LOW, time() );
			self::notify( $user_id, 'low' );
		}
	}

	/**
	 * After a change to a balance: once it's back up, the emails can come again.
	 *
	 * @internal Hooked to `adn_ledger_recorded`.
	 *
	 * @param array<string, mixed> $row The entry.
	 */
	public static function onLedger( array $row ): void {
		if ( (int) ( $row['amount'] ?? 0 ) <= 0 ) {
			return;
		}
		$user  = (int) $row['user_id'];
		$level = max( 0, (int) Settings::get( 'low_balance' ) );
		if ( self::available( $user ) > 0 ) {
			delete_user_meta( $user, self::SENT_OUT );
		}
		if ( (int) $row['balance'] >= $level ) {
			delete_user_meta( $user, self::SENT_LOW );
		}
	}

	/**
	 * Email a member about their balance.
	 *
	 * @internal Also hooked to `adn_credits_notify`.
	 *
	 * @param int    $user_id Member.
	 * @param string $what    'low' or 'out'.
	 */
	public static function notify( $user_id, $what = 'out' ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return;
		}
		$site    = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$name    = Credits::name();
		$balance = Credits::format( Ledger::balance( (int) $user->ID ) );
		$url     = \AdNetwork\Admin\CreditsPage::url();
		if ( 'low' === $what ) {
			/* translators: 1: site name, 2: what credits are called */
			$subject = sprintf( __( '[%1$s] You\'re running low on %2$s', 'ad-network' ), $site, $name );
			/* translators: 1: member's name, 2: balance, e.g. "40 credits", 3: link */
			$body = sprintf( __( "Hi %1\$s,\n\nYou have %2\$s left. Your ads stop when they run out, and start again by themselves when you have more.\n\nSee your balance and history:\n%3\$s", 'ad-network' ), $user->display_name, $balance, $url );
		} else {
			/* translators: 1: site name, 2: what credits are called */
			$subject = sprintf( __( '[%1$s] Your ads have paused: out of %2$s', 'ad-network' ), $site, $name );
			/* translators: 1: member's name, 2: what credits are called, 3: link */
			$body = sprintf( __( "Hi %1\$s,\n\nYou've run out of %2\$s, so your ads aren't being shown. They start again by themselves as soon as you have more.\n\nSee your balance and history:\n%3\$s", 'ad-network' ), $user->display_name, $name, $url );
		}
		wp_mail( $user->user_email, $subject, $body );
	}

	// ----- Budgets ---------------------------------------------------------------------------------

	/**
	 * Save an ad's budgets.
	 *
	 * @param int $ad_id Ad ID.
	 * @param int $day   Daily budget in credits (0 for none).
	 * @param int $total Total budget in credits (0 for none).
	 */
	public static function setBudgets( int $ad_id, int $day, int $total ): void {
		update_post_meta( $ad_id, self::BUDGET_DAY, max( 0, min( 100000000, $day ) ) );
		update_post_meta( $ad_id, self::BUDGET_TOTAL, max( 0, min( 100000000, $total ) ) );
	}

	/**
	 * A member's running and waiting ads (not edit copies), newest first.
	 *
	 * @param int $user_id Member.
	 * @return list<\WP_Post>
	 */
	public static function adsOf( int $user_id ): array {
		return get_posts(
			array(
				'post_type'        => Ads::POST_TYPE,
				'post_status'      => array( 'publish', 'future', 'pending', 'draft' ),
				'author'           => $user_id,
				'numberposts'      => 100,
				'suppress_filters' => true,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'key'     => \AdNetwork\Review::EDIT_OF,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
	}
}
