<?php
/**
 * Ad Network's sharing, built on WP Site Sync: one channel ("adn") and the objects that use it.
 *
 * The names are the ones Ad Network has always used: the options adn_share_keys, adn_share and
 * adn_share_status, the cron hook adn_sync_connections, keys starting adn_, the X-ADN-Key header,
 * the feed /wp-json/adn/v1/feed and the adn_share_allow_local filter.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sharing;

use AdNetwork\Vendor\Bignall\WPSiteSync\Channel;
use AdNetwork\Vendor\Bignall\WPSiteSync\Client;
use AdNetwork\Vendor\Bignall\WPSiteSync\Connections as SiteConnections;
use AdNetwork\Vendor\Bignall\WPSiteSync\Http;
use AdNetwork\Vendor\Bignall\WPSiteSync\Keys;

final class Sync {

	private static ?Channel $channel = null;

	private static ?Keys $keys = null;

	private static ?Http $http = null;

	private static ?Client $client = null;

	private static ?SiteConnections $connections = null;

	public static function channel(): Channel {
		return self::$channel ??= new Channel( 'adn', 'adn/v1', '/feed', 'adn_quarter_hour', 15 * MINUTE_IN_SECONDS );
	}

	public static function keys(): Keys {
		return self::$keys ??= new Keys( self::channel() );
	}

	/** Requests to other sites (private networks only on local and development sites). */
	public static function http(): Http {
		return self::$http ??= new Http( self::channel() );
	}

	public static function client(): Client {
		return self::$client ??= new Client(
			self::channel(),
			self::http(),
			array( Importer::class, 'parse' ),
			array(
				'key'     => __( 'The other site didn\'t accept the key. Check it under Ads → Share & import on that site.', 'ad-network' ),
				'missing' => __( 'The other site doesn\'t share ads. It needs Ad Network 0.11.0 or later.', 'ad-network' ),
			)
		);
	}

	public static function connections(): SiteConnections {
		return self::$connections ??= new SiteConnections( self::channel(), new AdsReceiver(), self::client() );
	}
}
