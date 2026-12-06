<?php
/**
 * Targeting: cleaning, and whether an ad may show on a page.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Rest;
use AdNetwork\Targeting;

final class TargetingTest extends TestCase {

	private static function targeting( array $include = array(), array $exclude = array(), string $device = '', bool $missing = false ): array {
		return Targeting::clean( array( 'include' => $include, 'exclude' => $exclude, 'device' => $device, 'missing' => $missing ) );
	}

	/** A single post (42) in category 12, whose parent is 3. */
	private const POST = array( 'kinds' => array( 'type:post' ), 'terms' => array( 12, 3 ), 'post' => 42 );
	private const PAGE = array( 'kinds' => array( 'type:page' ), 'terms' => array(), 'post' => 7 );
	private const HOME = array( 'kinds' => array( 'front', 'blog' ), 'terms' => array(), 'post' => 0 );
	private const FOOD = array( 'kinds' => array( 'archive' ), 'terms' => array( 3 ), 'post' => 0 );

	public function test_targeting_is_cleaned(): void {
		$this->assertSame(
			array(
				'include' => array( 'kinds' => array( 'front', 'type:post' ), 'terms' => array( 3, 12 ), 'posts' => array( 42 ) ),
				'exclude' => array( 'kinds' => array(), 'terms' => array(), 'posts' => array() ),
				'device'  => 'mobile',
				'missing' => false,
			),
			Targeting::clean(
				array(
					'include' => array( 'kinds' => array( 'front', 'type:post', 'front', 'type:Bad Type', 'everywhere', 7 ), 'terms' => array( '3', 12, 0, -1, 'x', 3 ), 'posts' => array( '42' ) ),
					'exclude' => 'junk',
					'device'  => 'mobile',
					'missing' => true, // Dropped: the ad has its own "only show on" list now.
				)
			)
		);
		$this->assertSame( '', Targeting::clean( array( 'device' => 'tablet' ) )['device'] );
		$this->assertTrue( Targeting::isEmpty( Targeting::clean( array() ) ) );
		$this->assertFalse( Targeting::isEmpty( self::targeting( array(), array(), '', true ) ) );
	}

	public function test_no_targeting_shows_everywhere(): void {
		foreach ( array( self::POST, self::PAGE, self::HOME, self::FOOD ) as $page ) {
			$this->assertTrue( Targeting::matches( self::targeting(), $page, 'desktop' ) );
		}
	}

	public function test_only_show_on_a_category_covers_its_children_and_archive(): void {
		$food = self::targeting( array( 'terms' => array( 3 ) ) );
		$this->assertTrue( Targeting::matches( $food, self::POST, '' ), 'A post in a child category.' );
		$this->assertTrue( Targeting::matches( $food, self::FOOD, '' ), 'The category archive.' );
		$this->assertFalse( Targeting::matches( $food, self::PAGE, '' ) );
		$this->assertFalse( Targeting::matches( $food, self::HOME, '' ) );
	}

	public function test_only_show_on_matches_any_item(): void {
		$t = self::targeting( array( 'kinds' => array( 'front' ), 'posts' => array( 7 ) ) );
		$this->assertTrue( Targeting::matches( $t, self::HOME, '' ) );
		$this->assertTrue( Targeting::matches( $t, self::PAGE, '' ) );
		$this->assertFalse( Targeting::matches( $t, self::POST, '' ) );
	}

	public function test_never_show_on_wins(): void {
		$t = self::targeting( array( 'kinds' => array( 'type:post', 'type:page' ) ), array( 'posts' => array( 7 ), 'terms' => array( 12 ) ) );
		$this->assertFalse( Targeting::matches( $t, self::PAGE, '' ), 'Page 7 is excluded.' );
		$this->assertFalse( Targeting::matches( $t, self::POST, '' ), 'Category 12 is excluded.' );
		$this->assertTrue( Targeting::matches( $t, array( 'kinds' => array( 'type:page' ), 'terms' => array(), 'post' => 8 ), '' ) );
		$this->assertTrue( Targeting::matches( self::targeting( array(), array( 'kinds' => array( 'search' ) ) ), self::HOME, '' ), 'Only exclusions: everywhere else.' );
	}

	public function test_device(): void {
		$phones = self::targeting( array(), array(), 'mobile' );
		$this->assertTrue( Targeting::matches( $phones, self::HOME, 'mobile' ) );
		$this->assertFalse( Targeting::matches( $phones, self::HOME, 'desktop' ) );
		$this->assertTrue( Targeting::matches( $phones, self::HOME, '' ), 'An unknown device is let through.' );
	}

	public function test_missing_shows_nowhere(): void {
		$this->assertFalse( Targeting::matches( self::targeting( array(), array(), '', true ), self::HOME, 'desktop' ) );
	}

	public function test_context_from_a_request_is_cleaned(): void {
		$this->assertSame(
			array( 'kinds' => array( 'type:post', 'archive' ), 'terms' => array( 12, 3 ), 'post' => 42 ),
			Targeting::cleanContext( array( 'kinds' => array( 'type:post', 'archive', '<b>' ), 'terms' => array( 12, '3', 'x' ), 'post' => '42' ) )
		);
		$this->assertSame( array( 'kinds' => array(), 'terms' => array(), 'post' => 0 ), Targeting::cleanContext( 'junk' ) );
	}

	public function test_serving_leaves_out_ads_not_targeted_here(): void {
		$ads = array(
			array( 'id' => 1, 'targeting' => self::targeting() ),
			array( 'id' => 2, 'targeting' => self::targeting( array( 'terms' => array( 3 ) ) ) ),
			array( 'id' => 3, 'targeting' => self::targeting( array( 'kinds' => array( 'front' ) ) ) ),
			array( 'id' => 4, 'targeting' => self::targeting( array(), array(), 'mobile' ) ),
			array( 'id' => 5 ), // Cached before targeting existed.
		);
		$this->assertSame( array( 1, 2, 5 ), array_column( Rest::targeted( $ads, self::POST, 'desktop' ), 'id' ) );
		$this->assertSame( array( 1, 3, 4, 5 ), array_column( Rest::targeted( $ads, self::HOME, 'mobile' ), 'id' ) );
	}
}
