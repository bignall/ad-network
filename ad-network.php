<?php
/**
 * Plugin Name:       Ad Network
 * Description:       Run your own ads: image and HTML ads grouped into categories and rated 1–5 stars, shown at random (higher-rated ads more often) with a shortcode, block, widget or automatic placements. Page-cache safe.
 * Version:           0.17.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            RB Creative Solutions
 * Author URI:        https://rbcreativesolutions.net
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ad-network
 *
 * @package AdNetwork
 */

defined( 'ABSPATH' ) || exit;

// Keep this file PHP 5.6-compatible so old hosts get a notice instead of a parse error.
if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Ad Network requires PHP 8.1 or newer.', 'ad-network' ) . '</p></div>';
		}
	);
	return;
}

if ( ! file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Ad Network is missing its dependencies. Run "composer install" in the plugin folder, or install a release zip.', 'ad-network' ) . '</p></div>';
		}
	);
	return;
}

if ( file_exists( __DIR__ . '/vendor-prefixed/autoload.php' ) ) {
	require_once __DIR__ . '/vendor-prefixed/autoload.php';
}
require_once __DIR__ . '/vendor/autoload.php';

define( 'ADN_FILE', __FILE__ );

AdNetwork\Bootstrap::plugin( __FILE__ )->boot();

/**
 * Template tag: print an ad slot for a placement, a category, a size, or a category and size.
 *
 *   adn_slot( 'sidebar' );
 *   adn_slot( array( 'category' => 'hero' ) );
 *   adn_slot( array( 'category' => 'hero', 'size' => 'leaderboard' ) );
 *   adn_slot( array( 'size' => 'medium_rectangle', 'mobile' => 'mobile_banner' ) );
 *
 * @param string|array<string, string> $placement Placement key, or slot attributes.
 */
function adn_slot( $placement ) {
	if ( class_exists( 'AdNetwork\\Serving\\Slot' ) && AdNetwork\App::ready() ) {
		echo AdNetwork\Serving\Slot::fromArgs( is_array( $placement ) ? $placement : array( 'placement' => (string) $placement ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}

/**
 * Register a content source: a list generated on each page view and picked at random, weighted
 * toward recent items. Call it on the `adn_register_sources` action. See AdNetwork\Sources\Sources.
 *
 * @param string               $key  Source key, e.g. "acme/recent-posts".
 * @param array<string, mixed> $args label, items, render, and optionally description, args, defaults.
 */
function adn_register_source( $key, $args ) {
	return class_exists( 'AdNetwork\\Sources\\Sources' ) && AdNetwork\Sources\Sources::register( (string) $key, (array) $args );
}

/**
 * Markup for a content source's spot, or '' if the source isn't registered (so the caller can
 * fall back to its own list).
 *
 *   echo adn_source_spot( 'acme/recent-posts', 6 );
 *
 * @param string               $key   Source key.
 * @param int                  $count How many items to show.
 * @param array<string, mixed> $args  Args for the source, e.g. items to leave out.
 */
function adn_source_spot( $key, $count = 6, $args = array() ) {
	if ( ! class_exists( 'AdNetwork\\Serving\\Slot' ) || ! AdNetwork\App::ready() || ! AdNetwork\Serving\Frontend::active() ) {
		return '';
	}
	return AdNetwork\Serving\Slot::forSource( (string) $key, (int) $count, (array) $args );
}

/**
 * Pick items from a content source without markup: the IDs, in the source's order, chosen at random and
 * weighted toward recent ones with the source's Content sources settings. Use it to feed your own
 * loop (a WP_Query with post__in, say). Empty if the source isn't registered or has nothing.
 *
 *   $ids = adn_source_pick( 'acme/recent-posts', 6 );
 *
 * @since 0.5.1
 * @param string               $key   Source key.
 * @param int                  $count How many items to pick.
 * @param array<string, mixed> $args  Args for the source, e.g. items to leave out.
 * @return list<int|string>
 */
function adn_source_pick( $key, $count = 6, $args = array() ) {
	// Unlike the spot functions this doesn't check adn_show_ads: it returns content, not ads, and
	// may run before the main query (in pre_get_posts).
	if ( ! class_exists( 'AdNetwork\\Sources\\Sources' ) || ! AdNetwork\App::ready() ) {
		return array();
	}
	$key = AdNetwork\Sources\Sources::sanitizeKey( (string) $key );
	if ( ! AdNetwork\Sources\Sources::exists( $key ) ) {
		return array();
	}
	return AdNetwork\Sources\Sources::pick( $key, (int) $count, AdNetwork\Sources\Sources::cleanArgs( $key, (array) $args ) );
}
