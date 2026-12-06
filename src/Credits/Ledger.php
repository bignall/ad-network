<?php
/**
 * Members' credits: add or take them, read balances and history.
 *
 * Every change is a new row in the ledger table (LedgerTable); rows are never edited or deleted,
 * so the history always adds up. A row stores the balance after it. The newest balance is also
 * kept in user meta, so showing it (in the admin bar, say) costs no query.
 *
 * A balance never goes below zero: taking more than a member has fails, unless the change is made
 * by hand by someone who chose to allow it.
 *
 * Other code adds entries through record():
 *
 *     $id = Ledger::record( $user_id, 25, 'my_bonus', 'Welcome bonus' );
 *     if ( is_wp_error( $id ) ) { ... }
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Credits;

final class Ledger {

	/** A change made by hand on Ads → Credits. */
	public const ADJUST = 'adjust';

	/** Given to every member at once on Ads → Credits. */
	public const GIFT = 'gift';

	/** The regular allowance (see Allowance). */
	public const ALLOWANCE = 'allowance';

	/** Earned (see Earning). */
	public const EARN_SIGNUP  = 'earn_signup';
	public const EARN_VISIT   = 'earn_visit';
	public const EARN_COMMENT = 'earn_comment';
	public const EARN_POST    = 'earn_post';
	public const EARN_ADS     = 'earn_ads';

	/** Earned by a member's website showing exchange ads (see Exchange\Hub). */
	public const EARN_EXCHANGE = 'earn_exchange';

	/** Paid for a member's ad's views and clicks (see Spending). */
	public const SPEND = 'spend';

	/** Taken back when what earned it is removed (a comment trashed, say). */
	public const TAKEN_BACK = 'taken_back';

	/** User meta holding the member's balance. */
	public const BALANCE_META = '_adn_credits';

	/** Longest note kept. */
	public const NOTE_LENGTH = 255;

	private static ?LedgerTable $table = null;

	public static function table(): LedgerTable {
		return self::$table ??= new LedgerTable();
	}

	/**
	 * What each kind of entry is called. Later releases (earning, spending) and other plugins add
	 * theirs through the `adn_ledger_kinds` filter.
	 *
	 * @return array<string, string> Kind => label.
	 */
	public static function kinds(): array {
		$kinds = array(
			self::ADJUST       => __( 'Changed by hand', 'ad-network' ),
			self::GIFT         => __( 'Gift to every member', 'ad-network' ),
			self::ALLOWANCE    => __( 'Allowance', 'ad-network' ),
			self::EARN_SIGNUP  => __( 'Welcome', 'ad-network' ),
			self::EARN_VISIT   => __( 'Daily visit', 'ad-network' ),
			self::EARN_COMMENT => __( 'Comment approved', 'ad-network' ),
			self::EARN_POST    => __( 'Post published', 'ad-network' ),
			self::EARN_ADS     => __( 'Ads on your posts', 'ad-network' ),
			self::EARN_EXCHANGE => __( 'Exchange ads on your site', 'ad-network' ),
			self::TAKEN_BACK   => __( 'Taken back', 'ad-network' ),
			self::SPEND        => __( 'Ad views and clicks', 'ad-network' ),
		);
		/**
		 * Filters the labels of ledger entry kinds.
		 *
		 * @param array<string, string> $kinds Kind => label.
		 */
		return (array) apply_filters( 'adn_ledger_kinds', $kinds );
	}

	public static function kindLabel( string $kind ): string {
		$kinds = self::kinds();
		return isset( $kinds[ $kind ] ) ? (string) $kinds[ $kind ] : $kind;
	}

	/**
	 * The balance after a change, or null when it would go below zero and that isn't allowed.
	 *
	 * @param int  $before        Balance now.
	 * @param int  $amount        Change: positive adds, negative takes.
	 * @param bool $allowNegative Whether the balance may go below zero.
	 */
	public static function next( int $before, int $amount, bool $allowNegative = false ): ?int {
		$after = $before + $amount;
		return $after < 0 && $amount < 0 && ! $allowNegative ? null : $after;
	}

	/**
	 * A member's balance.
	 *
	 * @param int $user_id User ID.
	 */
	public static function balance( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$meta = get_user_meta( $user_id, self::BALANCE_META, true );
		if ( '' !== $meta && false !== $meta ) {
			return (int) $meta;
		}
		$balance = self::storedBalance( $user_id );
		update_user_meta( $user_id, self::BALANCE_META, $balance );
		return $balance;
	}

	/**
	 * Add credits to a member's balance (a positive amount) or take them (a negative one).
	 *
	 * @param int      $user_id       Member.
	 * @param int      $amount        Change; not zero.
	 * @param string   $kind          What it's for, e.g. `adjust`. See kinds().
	 * @param string   $note          Shown in the history.
	 * @param int      $ref_id        What it's about, e.g. an ad ID. 0 for nothing.
	 * @param int|null $by            Who made it; null for the current user (0 for the site itself).
	 * @param bool     $allowNegative Whether the balance may go below zero.
	 * @return int|\WP_Error The new entry's ID.
	 */
	public static function record( int $user_id, int $amount, string $kind, string $note = '', int $ref_id = 0, ?int $by = null, bool $allowNegative = false ): int|\WP_Error {
		global $wpdb;

		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return new \WP_Error( 'adn_ledger_user', __( 'That user doesn\'t exist.', 'ad-network' ) );
		}
		if ( 0 === $amount ) {
			return new \WP_Error( 'adn_ledger_zero', __( 'The amount can\'t be zero.', 'ad-network' ) );
		}
		$kind = sanitize_key( $kind );
		if ( '' === $kind ) {
			return new \WP_Error( 'adn_ledger_kind', __( 'Every entry needs a kind.', 'ad-network' ) );
		}

		// One change at a time per member, so two at once can't both spend the same credits.
		$lock = 'adn_ledger_' . $wpdb->prefix . $user_id;
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '0' === (string) $got ) {
			return new \WP_Error( 'adn_ledger_busy', __( 'Another change to this balance is being saved. Try again.', 'ad-network' ) );
		}

		try {
			$before = self::storedBalance( $user_id );
			$after  = self::next( $before, $amount, $allowNegative );
			if ( null === $after ) {
				return new \WP_Error(
					'adn_ledger_insufficient',
					sprintf(
						/* translators: 1: amount being taken, e.g. "50 credits", 2: balance, e.g. "20 credits" */
						__( 'That would take %1$s, but the balance is only %2$s.', 'ad-network' ),
						Credits::format( -$amount ),
						Credits::format( $before )
					),
					array( 'balance' => $before )
				);
			}

			$row = array(
				'user_id'    => $user_id,
				'amount'     => $amount,
				'balance'    => $after,
				'kind'       => $kind,
				'ref_id'     => max( 0, $ref_id ),
				'note'       => self::cleanNote( $note ),
				'by_user'    => max( 0, $by ?? get_current_user_id() ),
				'created_at' => current_time( 'mysql', true ),
			);
			$ok  = $wpdb->insert( self::table()->tableName(), $row, array( '%d', '%d', '%d', '%s', '%d', '%s', '%d', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( false === $ok ) {
				return new \WP_Error( 'adn_ledger_db', __( 'The change couldn\'t be saved.', 'ad-network' ) );
			}
			$row['id'] = (int) $wpdb->insert_id;
			update_user_meta( $user_id, self::BALANCE_META, $after );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		/**
		 * Fires after a ledger entry is saved.
		 *
		 * @param array<string, mixed> $row The entry: id, user_id, amount, balance, kind, ref_id, note, by_user, created_at (UTC).
		 */
		do_action( 'adn_ledger_recorded', $row );
		return $row['id'];
	}

	/**
	 * Ledger entries, newest first.
	 *
	 * @param array{user_id?: int, kind?: string, page?: int, per_page?: int} $args Filters.
	 * @return array{rows: list<object>, total: int}
	 */
	public static function entries( array $args = array() ): array {
		global $wpdb;
		$table = self::table()->tableName();
		$where = array( '1=1' );
		$vals  = array();
		if ( ! empty( $args['user_id'] ) ) {
			$where[] = 'user_id = %d';
			$vals[]  = (int) $args['user_id'];
		}
		if ( ! empty( $args['kind'] ) ) {
			$where[] = 'kind = %s';
			$vals[]  = sanitize_key( (string) $args['kind'] );
		}
		$per  = max( 1, min( 200, (int) ( $args['per_page'] ?? 50 ) ) );
		$page = max( 1, (int) ( $args['page'] ?? 1 ) );
		$sql  = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders -- Table names can't be placeholders; the WHERE parts are built above.
		$total = (int) $wpdb->get_var( $vals ? $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE $sql", $vals ) : "SELECT COUNT(*) FROM `$table` WHERE $sql" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$table` WHERE $sql ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $vals, array( $per, ( $page - 1 ) * $per ) ) ) );
		// phpcs:enable

		return array(
			'rows'  => array_values( (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * How much a member got from some kinds of entry since a time.
	 *
	 * @param int          $user_id User ID.
	 * @param list<string> $kinds   Kinds.
	 * @param string       $since   `Y-m-d H:i:s` in UTC.
	 */
	public static function sum( int $user_id, array $kinds, string $since ): int {
		global $wpdb;
		if ( ! $kinds ) {
			return 0;
		}
		$table = self::table()->tableName();
		$marks = implode( ',', array_fill( 0, count( $kinds ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders -- Table names can't be placeholders; one %s per kind.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM `$table` WHERE user_id = %d AND kind IN ($marks) AND created_at >= %s", array_merge( array( $user_id ), $kinds, array( $since ) ) ) );
	}

	/**
	 * Clean a note: plain text, one line, at most NOTE_LENGTH characters.
	 *
	 * @param string $note Note.
	 */
	public static function cleanNote( string $note ): string {
		$note = sanitize_text_field( $note );
		return function_exists( 'mb_substr' ) ? mb_substr( $note, 0, self::NOTE_LENGTH ) : substr( $note, 0, self::NOTE_LENGTH );
	}

	/**
	 * The balance from the newest ledger row.
	 *
	 * @param int $user_id User ID.
	 */
	private static function storedBalance( int $user_id ): int {
		global $wpdb;
		$table = self::table()->tableName();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT balance FROM `$table` WHERE user_id = %d ORDER BY id DESC LIMIT 1", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Table names can't be placeholders.
	}
}
