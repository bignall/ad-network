<?php
/**
 * Members and review: who may do what with ads, and what the review buttons do.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Tests\Unit;

use AdNetwork\Members;
use AdNetwork\Review;
use Brain\Monkey\Functions;

final class MembersTest extends TestCase {

	public function test_who_is_a_member(): void {
		$this->assertTrue( Members::rolesAdvertise( array( Members::ROLE ), array() ), 'The Advertiser role.' );
		$this->assertTrue( Members::rolesAdvertise( array( 'subscriber' ), array( 'subscriber' ) ), 'A role chosen in the settings.' );
		$this->assertTrue( Members::rolesAdvertise( array( 'author', 'subscriber' ), array( 'subscriber' ) ), 'Any of their roles.' );
		$this->assertFalse( Members::rolesAdvertise( array( 'subscriber' ), array() ) );
		$this->assertFalse( Members::rolesAdvertise( array( 'author' ), array( 'contributor' ) ) );
	}

	public function test_reviewers_get_every_ad_capability(): void {
		$caps = Members::capsFor( array( 'edit_others_posts' => true ), false );
		$this->assertSame( Members::ALL_CAPS, array_keys( $caps ) );
		$this->assertTrue( $caps[ Members::REVIEW ] );
		$this->assertSame( $caps, Members::capsFor( array( 'edit_others_posts' => true ), true ), 'A reviewer who is also a member is a reviewer.' );
	}

	public function test_members_edit_their_own_ads_but_cannot_publish_or_edit_running_ones(): void {
		$caps = Members::capsFor( array( 'read' => true ), true );
		$this->assertSame( array( 'edit_adn_ads', 'delete_adn_ads', 'upload_files' ), array_keys( $caps ) );
		foreach ( array( 'publish_adn_ads', 'edit_published_adn_ads', 'edit_others_adn_ads', 'delete_others_adn_ads' ) as $cap ) {
			$this->assertArrayNotHasKey( $cap, $caps );
		}
	}

	public function test_everyone_else_gets_nothing(): void {
		$this->assertSame( array(), Members::capsFor( array( 'edit_posts' => true, 'publish_posts' => true ), false ), 'Authors no longer manage ads.' );
		$this->assertSame( array(), Members::capsFor( array(), false ) );
	}

	/**
	 * What the review buttons do to the status being saved.
	 *
	 * @param array<string, mixed> $post   $_POST.
	 * @param bool                 $copy   Whether the ad is an edit copy.
	 * @param bool                 $review Whether the user is a reviewer.
	 */
	private function decide( string $status, array $post, bool $copy = false, bool $review = true ): string {
		$_POST = $post + array( 'adn_ad_nonce' => 'n' );
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'sanitize_key' )->alias( static fn ( $k ) => strtolower( (string) $k ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'current_user_can' )->justReturn( $review );
		Functions\when( 'get_post_meta' )->justReturn( $copy ? 7 : '' );
		Functions\when( 'get_post_type' )->justReturn( 'adn_ad' );
		$data = Review::decide( array( 'post_type' => 'adn_ad', 'post_status' => $status ), array( 'ID' => 9 ) );
		$_POST = array();
		return (string) $data['post_status'];
	}

	public function test_approve_publishes_and_request_changes_sends_back(): void {
		$this->assertSame( 'publish', $this->decide( 'pending', array( 'adn_review' => 'approve' ) ) );
		$this->assertSame( 'draft', $this->decide( 'pending', array( 'adn_review' => 'changes' ) ) );
		$this->assertSame( 'pending', $this->decide( 'pending', array() ), 'No button: the status is left alone.' );
		$this->assertSame( 'pending', $this->decide( 'pending', array( 'adn_review' => 'approve' ), false, false ), 'Only reviewers.' );
		$this->assertSame( 'pending', $this->decide( 'pending', array( 'adn_review' => 'junk' ) ) );
	}

	public function test_an_edit_copy_never_runs_on_its_own(): void {
		$this->assertSame( 'pending', $this->decide( 'pending', array( 'adn_review' => 'approve' ), true ), 'Approving a copy applies it instead.' );
		$this->assertSame( 'pending', $this->decide( 'publish', array(), true ), 'Publishing a copy is approving it.' );
		$this->assertSame( 'pending', $this->decide( 'future', array(), true ) );
		$this->assertSame( 'draft', $this->decide( 'pending', array( 'adn_review' => 'changes' ), true ) );
	}

	public function test_edit_copies_carry_every_content_field(): void {
		foreach ( array( '_adn_sizes', '_adn_url', '_adn_link_id', '_adn_rating', '_adn_targeting', '_adn_schedule', '_adn_caps' ) as $key ) {
			$this->assertContains( $key, Review::CONTENT_META );
		}
		foreach ( array( Review::META, Review::EDIT_OF, Review::EDIT_COPY, '_adn_import_uid', '_adn_connection' ) as $key ) {
			$this->assertNotContains( $key, Review::CONTENT_META, 'Bookkeeping stays with its own ad.' );
		}
	}
}
