<?php
/**
 * Members: people with an account on this site who run their own ads.
 *
 * A member is a user with the Advertiser role (made by the plugin), or with a role chosen under
 * Ads → Settings → Members. Members get a simplified wp-admin: the Ads menu lists only their own
 * ads, the Media Library only their own uploads, and the ad editor leaves out what only the site
 * decides (the star rating and cloaked links). Their ads can't run until a reviewer approves them
 * (see Review).
 *
 * Reviewers are users who can edit others' posts (editors and administrators). They see and edit
 * every ad, as before.
 *
 * Ads have their own capabilities (edit_adn_ads, publish_adn_ads, ...), given at run time here
 * rather than stored on roles, so nothing has to be added to or removed from roles:
 *
 *   - reviewers: all of them;
 *   - members: edit and delete their own ads that aren't running. They can't publish, so WordPress
 *     offers them "Submit for Review" instead of "Publish", and they can't edit a running ad
 *     directly: Review gives them a copy to edit instead.
 *
 * The capability checks are pure logic, so they're unit-tested directly.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

final class Members {

	/** The Advertiser role. */
	public const ROLE = 'adn_advertiser';

	/** The ad post type's capability type: edit_adn_ad, edit_adn_ads, publish_adn_ads, ... */
	public const CAP_TYPE = array( 'adn_ad', 'adn_ads' );

	/** Approving and publishing ads. */
	public const REVIEW = 'publish_adn_ads';

	/** Every primitive capability of the ad post type. */
	public const ALL_CAPS = array(
		'edit_adn_ads',
		'edit_others_adn_ads',
		'edit_private_adn_ads',
		'edit_published_adn_ads',
		'publish_adn_ads',
		'read_private_adn_ads',
		'delete_adn_ads',
		'delete_others_adn_ads',
		'delete_private_adn_ads',
		'delete_published_adn_ads',
	);

	/** What a member may do: their own ads, while they aren't running, and upload images. */
	public const MEMBER_CAPS = array(
		'edit_adn_ads',
		'delete_adn_ads',
		'upload_files',
	);

	public static function init(): void {
		add_filter( 'user_has_cap', array( self::class, 'grant' ), 10, 4 );
		add_action( 'pre_get_posts', array( self::class, 'ownAdsOnly' ) );
		add_filter( 'ajax_query_attachments_args', array( self::class, 'ownMediaOnly' ) );
		add_filter( 'views_edit-' . Ads::POST_TYPE, array( self::class, 'listViews' ) );
	}

	/**
	 * Roles that can advertise as well as the Advertiser role.
	 *
	 * @return list<string>
	 */
	public static function extraRoles(): array {
		return array_values( array_filter( array_map( 'strval', (array) Settings::get( 'advertiser_roles' ) ) ) );
	}

	/**
	 * Whether a user's roles make them a member.
	 *
	 * @param list<string> $roles The user's roles.
	 * @param list<string> $extra Other roles that can advertise.
	 */
	public static function rolesAdvertise( array $roles, array $extra ): bool {
		return in_array( self::ROLE, $roles, true ) || (bool) array_intersect( $roles, $extra );
	}

	/**
	 * Capabilities to add for a user, from what their roles already give them.
	 *
	 * @param array<string, bool> $have  The user's capabilities so far.
	 * @param bool                $member Whether they're a member.
	 * @return array<string, bool>
	 */
	public static function capsFor( array $have, bool $member ): array {
		if ( ! empty( $have['edit_others_posts'] ) ) {
			return array_fill_keys( self::ALL_CAPS, true );
		}
		return $member ? array_fill_keys( self::MEMBER_CAPS, true ) : array();
	}

	/**
	 * Give the ad capabilities at run time.
	 *
	 * @internal Hooked to `user_has_cap`.
	 *
	 * @param array<string, bool> $allcaps The user's capabilities.
	 * @param array<int, string>  $caps    Capabilities being checked.
	 * @param array<int, mixed>   $args    The check's arguments.
	 * @param \WP_User            $user    The user.
	 * @return array<string, bool>
	 */
	public static function grant( array $allcaps, array $caps, array $args, $user ): array {
		if ( ! $user instanceof \WP_User || ! $user->exists() ) {
			return $allcaps;
		}
		$member = self::rolesAdvertise( (array) $user->roles, self::extraRoles() );
		return array_merge( $allcaps, self::capsFor( $allcaps, $member ) );
	}

	/**
	 * Whether a user is a reviewer: they see and approve every ad.
	 *
	 * @param int $user_id User ID; 0 for the current user.
	 */
	public static function isReviewer( int $user_id = 0 ): bool {
		return $user_id ? user_can( $user_id, self::REVIEW ) : current_user_can( self::REVIEW );
	}

	/**
	 * Whether a user is a member who isn't also a reviewer.
	 *
	 * @param int $user_id User ID; 0 for the current user.
	 */
	public static function isMember( int $user_id = 0 ): bool {
		$user = $user_id ? get_userdata( $user_id ) : wp_get_current_user();
		if ( ! $user instanceof \WP_User || ! $user->exists() || self::isReviewer( (int) $user->ID ) ) {
			return false;
		}
		return self::rolesAdvertise( (array) $user->roles, self::extraRoles() );
	}

	/**
	 * Every member's user ID (reviewers aren't members).
	 *
	 * @return list<int>
	 */
	public static function userIds(): array {
		$ids = get_users(
			array(
				'role__in' => array_merge( array( self::ROLE ), self::extraRoles() ),
				'fields'   => 'ID',
			)
		);
		return array_values( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => ! self::isReviewer( $id ) ) );
	}

	/**
	 * Members' Ads list shows only their own ads.
	 *
	 * @internal Hooked to `pre_get_posts`.
	 */
	public static function ownAdsOnly( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || Ads::POST_TYPE !== $query->get( 'post_type' ) || ! self::isMember() ) {
			return;
		}
		$query->set( 'author', get_current_user_id() );
	}

	/**
	 * Members' Media Library shows only their own uploads.
	 *
	 * @internal Hooked to `ajax_query_attachments_args`.
	 *
	 * @param array<string, mixed> $args Query.
	 * @return array<string, mixed>
	 */
	public static function ownMediaOnly( array $args ): array {
		if ( self::isMember() && ! current_user_can( 'edit_others_posts' ) ) {
			$args['author'] = get_current_user_id();
		}
		return $args;
	}

	/**
	 * Members don't see the counts of everyone's ads above their list.
	 *
	 * @internal Hooked to `views_edit-adn_ad`.
	 *
	 * @param array<string, string> $views Views.
	 * @return array<string, string>
	 */
	public static function listViews( array $views ): array {
		return self::isMember() ? array() : $views;
	}

	/**
	 * Roles that could be chosen to advertise: all but those that already review.
	 *
	 * @return array<string, string> Role => name.
	 */
	public static function roleChoices(): array {
		$out = array();
		foreach ( wp_roles()->roles as $role => $info ) {
			$caps = (array) ( $info['capabilities'] ?? array() );
			if ( self::ROLE === $role || ! empty( $caps['edit_others_posts'] ) ) {
				continue;
			}
			$out[ $role ] = translate_user_role( (string) $info['name'] );
		}
		return $out;
	}
}
