<?php
/**
 * The credit ledger: one row per credit added or taken, never changed afterwards.
 *
 * Each row keeps the member's balance after it, so a balance is the newest row's, and the history
 * reads like a bank statement.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Credits;

use AdNetwork\Vendor\Bignall\WPFoundation\Database\Table;

final class LedgerTable extends Table {

	public function name(): string {
		return 'adn_ledger';
	}

	public function columns(): string {
		return "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
user_id bigint(20) unsigned NOT NULL,
amount bigint(20) NOT NULL,
balance bigint(20) NOT NULL,
kind varchar(32) NOT NULL DEFAULT '',
ref_id bigint(20) unsigned NOT NULL DEFAULT 0,
note varchar(255) NOT NULL DEFAULT '',
by_user bigint(20) unsigned NOT NULL DEFAULT 0,
created_at datetime NOT NULL,
PRIMARY KEY  (id),
KEY user_id (user_id,id),
KEY kind (kind),
KEY created_at (created_at)";
	}
}
