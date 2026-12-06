<?php
/**
 * The allowance: every member gets a set amount every day, week, month, year or number of days.
 *
 * Payments fall at the start of each period in the site's time zone: midnight for a day, the first
 * day of the week (Settings → General), the 1st of the month, 1 January. "Every N days" counts
 * from the day the allowance was set. The first payment is at the start of the next period after
 * it's set or changed, and one missed (the site was down, say) is paid once, not once for each
 * period missed.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Credits;

use AdNetwork\Members;
use AdNetwork\Settings;

final class Allowance {

	public const PERIODS = array( 'day', 'week', 'month', 'year', 'days' );

	/** Option: when the next payment is due (a timestamp). */
	public const NEXT = 'adn_allowance_next';

	public static function init(): void {
		add_action( 'update_option_' . Settings::OPTION, array( self::class, 'onSettings' ), 10, 2 );
	}

	/**
	 * The start of the next period after a time.
	 *
	 * @param string             $every      day, week, month, year or days.
	 * @param int                $days       For `days`: how many.
	 * @param \DateTimeImmutable $now        Now, in the site's time zone.
	 * @param int                $week_start First day of the week: 0 Sunday … 6 Saturday.
	 */
	public static function nextStart( string $every, int $days, \DateTimeImmutable $now, int $week_start = 1 ): \DateTimeImmutable {
		$today = $now->setTime( 0, 0 );
		switch ( $every ) {
			case 'week':
				$ahead = ( $week_start - (int) $today->format( 'w' ) + 7 ) % 7;
				return $today->modify( '+' . ( $ahead ? $ahead : 7 ) . ' days' );
			case 'month':
				return $today->modify( 'first day of next month' );
			case 'year':
				return $today->setDate( (int) $today->format( 'Y' ) + 1, 1, 1 );
			case 'days':
				return $today->modify( '+' . max( 1, $days ) . ' days' );
			default:
				return $today->modify( '+1 day' );
		}
	}

	/**
	 * How the period reads, for notes: "Monthly allowance", "Allowance (every 10 days)".
	 *
	 * @param string $every Period.
	 * @param int    $days  For `days`.
	 */
	public static function label( string $every, int $days ): string {
		switch ( $every ) {
			case 'week':
				return __( 'Weekly allowance', 'ad-network' );
			case 'month':
				return __( 'Monthly allowance', 'ad-network' );
			case 'year':
				return __( 'Yearly allowance', 'ad-network' );
			case 'days':
				/* translators: %d: number of days */
				return sprintf( _n( 'Allowance (every %d day)', 'Allowance (every %d days)', $days, 'ad-network' ), $days );
			default:
				return __( 'Daily allowance', 'ad-network' );
		}
	}

	/** @return array{amount: int, every: string, days: int} */
	public static function config(): array {
		$every = (string) Settings::get( 'allowance_every' );
		return array(
			'amount' => max( 0, (int) Settings::get( 'allowance_amount' ) ),
			'every'  => in_array( $every, self::PERIODS, true ) ? $every : 'month',
			'days'   => max( 1, (int) Settings::get( 'allowance_days' ) ),
		);
	}

	/**
	 * When the next payment is due, or null with no allowance set.
	 */
	public static function nextAt(): ?int {
		$config = self::config();
		if ( ! $config['amount'] ) {
			return null;
		}
		$next = (int) get_option( self::NEXT, 0 );
		if ( ! $next ) {
			$next = self::nextStart( $config['every'], $config['days'], new \DateTimeImmutable( 'now', wp_timezone() ), (int) get_option( 'start_of_week', 1 ) )->getTimestamp();
			update_option( self::NEXT, $next, false );
		}
		return $next;
	}

	/**
	 * Pay the allowance if it's due. Runs hourly.
	 *
	 * @return int How many members were paid.
	 */
	public static function run(): int {
		$next = self::nextAt();
		if ( null === $next || time() < $next ) {
			return 0;
		}
		$config = self::config();
		// Set the next one first, so a slow run can't pay twice.
		update_option( self::NEXT, self::nextStart( $config['every'], $config['days'], new \DateTimeImmutable( 'now', wp_timezone() ), (int) get_option( 'start_of_week', 1 ) )->getTimestamp(), false );

		$note = self::label( $config['every'], $config['days'] );
		$paid = 0;
		foreach ( Members::userIds() as $user_id ) {
			if ( ! is_wp_error( Ledger::record( $user_id, $config['amount'], Ledger::ALLOWANCE, $note, 0, 0 ) ) ) {
				++$paid;
			}
		}
		return $paid;
	}

	/**
	 * A new amount or period starts counting again from now.
	 *
	 * @internal Hooked to `update_option_adn_settings`.
	 *
	 * @param mixed $old Old settings.
	 * @param mixed $new New settings.
	 */
	public static function onSettings( $old, $new ): void {
		$keys = array( 'allowance_amount', 'allowance_every', 'allowance_days' );
		foreach ( $keys as $key ) {
			if ( ( is_array( $old ) ? ( $old[ $key ] ?? null ) : null ) != ( is_array( $new ) ? ( $new[ $key ] ?? null ) : null ) ) { // phpcs:ignore Universal.Operators.StrictComparisons -- "5" and 5 are the same setting.
				delete_option( self::NEXT );
				return;
			}
		}
	}
}
