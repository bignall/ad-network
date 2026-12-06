<?php
/**
 * Partner sites in this site's exchange: one row per site a member added.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Exchange;

use AdNetwork\Vendor\Bignall\WPFoundation\Database\Table;

final class SitesTable extends Table {

	public function name(): string {
		return 'adn_exchange_sites';
	}

	public function columns(): string {
		return "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
user_id bigint(20) unsigned NOT NULL,
name varchar(100) NOT NULL DEFAULT '',
url varchar(255) NOT NULL DEFAULT '',
host varchar(190) NOT NULL DEFAULT '',
key_hash char(64) NOT NULL DEFAULT '',
owed bigint(20) NOT NULL DEFAULT 0,
owed_views bigint(20) NOT NULL DEFAULT 0,
owed_clicks bigint(20) NOT NULL DEFAULT 0,
joined_at datetime DEFAULT NULL,
seen_at datetime DEFAULT NULL,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY user_id (user_id),
KEY host (host)";
	}
}
