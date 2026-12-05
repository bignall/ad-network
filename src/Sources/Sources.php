<?php
/**
 * Content sources: lists another plugin generates on each page view (recent answers, recent
 * questions, ...), picked at random and weighted toward recent items. Nothing is stored as an ad.
 *
 * A plugin registers a source on the `adn_register_sources` action:
 *
 *   adn_register_source( 'acme/recent-posts', array(
 *       'label'    => 'Recent posts (Acme)',
 *       'items'    => fn ( int $pool, array $args ): array => ...,  // Newest first: list of array( 'id' => 12, 'time' => 1765000000 ). $pool 0 = all.
 *       'render'   => fn ( array $ids, array $args ): string => ..., // The whole list for the picked IDs, in the order given. '' for nothing.
 *       'args'     => fn ( array $raw ): array => ...,               // Optional: clean the args a page passes (they come back from the browser).
 *       'type'     => 'posts',                                        // Optional: the IDs are posts (or 'comments'). Lets adn_random = acme/recent-posts work in a post loop.
 *       'defaults' => array( 'pool' => 50, 'half_life' => 7, 'order' => 'random' ), // Optional. order: random or newest.
 *   ) );
 *
 * and shows it with adn_source_spot( 'acme/recent-posts', 6, $args ) or
 * [adn_slot source="acme/recent-posts" count="6"]. $args may hold 'look' (links, cards or
 * excerpts, cleaned by Ad Network) for sources that use the built-in Looks.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sources;

use AdNetwork\Settings;

final class Sources {

	public const DEFAULT_POOL      = 50;
	public const DEFAULT_HALF_LIFE = 7;
	public const MAX_COUNT         = 50;
	public const MAX_POOL          = 1000;

	/** A source whose items are post IDs (it can feed a post loop). */
	public const TYPE_POSTS = 'posts';

	/** A source whose items are comment IDs. */
	public const TYPE_COMMENTS = 'comments';

	/** Show the picked items in random order. */
	public const ORDER_RANDOM = 'random';

	/** Show the picked items newest first. */
	public const ORDER_NEWEST = 'newest';

	/** @var array<string, array{label: string, description: string, type: string, items: callable, render: callable, args: callable|null, defaults: array{pool: int, half_life: float, order: string}}> */
	private static array $sources = array();

	private static bool $registered = false;

	public static function init(): void {
		// Late on init, so the registering plugins have loaded and translations are available.
		add_action( 'init', array( self::class, 'collect' ), 20 );
	}

	/** Ask plugins for their sources, once. */
	public static function collect(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		/**
		 * Register content sources with adn_register_source().
		 */
		do_action( 'adn_register_sources' );
	}

	/**
	 * Add a source. See the class description for the arguments.
	 *
	 * @param array<string, mixed> $args Source definition.
	 */
	public static function register( string $key, array $args ): bool {
		$key = self::sanitizeKey( $key );
		if ( '' === $key || ! isset( $args['items'], $args['render'] ) || ! is_callable( $args['items'] ) || ! is_callable( $args['render'] ) ) {
			return false;
		}
		$defaults              = (array) ( $args['defaults'] ?? array() );
		self::$sources[ $key ] = array(
			'label'       => (string) ( $args['label'] ?? $key ),
			'description' => (string) ( $args['description'] ?? '' ),
			'type'        => (string) preg_replace( '/[^a-z_]/', '', strtolower( (string) ( $args['type'] ?? '' ) ) ),
			'items'       => $args['items'],
			'render'      => $args['render'],
			'args'        => isset( $args['args'] ) && is_callable( $args['args'] ) ? $args['args'] : null,
			'defaults'    => array(
				'pool'      => self::clampPool( (int) ( $defaults['pool'] ?? self::DEFAULT_POOL ) ),
				'half_life' => self::clampHalfLife( (float) ( $defaults['half_life'] ?? self::DEFAULT_HALF_LIFE ) ),
				'order'     => self::cleanOrder( $defaults['order'] ?? self::ORDER_RANDOM ),
			),
		);
		return true;
	}

	/** Letters, digits and _ - / only, e.g. "pulse-question/recent-answers". */
	public static function sanitizeKey( string $key ): string {
		return substr( (string) preg_replace( '#[^a-z0-9_\-/]#', '', strtolower( $key ) ), 0, 80 );
	}

	public static function exists( string $key ): bool {
		self::collect();
		return isset( self::$sources[ $key ] );
	}

	/** The kind of IDs a source gives: TYPE_POSTS, TYPE_COMMENTS or '' (unknown). */
	public static function type( string $key ): string {
		self::collect();
		return self::$sources[ $key ]['type'] ?? '';
	}

	/** @return array<string, array{label: string, description: string, defaults: array{pool: int, half_life: float, order: string}}> */
	public static function all(): array {
		self::collect();
		return array_map(
			static fn ( array $s ): array => array(
				'label'       => $s['label'],
				'description' => $s['description'],
				'defaults'    => $s['defaults'],
			),
			self::$sources
		);
	}

	/**
	 * A source's settings: how many recent items to pick from (0 = all), the half-life in days,
	 * the order to show them in, and the ads to mix in (see ListAds).
	 *
	 * @return array{pool: int, half_life: float, order: string, ads_every: int, ads_category: string, ads_size: string}
	 */
	public static function config( string $key ): array {
		$defaults = self::$sources[ $key ]['defaults'] ?? array(
			'pool'      => self::DEFAULT_POOL,
			'half_life' => self::DEFAULT_HALF_LIFE,
			'order'     => self::ORDER_RANDOM,
		);
		$saved    = (array) ( ( (array) Settings::get( 'sources' ) )[ $key ] ?? array() );
		return array(
			'pool'      => self::clampPool( (int) ( $saved['pool'] ?? $defaults['pool'] ) ),
			'half_life' => self::clampHalfLife( (float) ( $saved['half_life'] ?? $defaults['half_life'] ) ),
			'order'     => self::cleanOrder( $saved['order'] ?? $defaults['order'] ),
		) + ListAds::clean( $saved );
	}

	/** "newest" or "random" (anything else). */
	public static function cleanOrder( mixed $order ): string {
		return self::ORDER_NEWEST === $order ? self::ORDER_NEWEST : self::ORDER_RANDOM;
	}

	public static function clampPool( int $pool ): int {
		return max( 0, min( self::MAX_POOL, $pool ) );
	}

	public static function clampHalfLife( float $days ): float {
		return round( max( 0.0, min( 3650.0, $days ) ), 2 );
	}

	/**
	 * Clean the args a page passed for a source, with the source's own callback.
	 *
	 * @param array<string, mixed> $raw Args.
	 * @return array<string, mixed>
	 */
	public static function cleanArgs( string $key, array $raw ): array {
		$callback = self::$sources[ $key ]['args'] ?? null;
		$out      = null !== $callback ? (array) $callback( $raw ) : array();
		// The look is Ad Network's: every source gets it cleaned, and those that draw their own
		// lists ignore it.
		if ( isset( $raw['look'] ) ) {
			$out['look'] = Looks::clean( $raw['look'] );
		}
		// So are a spot's own ad settings, which replace the source's.
		if ( ListAds::overrides( $raw ) ) {
			$out += ListAds::clean( $raw );
		}
		return $out;
	}

	/**
	 * Pick up to $count items at random, weighted toward recent ones, and render them.
	 *
	 * @param array<string, mixed> $args Cleaned args for the source.
	 * @return string The list, or '' when the source is unknown or has nothing to show.
	 */
	public static function render( string $key, int $count, array $args = array(), ?WeightedSample $sampler = null ): string {
		if ( ! self::exists( $key ) ) {
			return '';
		}
		$ids = self::pick( $key, $count, $args, $sampler );
		if ( ! $ids ) {
			return '';
		}
		$html = (string) ( self::$sources[ $key ]['render'] )( $ids, $args );
		return ListAds::insert( $html, self::adsFor( $key, $args ) );
	}

	/**
	 * The ads to mix into a source's list: the spot's own settings if it has any, else the source's.
	 *
	 * @param array<string, mixed> $args Cleaned args.
	 * @return array{ads_every: int, ads_category: string, ads_size: string}
	 */
	public static function adsFor( string $key, array $args ): array {
		return ListAds::overrides( $args ) ? ListAds::clean( $args ) : ListAds::clean( self::config( $key ) );
	}

	/**
	 * The IDs to show, in the source's order (random, or newest first).
	 *
	 * @param array<string, mixed> $args Cleaned args for the source.
	 * @return list<int|string>
	 */
	public static function pick( string $key, int $count, array $args = array(), ?WeightedSample $sampler = null, ?int $now = null ): array {
		if ( ! self::exists( $key ) ) {
			return array();
		}
		$count  = max( 1, min( self::MAX_COUNT, $count ) );
		$config = self::config( $key );
		return self::choose( self::items( $key, $config['pool'], $args ), $count, $config['half_life'], $sampler ?? new WeightedSample(), $now ?? time(), $config['order'] );
	}

	/**
	 * A source's candidates, newest first.
	 *
	 * @param int                  $pool How many (0 = all).
	 * @param array<string, mixed> $args Cleaned args for the source.
	 * @return list<array{id: int|string, time: int}>
	 */
	public static function items( string $key, int $pool, array $args = array() ): array {
		if ( ! self::exists( $key ) ) {
			return array();
		}
		return array_values( (array) ( self::$sources[ $key ]['items'] )( $pool, $args ) );
	}

	/**
	 * Choose from items by recency weight, then put them in random order or newest first.
	 *
	 * @param list<array{id: int|string, time: int}> $items Candidates.
	 * @param string                                 $order ORDER_RANDOM or ORDER_NEWEST.
	 * @return list<int|string>
	 */
	public static function choose( array $items, int $count, float $half_life, WeightedSample $sampler, int $now, string $order = self::ORDER_RANDOM ): array {
		$weights = array();
		$times   = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['id'] ) ) {
				continue;
			}
			$id             = $item['id'];
			$time           = (int) ( $item['time'] ?? $now );
			$times[ $id ]   = $time;
			$weights[ $id ] = WeightedSample::recency( ( $now - $time ) / DAY_IN_SECONDS, $half_life );
		}
		$picked = $sampler->pick( $weights, $count );
		if ( self::ORDER_NEWEST !== $order ) {
			return $sampler->shuffle( $picked );
		}
		usort( $picked, static fn ( $a, $b ): int => $times[ $b ] <=> $times[ $a ] );
		return $picked;
	}

	/**
	 * Clean the "Content sources" settings. Settings of sources that aren't registered right now
	 * (their plugin is off) are kept.
	 *
	 * @param mixed                $input   Submitted rows: key => array( pool, half_life ).
	 * @param array<string, mixed> $current Saved rows.
	 * @return array<string, array{pool: int, half_life: float, order: string, ads_every: int, ads_category: string, ads_size: string}>
	 */
	public static function sanitizeSettings( mixed $input, array $current ): array {
		$out = array();
		foreach ( $current as $key => $row ) {
			if ( is_array( $row ) ) {
				$out[ self::sanitizeKey( (string) $key ) ] = array(
					'pool'      => self::clampPool( (int) ( $row['pool'] ?? self::DEFAULT_POOL ) ),
					'half_life' => self::clampHalfLife( (float) ( $row['half_life'] ?? self::DEFAULT_HALF_LIFE ) ),
					'order'     => self::cleanOrder( $row['order'] ?? self::ORDER_RANDOM ),
				) + ListAds::clean( $row );
			}
		}
		foreach ( is_array( $input ) ? $input : array() as $key => $row ) {
			$key = self::sanitizeKey( (string) $key );
			if ( '' === $key || ! is_array( $row ) ) {
				continue;
			}
			$out[ $key ] = array(
				'pool'      => ! empty( $row['all'] ) ? 0 : self::clampPool( max( 1, (int) ( $row['pool'] ?? self::DEFAULT_POOL ) ) ),
				'half_life' => self::clampHalfLife( (float) ( $row['half_life'] ?? self::DEFAULT_HALF_LIFE ) ),
				'order'     => self::cleanOrder( $row['order'] ?? self::ORDER_RANDOM ),
			) + ListAds::clean( $row );
		}
		return $out;
	}

	/** Forget registered sources (tests). */
	public static function reset(): void {
		self::$sources    = array();
		self::$registered = false;
	}
}
