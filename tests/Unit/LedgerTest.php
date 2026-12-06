<?php
/**
 * The credit ledger's rules, and how credits are named.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Credits\Credits;
use AdNetwork\Credits\Ledger;
use AdNetwork\Credits\LedgerTable;
use AdNetwork\Settings;
use Brain\Monkey\Functions;

final class LedgerTest extends TestCase {

	public function test_adding_and_taking(): void {
		$this->assertSame( 125, Ledger::next( 100, 25 ) );
		$this->assertSame( 70, Ledger::next( 100, -30 ) );
		$this->assertSame( 0, Ledger::next( 30, -30 ), 'Down to zero is fine.' );
	}

	public function test_a_balance_never_goes_below_zero_unless_allowed(): void {
		$this->assertNull( Ledger::next( 20, -50 ) );
		$this->assertNull( Ledger::next( 0, -1 ) );
		$this->assertSame( -30, Ledger::next( 20, -50, true ), 'Allowed by hand.' );
	}

	public function test_a_negative_balance_can_always_be_topped_up(): void {
		$this->assertSame( -10, Ledger::next( -30, 20 ) );
		$this->assertNull( Ledger::next( -30, -1 ), 'But not taken further down.' );
	}

	public function test_kind_labels(): void {
		Functions\when( 'apply_filters' )->returnArg( 2 );
		$this->assertSame( 'Changed by hand', Ledger::kindLabel( Ledger::ADJUST ) );
		$this->assertSame( 'someone_elses', Ledger::kindLabel( 'someone_elses' ), 'Unknown kinds show as they are.' );
	}

	public function test_table_shape(): void {
		$table = new LedgerTable();
		$this->assertSame( 'adn_ledger', $table->name() );
		$this->assertStringContainsString( 'PRIMARY KEY  (id)', $table->columns(), 'dbDelta needs two spaces.' );
		$this->assertStringContainsString( 'KEY user_id (user_id,id)', $table->columns() );
		$this->assertMatchesRegularExpression( '/^amount bigint\(20\) NOT NULL,$/m', $table->columns(), 'Amounts are signed.' );
	}

	/**
	 * @param array<string, string> $names Settings.
	 */
	private function names( array $names ): void {
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'get_option' )->alias( static fn ( $name, $default = false ) => Settings::OPTION === $name ? $names : $default );
		Settings::flush();
		Functions\when( 'number_format_i18n' )->alias( static fn ( $n ) => number_format( (float) $n ) );
	}

	protected function tearDown(): void {
		( new \ReflectionProperty( Settings::class, 'store' ) )->setValue( null, null ); // Forget these settings.
		parent::tearDown();
	}

	public function test_default_names(): void {
		$this->names( array() );
		$this->assertSame( '1 credit', Credits::format( 1 ) );
		$this->assertSame( '1,250 credits', Credits::format( 1250 ) );
		$this->assertSame( '0 credits', Credits::format( 0 ) );
		$this->assertSame( '-1 credit', Credits::format( -1 ) );
		$this->assertSame( 'Credits', Credits::title() );
	}

	public function test_renamed(): void {
		$this->names( array( 'credit_name' => 'coins', 'credit_name_one' => 'coin' ) );
		$this->assertSame( '3 coins', Credits::format( 3 ) );
		$this->assertSame( '1 coin', Credits::format( 1 ) );
		$this->assertSame( 'Coins', Credits::title() );
	}

	public function test_signed_changes(): void {
		$this->names( array() );
		$this->assertSame( '+25', Credits::signed( 25 ) );
		$this->assertSame( '−1,000', Credits::signed( -1000 ) );
	}
}
