<?php
/**
 * Removes leftovers WP Foundation doesn't track, on uninstall (when the site owner opted in).
 * Ads, the settings option and the events table are handled by WP Foundation itself.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tasks;

use AdNetwork\Ads;
use AdNetwork\Tracking\Rollup;
use AdNetwork\Vendor\Bignall\WPFoundation\Plugin;
use AdNetwork\Vendor\Bignall\WPFoundation\Tasks\AbstractTask;

final class CleanupTask extends AbstractTask {

	public function upgrade( Plugin $plugin, string $from, string $to ): void {
		// A changed plugin can change which ads are servable; start from a fresh cache.
		Ads::flushCache();
	}

	public function uninstall( Plugin $plugin ): void {
		Ads::flushCache();
		delete_option( Rollup::FROM_OPTION );
		delete_post_meta_by_key( '_adn_hide_ads' );
		delete_option( \AdNetwork\Sharing\Sync::channel()->keysOption() );
		delete_transient( 'adn_servable' ); // Before 0.13.0.
		delete_option( \AdNetwork\Sharing\Connections::STATUS_OPTION );
		delete_post_meta_by_key( \AdNetwork\Sharing\Importer::META_HASH );
		delete_post_meta_by_key( \AdNetwork\Sharing\Importer::META_CONNECTION );
		delete_post_meta_by_key( \AdNetwork\Sharing\Importer::META_IMAGE );
		// Credits' own data belongs to the Ad Network Credits add-on; only what Ad Network kept for it goes.
		delete_option( \AdNetwork\CreditsMoved::CARRYOVER );
		delete_option( \AdNetwork\CreditsMoved::NOTICE );
	}
}
