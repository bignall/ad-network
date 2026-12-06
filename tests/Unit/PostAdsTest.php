<?php
/**
 * The per-post Ads setting.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\PostAds;

final class PostAdsTest extends TestCase {

	public function test_values_are_cleaned(): void {
		$this->assertSame( PostAds::MANUAL, PostAds::clean( 'manual' ) );
		$this->assertSame( PostAds::NONE, PostAds::clean( 'none' ) );
		$this->assertSame( PostAds::ALL, PostAds::clean( 'NONE' ) );
		$this->assertSame( PostAds::ALL, PostAds::clean( array( 'none' ) ) );
		$this->assertSame( PostAds::ALL, PostAds::clean( null ) );
	}

	public function test_what_each_setting_allows(): void {
		$this->assertTrue( PostAds::allowsAutomatic( PostAds::ALL ) );
		$this->assertTrue( PostAds::allowsAny( PostAds::ALL ) );
		$this->assertFalse( PostAds::allowsAutomatic( PostAds::MANUAL ) );
		$this->assertTrue( PostAds::allowsAny( PostAds::MANUAL ) );
		$this->assertFalse( PostAds::allowsAutomatic( PostAds::NONE ) );
		$this->assertFalse( PostAds::allowsAny( PostAds::NONE ) );
	}
}
