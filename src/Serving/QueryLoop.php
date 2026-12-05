<?php
/**
 * "Random pick" for the block editor's Query Loop block.
 *
 * The editor adds a panel to Query Loop blocks (assets/block/query-random.js) that stores the
 * chosen source in the block's own query settings, as query.adnRandom. When the page is built,
 * that becomes the adn_random argument of the loop's query (see Sources\RandomPosts), so the loop
 * shows a random pick of the posts it would find, newer ones more likely.
 *
 * Loops that inherit the page's query (archives, search) are left alone: their pages and
 * page links belong to the page.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Serving;

use AdNetwork\App;
use AdNetwork\Sources\RandomPosts;
use AdNetwork\Sources\Sources;

final class QueryLoop {

	public const HANDLE = 'adn-query-random';

	/** The key in the Query Loop block's query attribute. */
	public const KEY = 'adnRandom';

	public static function init(): void {
		add_filter( 'query_loop_block_query_vars', array( self::class, 'queryVars' ), 10, 2 );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editorAssets' ) );
	}

	/**
	 * Add adn_random to a Query Loop's query when its block asks for a random pick.
	 *
	 * @param array<string, mixed> $query Query arguments.
	 * @param \WP_Block            $block The post template (or pagination) block.
	 * @return array<string, mixed>
	 */
	public static function queryVars( array $query, $block ): array {
		$settings = $block instanceof \WP_Block && is_array( $block->context['query'] ?? null ) ? $block->context['query'] : array();
		$choice   = Sources::sanitizeKey( (string) ( $settings[ self::KEY ] ?? '' ) );
		if ( '' === $choice || ! empty( $settings['inherit'] ) ) {
			return $query;
		}
		$query[ RandomPosts::QUERY_VAR ] = $choice;
		return $query;
	}

	/**
	 * Sources a post loop can use: Random posts and every source whose items are posts (those made
	 * in the settings, and plugin sources registered with 'type' => 'posts').
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public static function choices(): array {
		$out = array();
		foreach ( Sources::all() as $key => $source ) {
			if ( RandomPosts::SOURCE === $key || Sources::TYPE_POSTS === Sources::type( $key ) ) {
				$out[] = array(
					'value' => (string) $key,
					'label' => (string) $source['label'],
				);
			}
		}
		return $out;
	}

	public static function editorAssets(): void {
		wp_enqueue_script(
			self::HANDLE,
			App::url( 'assets/block/query-random.js' ),
			array( 'wp-hooks', 'wp-compose', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n' ),
			App::version(),
			true
		);
		wp_set_script_translations( self::HANDLE, 'ad-network' );
		wp_add_inline_script(
			self::HANDLE,
			'window.adnQueryRandom=' . wp_json_encode(
				array(
					'sources'  => self::choices(),
					'settings' => admin_url( 'edit.php?post_type=' . \AdNetwork\Ads::POST_TYPE . '&page=' . \AdNetwork\Admin\SettingsPage::SLUG . '#adn-sources' ),
				)
			) . ';',
			'before'
		);
	}
}
