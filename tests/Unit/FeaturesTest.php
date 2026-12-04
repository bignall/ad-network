<?php
/**
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Features;
use Brain\Monkey\Filters;

final class FeaturesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Features::reset();
	}

	protected function tearDown(): void {
		Features::reset();
		parent::tearDown();
	}

	public function test_everything_optional_is_off_by_default(): void {
		foreach ( array( Features::TRACKING, Features::STATS, Features::TODO, Features::LINK_CLOAKER ) as $feature ) {
			$this->assertFalse( Features::on( $feature ), $feature );
		}
	}

	public function test_filter_turns_features_on(): void {
		Filters\expectApplied( 'adn_features' )->once()->andReturn( array( 'tracking', ' Link_Cloaker ' ) );
		$this->assertTrue( Features::on( Features::TRACKING ) );
		$this->assertTrue( Features::on( Features::LINK_CLOAKER ) );
		$this->assertFalse( Features::on( Features::TODO ) );
	}

	public function test_stats_need_tracking(): void {
		Filters\expectApplied( 'adn_features' )->once()->andReturn( array( 'stats' ) );
		$this->assertFalse( Features::on( Features::STATS ) );
	}
}
