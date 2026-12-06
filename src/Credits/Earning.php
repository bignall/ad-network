<?php
/**
 * Members earn credits for what they do on the site, and for ads shown on their posts.
 *
 * Activity (amounts under Ads → Settings → Credits; 0 turns one off):
 *
 * - **Signing up:** once, when someone becomes a member.
 * - **Daily visit:** the first time a member is active on the site each day (the site's time zone).
 * - **Approved comment:** when a member's comment is approved, Pulse Question answers included.
 *   Taken back if it's later unapproved, marked spam, trashed or deleted.
 * - **Published post:** when a member's post is first published. Taken back if it's trashed.
 *
 * Visits, comments and posts together earn at most the daily limit per member, if one is set.
 *
 * **Ads on their posts** (with tracking on): views and clicks of ads on posts a member wrote earn
 * an amount per 1,000 views and per click. They're added up every hour, one entry per member, with
 * fractions of a credit carried over. Views by the post's author, and of the author's own ads,
 * don't count.
 *
 * Only members earn, and reviewers aren't members. Taking back never takes a balance below zero.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Credits;

use AdNetwork\Features;
use AdNetwork\Members;
use AdNetwork\Settings;
use AdNetwork\Tracking\Events;

final class Earning {

	/** Hourly: ad earnings, the allowance and billing members' ads. */
	public const HOOK = 'adn_credits_hourly';

	/** Kinds that count towards the daily limit. */
	public const LIMITED = array( Ledger::EARN_VISIT, Ledger::EARN_COMMENT, Ledger::EARN_POST );

	/** Comment and post meta: what they earned, to take back. */
	public const EARNED_META = '_adn_earned';

	private const SIGNUP_META = '_adn_signup_earned';
	private const VISIT_META  = '_adn_visit_day';

	/** User meta: thousandths of a credit carried over from views. */
	private const CARRY_META = '_adn_view_carry';

	/** Option: the last event counted for ad earnings. */
	private const CURSOR = 'adn_earn_cursor';

	public static function init(): void {
		add_action( 'set_user_role', array( self::class, 'onRole' ), 20 );
		add_action( 'add_user_role', array( self::class, 'onRole' ), 20 );
		add_action( 'user_register', array( self::class, 'onRole' ), 20 );
		add_action( 'init', array( self::class, 'onVisit' ), 20 );
		add_action( 'wp_insert_comment', array( self::class, 'onNewComment' ), 20, 2 );
		add_action( 'transition_comment_status', array( self::class, 'onCommentStatus' ), 20, 3 );
		add_action( 'delete_comment', array( self::class, 'onDeleteComment' ), 20, 2 );
		add_action( 'transition_post_status', array( self::class, 'onPostStatus' ), 20, 3 );
		add_action( self::HOOK, array( self::class, 'hourly' ) );
	}

	/**
	 * The amount set for one way of earning.
	 *
	 * @param string $key Setting, e.g. `earn_comment`.
	 */
	public static function amount( string $key ): int {
		return max( 0, (int) Settings::get( $key ) );
	}

	/**
	 * How much of an amount fits under the daily limit.
	 *
	 * @param int $amount Amount.
	 * @param int $today  Already earned today from limited kinds.
	 * @param int $limit  Daily limit; 0 for none.
	 */
	public static function underLimit( int $amount, int $today, int $limit ): int {
		return $limit > 0 ? max( 0, min( $amount, $limit - $today ) ) : max( 0, $amount );
	}

	/**
	 * Credits from views and clicks, with thousandths carried over.
	 *
	 * @param int $views     Views.
	 * @param int $clicks    Clicks.
	 * @param int $per_1000  Credits per 1,000 views.
	 * @param int $per_click Credits per click.
	 * @param int $carry     Thousandths of a credit carried over.
	 * @return array{0: int, 1: int} Credits, and thousandths to carry over.
	 */
	public static function fromAds( int $views, int $clicks, int $per_1000, int $per_click, int $carry ): array {
		$thousandths = max( 0, $carry ) + max( 0, $views ) * max( 0, $per_1000 );
		return array( intdiv( $thousandths, 1000 ) + max( 0, $clicks ) * max( 0, $per_click ), $thousandths % 1000 );
	}

	/** Midnight today in the site's time zone, as `Y-m-d H:i:s` UTC. */
	public static function todayStartUtc(): string {
		$midnight = new \DateTimeImmutable( 'today', wp_timezone() );
		return $midnight->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Give a member credits they earned.
	 *
	 * @param int    $user_id Member.
	 * @param string $kind    Kind.
	 * @param int    $amount  Amount.
	 * @param string $note    Note.
	 * @param int    $ref_id  What earned it.
	 * @return int What was given (less than asked when the daily limit is near; 0 for nothing).
	 */
	public static function give( int $user_id, string $kind, int $amount, string $note = '', int $ref_id = 0 ): int {
		if ( $amount <= 0 || ! Members::isMember( $user_id ) ) {
			return 0;
		}
		if ( in_array( $kind, self::LIMITED, true ) ) {
			$limit  = self::amount( 'earn_daily_limit' );
			$amount = self::underLimit( $amount, $limit ? Ledger::sum( $user_id, self::LIMITED, self::todayStartUtc() ) : 0, $limit );
			if ( 0 === $amount ) {
				return 0;
			}
		}
		$id = Ledger::record( $user_id, $amount, $kind, $note, $ref_id, 0 );
		return is_wp_error( $id ) ? 0 : $amount;
	}

	/**
	 * Take back what something earned, down to zero at most.
	 *
	 * @param int    $user_id Member.
	 * @param int    $amount  What it earned.
	 * @param string $note    Note.
	 * @param int    $ref_id  What it was.
	 */
	public static function takeBack( int $user_id, int $amount, string $note, int $ref_id ): void {
		$amount = min( $amount, Ledger::balance( $user_id ) );
		if ( $amount > 0 ) {
			Ledger::record( $user_id, -$amount, Ledger::TAKEN_BACK, $note, $ref_id, 0 );
		}
	}

	// ----- Signing up and visiting ----------------------------------------------------------------

	/**
	 * Welcome credits, once, when someone becomes a member.
	 *
	 * @internal Hooked to `set_user_role`, `add_user_role` and `user_register`.
	 *
	 * @param int $user_id User ID.
	 */
	public static function onRole( $user_id ): void {
		$user_id = (int) $user_id;
		$amount  = self::amount( 'earn_signup' );
		if ( ! $amount || get_user_meta( $user_id, self::SIGNUP_META, true ) || ! Members::isMember( $user_id ) ) {
			return;
		}
		update_user_meta( $user_id, self::SIGNUP_META, time() );
		self::give( $user_id, Ledger::EARN_SIGNUP, $amount, __( 'Welcome!', 'ad-network' ) );
	}

	/**
	 * Credits for the first visit of the day.
	 *
	 * @internal Hooked to `init`.
	 */
	public static function onVisit(): void {
		if ( ! is_user_logged_in() || wp_doing_cron() ) {
			return;
		}
		$amount = self::amount( 'earn_visit' );
		$user   = get_current_user_id();
		$today  = wp_date( 'Y-m-d' );
		if ( ! $amount || get_user_meta( $user, self::VISIT_META, true ) === $today || ! Members::isMember( $user ) ) {
			return;
		}
		update_user_meta( $user, self::VISIT_META, $today );
		self::give( $user, Ledger::EARN_VISIT, $amount );
	}

	// ----- Comments ------------------------------------------------------------------------------

	/**
	 * A new comment that's approved straight away. Fires for every new comment, whether it came
	 * through the comment form or from code (another plugin, WP-CLI).
	 *
	 * @internal Hooked to `wp_insert_comment`.
	 *
	 * @param int         $comment_id Comment ID.
	 * @param \WP_Comment $comment    Comment.
	 */
	public static function onNewComment( $comment_id, $comment ): void {
		if ( $comment instanceof \WP_Comment && '1' === (string) $comment->comment_approved ) {
			self::commentApproved( (int) $comment_id );
		}
	}

	/**
	 * @internal Hooked to `transition_comment_status`.
	 *
	 * @param string      $new     New status.
	 * @param string      $old     Old status.
	 * @param \WP_Comment $comment Comment.
	 */
	public static function onCommentStatus( $new, $old, $comment ): void {
		if ( ! $comment instanceof \WP_Comment || $new === $old ) {
			return;
		}
		if ( 'approved' === $new ) {
			self::commentApproved( (int) $comment->comment_ID );
		} elseif ( 'approved' === $old ) {
			self::commentRemoved( $comment );
		}
	}

	/**
	 * @internal Hooked to `delete_comment`.
	 *
	 * @param int|string  $comment_id Comment ID.
	 * @param \WP_Comment $comment    Comment.
	 */
	public static function onDeleteComment( $comment_id, $comment = null ): void {
		$comment = $comment instanceof \WP_Comment ? $comment : get_comment( (int) $comment_id );
		if ( $comment instanceof \WP_Comment ) {
			self::commentRemoved( $comment );
		}
	}

	private static function commentApproved( int $comment_id ): void {
		$comment = get_comment( $comment_id );
		$amount  = self::amount( 'earn_comment' );
		if ( ! $amount || ! $comment instanceof \WP_Comment || ! (int) $comment->user_id || in_array( $comment->comment_type, array( 'pingback', 'trackback' ), true ) ) {
			return;
		}
		if ( (int) get_comment_meta( $comment_id, self::EARNED_META, true ) > 0 ) {
			return;
		}
		/* translators: %s: post title */
		$note  = sprintf( __( 'On “%s”', 'ad-network' ), get_the_title( (int) $comment->comment_post_ID ) );
		$given = self::give( (int) $comment->user_id, Ledger::EARN_COMMENT, $amount, $note, $comment_id );
		if ( $given > 0 ) {
			update_comment_meta( $comment_id, self::EARNED_META, $given );
		}
	}

	private static function commentRemoved( \WP_Comment $comment ): void {
		$id     = (int) $comment->comment_ID;
		$earned = (int) get_comment_meta( $id, self::EARNED_META, true );
		if ( $earned <= 0 ) {
			return;
		}
		delete_comment_meta( $id, self::EARNED_META );
		/* translators: %s: post title */
		self::takeBack( (int) $comment->user_id, $earned, sprintf( __( 'Comment on “%s” removed', 'ad-network' ), get_the_title( (int) $comment->comment_post_ID ) ), $id );
	}

	// ----- Posts ---------------------------------------------------------------------------------

	/**
	 * @internal Hooked to `transition_post_status`.
	 *
	 * @param string   $new  New status.
	 * @param string   $old  Old status.
	 * @param \WP_Post $post Post.
	 */
	public static function onPostStatus( $new, $old, $post ): void {
		if ( ! $post instanceof \WP_Post || 'post' !== $post->post_type || $new === $old ) {
			return;
		}
		$earned = (int) get_post_meta( $post->ID, self::EARNED_META, true );
		if ( 'publish' === $new && $earned <= 0 ) {
			$given = self::give( (int) $post->post_author, Ledger::EARN_POST, self::amount( 'earn_post' ), get_the_title( $post ), $post->ID );
			if ( $given > 0 ) {
				update_post_meta( $post->ID, self::EARNED_META, $given );
			}
		} elseif ( 'trash' === $new && $earned > 0 ) {
			delete_post_meta( $post->ID, self::EARNED_META );
			/* translators: %s: post title */
			self::takeBack( (int) $post->post_author, $earned, sprintf( __( '“%s” trashed', 'ad-network' ), get_the_title( $post ) ), $post->ID );
		}
	}

	// ----- Ads on members' posts -------------------------------------------------------------------

	/**
	 * Every hour: the allowance, credits for ads seen on members' posts, and billing members' ads.
	 *
	 * @internal Hooked to `adn_credits_hourly`.
	 */
	public static function hourly(): void {
		Allowance::run();
		self::countAds();
		Spending::bill();
		\AdNetwork\Exchange\Hub::pay();
	}

	/**
	 * Credit members for views and clicks of ads on their posts since the last count.
	 */
	public static function countAds(): void {
		global $wpdb;
		if ( ! Features::on( Features::TRACKING ) ) {
			return;
		}
		$events = Events::table();
		$posts  = $wpdb->posts;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Table names can't be placeholders.
		$last   = (int) $wpdb->get_var( "SELECT MAX(id) FROM `$events`" );
		$cursor = get_option( self::CURSOR, null );
		update_option( self::CURSOR, $last, false );
		if ( null === $cursor || $last <= (int) $cursor ) {
			return; // The first count starts now: nothing earlier is paid.
		}
		$per_1000  = self::amount( 'earn_views' );
		$per_click = self::amount( 'earn_click' );
		if ( ! $per_1000 && ! $per_click ) {
			return;
		}

		// Views and clicks after the cursor, by the author of the post they were on. Not counted:
		// the author seeing ads on their own post, and the author's own ads.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_author AS author,
					SUM(f.event = %d) AS views,
					SUM(f.event = %d) AS clicks
				FROM `$events` f
				JOIN `$events` s ON s.id = f.ref_id
				JOIN `$posts` p ON p.ID = s.page_id
				JOIN `$posts` a ON a.ID = f.ad_id
				WHERE f.id > %d AND f.id <= %d
					AND f.event IN (%d, %d)
					AND p.post_type = 'post'
					AND s.user_id <> p.post_author
					AND a.post_author <> p.post_author
				GROUP BY p.post_author",
				Events::VIEW,
				Events::CLICK,
				(int) $cursor,
				$last,
				Events::VIEW,
				Events::CLICK
			)
		);
		// phpcs:enable

		foreach ( (array) $rows as $row ) {
			$author = (int) $row->author;
			if ( ! Members::isMember( $author ) ) {
				continue;
			}
			$views  = (int) $row->views;
			$clicks = (int) $row->clicks;
			[ $credits, $carry ] = self::fromAds( $views, $clicks, $per_1000, $per_click, (int) get_user_meta( $author, self::CARRY_META, true ) );
			update_user_meta( $author, self::CARRY_META, $carry );
			if ( $credits > 0 ) {
				$note = sprintf(
					/* translators: 1: number of views, 2: number of clicks */
					_n( '%1$s views, %2$s click', '%1$s views, %2$s clicks', $clicks, 'ad-network' ),
					number_format_i18n( $views ),
					number_format_i18n( $clicks )
				);
				self::give( $author, Ledger::EARN_ADS, $credits, $note );
			}
		}
	}
}
