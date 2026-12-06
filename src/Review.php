<?php
/**
 * The review queue: members' ads run only once a reviewer approves them.
 *
 * - A member can't publish, so WordPress gives them **Submit for Review**, which makes the ad
 *   Pending. Reviewers get an email, and a count on the Ads menu.
 * - On a pending ad, reviewers have a **Review** box: **Approve** publishes it; **Request changes**
 *   sends it back to the member as a draft with a note, by email and in the editor.
 * - Members can't edit a running ad. Opening one gives them an **edit copy**: a draft holding the
 *   ad's content, which they change and submit like a new ad. The running ad keeps running as it
 *   is meanwhile. Approving the copy puts its content into the running ad and deletes the copy.
 *
 * Meta:
 *   _adn_review    on an ad sent back: { note, by, at }
 *   _adn_edit_of   on an edit copy: the running ad it changes
 *   _adn_edit_copy on a running ad: its edit copy
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork;

final class Review {

	public const META      = '_adn_review';
	public const EDIT_OF   = '_adn_edit_of';
	public const EDIT_COPY = '_adn_edit_copy';

	/** An ad's content: what an edit copy carries, and what approving it puts back. */
	public const CONTENT_META = array(
		'_adn_sizes',
		'_adn_url',
		'_adn_link_id',
		'_adn_rating',
		'_adn_targeting',
		'_adn_schedule',
		'_adn_caps',
		// The single size from before 0.13.0, if an old ad still has it.
		'_adn_size',
		'_adn_type',
		'_adn_image_id',
		'_adn_alt',
		'_adn_html',
		'_adn_third_party',
	);

	/** The Review box's buttons and note. */
	private const ACTION  = 'adn_review';
	private const NOTE    = 'adn_review_note';
	private const APPROVE = 'approve';
	private const CHANGES = 'changes';

	/** The copy approved in this request, applied once saving is done. */
	private static int $approvedCopy = 0;

	public static function init(): void {
		add_action( 'load-post.php', array( self::class, 'openCopy' ) );
		add_filter( 'wp_insert_post_data', array( self::class, 'decide' ), 20, 2 );
		add_action( 'save_post_' . Ads::POST_TYPE, array( self::class, 'afterSave' ), 20, 2 );
		add_filter( 'redirect_post_location', array( self::class, 'afterRedirect' ), 10, 2 );
		add_action( 'transition_post_status', array( self::class, 'onTransition' ), 10, 3 );
		add_action( 'before_delete_post', array( self::class, 'forget' ) );
		add_action( 'wp_trash_post', array( self::class, 'forget' ) );
		add_action( 'add_meta_boxes_' . Ads::POST_TYPE, array( self::class, 'metaBox' ) );
		add_filter( 'display_post_states', array( self::class, 'states' ), 20, 2 ); // After the Ads list's own.
		add_filter( 'post_row_actions', array( self::class, 'rowActions' ), 10, 2 );
		add_action( 'admin_menu', array( self::class, 'menuCount' ), 99 );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
	}

	// ----- Edit copies --------------------------------------------------------------------------

	/** The running ad an edit copy changes, or 0. */
	public static function editOf( int $ad_id ): int {
		$of = (int) get_post_meta( $ad_id, self::EDIT_OF, true );
		return $of && Ads::POST_TYPE === get_post_type( $of ) ? $of : 0;
	}

	/** A running ad's edit copy, or 0. */
	public static function copyOf( int $ad_id ): int {
		$copy = (int) get_post_meta( $ad_id, self::EDIT_COPY, true );
		return $copy && self::editOf( $copy ) === $ad_id ? $copy : 0;
	}

	/**
	 * A member opening their running ad goes to its edit copy, made if need be.
	 *
	 * @internal Hooked to `load-post.php`.
	 */
	public static function openCopy(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Opening the edit screen.
		$id     = absint( $_GET['post'] ?? 0 );
		$action = sanitize_key( (string) ( $_GET['action'] ?? '' ) );
		// phpcs:enable
		if ( 'edit' !== $action || ! $id || Ads::POST_TYPE !== get_post_type( $id ) || ! Members::isMember() ) {
			return;
		}
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'future' ), true ) || (int) $post->post_author !== get_current_user_id() ) {
			return;
		}
		$copy = self::copyOf( $id );
		if ( ! $copy ) {
			$copy = self::makeCopy( $post );
		}
		if ( $copy ) {
			wp_safe_redirect( (string) get_edit_post_link( $copy, 'raw' ) );
			exit;
		}
	}

	/** Make a running ad's edit copy: a draft with its title, content and categories. */
	public static function makeCopy( \WP_Post $ad ): int {
		$copy = wp_insert_post(
			array(
				'post_type'   => Ads::POST_TYPE,
				'post_status' => 'draft',
				'post_author' => (int) $ad->post_author,
				'post_title'  => $ad->post_title,
			),
			true
		);
		if ( is_wp_error( $copy ) || ! $copy ) {
			return 0;
		}
		self::copyContent( $ad->ID, (int) $copy );
		update_post_meta( (int) $copy, self::EDIT_OF, $ad->ID );
		update_post_meta( $ad->ID, self::EDIT_COPY, (int) $copy );
		return (int) $copy;
	}

	/** Copy an ad's content and categories onto another ad. */
	public static function copyContent( int $from, int $to ): void {
		foreach ( self::CONTENT_META as $key ) {
			if ( metadata_exists( 'post', $from, $key ) ) {
				// update_post_meta() unslashes, which would eat backslashes in HTML.
				update_post_meta( $to, $key, wp_slash( get_post_meta( $from, $key, true ) ) );
			} else {
				delete_post_meta( $to, $key );
			}
		}
		$terms = wp_get_object_terms( $from, Ads::TAXONOMY, array( 'fields' => 'ids' ) );
		wp_set_object_terms( $to, is_array( $terms ) ? array_map( 'intval', $terms ) : array(), Ads::TAXONOMY );
	}

	/**
	 * Put an approved edit copy into its running ad, and delete the copy.
	 *
	 * @return int The running ad, or 0 if the copy isn't one.
	 */
	public static function applyCopy( int $copy ): int {
		$ad = self::editOf( $copy );
		if ( ! $ad ) {
			return 0;
		}
		self::copyContent( $copy, $ad );
		wp_update_post(
			array(
				'ID'         => $ad,
				'post_title' => get_the_title( $copy ),
			)
		);
		delete_post_meta( $ad, self::EDIT_COPY );
		delete_post_meta( $ad, self::META );
		wp_delete_post( $copy, true );
		Ads::flushCache();
		return $ad;
	}

	/**
	 * Deleting a copy, or the ad it changes, forgets the link between them.
	 *
	 * @internal Hooked to `before_delete_post` and `wp_trash_post`.
	 */
	public static function forget( int $post_id ): void {
		if ( Ads::POST_TYPE !== get_post_type( $post_id ) ) {
			return;
		}
		$of = (int) get_post_meta( $post_id, self::EDIT_OF, true );
		if ( $of && (int) get_post_meta( $of, self::EDIT_COPY, true ) === $post_id ) {
			delete_post_meta( $of, self::EDIT_COPY );
		}
		$copy = (int) get_post_meta( $post_id, self::EDIT_COPY, true );
		if ( $copy ) {
			delete_post_meta( $copy, self::EDIT_OF );
		}
	}

	// ----- Approving and sending back -------------------------------------------------------------

	/**
	 * The Review box's button pressed in this request, if a reviewer pressed one: 'approve',
	 * 'changes' or ''.
	 */
	private static function action(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The ad editor's nonce is checked below.
		if ( ! isset( $_POST[ self::ACTION ], $_POST['adn_ad_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['adn_ad_nonce'] ) ), 'adn_save_ad' ) || ! Members::isReviewer() ) {
			return '';
		}
		$action = sanitize_key( wp_unslash( $_POST[ self::ACTION ] ) );
		// phpcs:enable
		return in_array( $action, array( self::APPROVE, self::CHANGES ), true ) ? $action : '';
	}

	/**
	 * The status the Review box's buttons give the ad.
	 *
	 * @internal Hooked to `wp_insert_post_data`.
	 *
	 * @param array<string, mixed> $data    Post data to save.
	 * @param array<string, mixed> $postarr Submitted post.
	 * @return array<string, mixed>
	 */
	public static function decide( array $data, array $postarr ): array {
		if ( Ads::POST_TYPE !== ( $data['post_type'] ?? '' ) || empty( $postarr['ID'] ) ) {
			return $data;
		}
		$action = self::action();
		$copy   = self::editOf( (int) $postarr['ID'] ) > 0;
		if ( self::CHANGES === $action ) {
			$data['post_status'] = 'draft';
		} elseif ( self::APPROVE === $action && ! $copy ) {
			$data['post_status'] = 'publish';
		} elseif ( $copy && in_array( $data['post_status'] ?? '', array( 'publish', 'future' ), true ) ) {
			// An edit copy never runs as an ad of its own. Publishing it is approving it.
			$data['post_status'] = 'pending';
			if ( Members::isReviewer() ) {
				self::$approvedCopy = (int) $postarr['ID'];
			}
		}
		return $data;
	}

	/**
	 * After the ad is saved: keep the note of a send-back, or mark an approved copy to apply.
	 *
	 * @internal Hooked to `save_post_adn_ad`, after the ad editor saved the form.
	 */
	public static function afterSave( int $post_id, \WP_Post $post ): void {
		$action = self::action();
		if ( self::CHANGES === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in action().
			$note = sanitize_textarea_field( wp_unslash( (string) ( $_POST[ self::NOTE ] ?? '' ) ) );
			update_post_meta(
				$post_id,
				self::META,
				array(
					'note' => $note,
					'by'   => get_current_user_id(),
					'at'   => time(),
				)
			);
			self::mailAuthor( $post, 'changes', $note );
		} elseif ( self::APPROVE === $action && self::editOf( $post_id ) ) {
			// Applied once WordPress has finished saving the copy (see afterRedirect()).
			self::$approvedCopy = $post_id;
		}
	}

	/**
	 * Apply an approved copy, and go to the running ad.
	 *
	 * @internal Hooked to `redirect_post_location`.
	 */
	public static function afterRedirect( string $location, int $post_id ): string {
		if ( ! self::$approvedCopy || self::$approvedCopy !== $post_id ) {
			return $location;
		}
		$copy               = get_post( $post_id );
		self::$approvedCopy = 0;
		$ad                 = self::applyCopy( $post_id );
		if ( ! $ad || ! $copy ) {
			return $location;
		}
		$running = get_post( $ad );
		if ( $running ) {
			self::mailAuthor( $running, 'edit_approved' );
		}
		return add_query_arg( 'adn_applied', 1, (string) get_edit_post_link( $ad, 'raw' ) );
	}

	/**
	 * Emails as ads move through review.
	 *
	 * @internal Hooked to `transition_post_status`.
	 */
	public static function onTransition( string $new, string $old, \WP_Post $post ): void {
		if ( Ads::POST_TYPE !== $post->post_type || $new === $old ) {
			return;
		}
		$by_member = Members::isMember( (int) $post->post_author ) || ( 'pending' === $new && Members::isMember() );
		if ( 'pending' === $new && $by_member ) {
			delete_post_meta( $post->ID, self::META ); // Sent again: the old note is answered.
			self::mailReviewers( $post );
		} elseif ( 'publish' === $new && 'pending' === $old && Members::isMember( (int) $post->post_author ) ) {
			delete_post_meta( $post->ID, self::META );
			self::mailAuthor( $post, 'approved' );
		}
	}

	// ----- Email ------------------------------------------------------------------------------------

	/** Where review emails go: the address in Ads → Settings → Members, or the site's. */
	public static function reviewEmail(): string {
		$email = (string) Settings::get( 'review_email' );
		return is_email( $email ) ? $email : (string) get_option( 'admin_email' );
	}

	private static function mailReviewers( \WP_Post $ad ): void {
		$author = get_userdata( (int) $ad->post_author );
		$name   = $author ? $author->display_name : __( 'A member', 'ad-network' );
		$edit   = self::editOf( $ad->ID );
		$link   = admin_url( 'post.php?post=' . $ad->ID . '&action=edit' );
		$site   = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		if ( $edit ) {
			/* translators: 1: site name, 2: ad name */
			$subject = sprintf( __( '[%1$s] Changes to an ad for review: %2$s', 'ad-network' ), $site, $ad->post_title );
			/* translators: 1: member's name, 2: ad name, 3: link */
			$body = sprintf( __( "%1\$s changed their ad \"%2\$s\". The ad keeps running as it was until you approve the changes.\n\nReview them: %3\$s", 'ad-network' ), $name, $ad->post_title, $link );
		} else {
			/* translators: 1: site name, 2: ad name */
			$subject = sprintf( __( '[%1$s] New ad for review: %2$s', 'ad-network' ), $site, $ad->post_title );
			/* translators: 1: member's name, 2: ad name, 3: link */
			$body = sprintf( __( "%1\$s submitted a new ad, \"%2\$s\". It won't run until you approve it.\n\nReview it: %3\$s", 'ad-network' ), $name, $ad->post_title, $link );
		}
		wp_mail( self::reviewEmail(), $subject, $body );
	}

	/**
	 * Tell a member what happened to their ad.
	 *
	 * @param string $what 'approved', 'edit_approved' or 'changes'.
	 * @param string $note The reviewer's note, for 'changes'.
	 */
	private static function mailAuthor( \WP_Post $ad, string $what, string $note = '' ): void {
		$author = get_userdata( (int) $ad->post_author );
		if ( ! $author || ! $author->user_email || (int) $author->ID === get_current_user_id() || ! Members::isMember( (int) $author->ID ) ) {
			return;
		}
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$link = admin_url( 'post.php?post=' . $ad->ID . '&action=edit' );
		switch ( $what ) {
			case 'changes':
				/* translators: 1: site name, 2: ad name */
				$subject = sprintf( __( '[%1$s] Changes requested to your ad: %2$s', 'ad-network' ), $site, $ad->post_title );
				/* translators: 1: ad name, 2: reviewer's note, 3: link */
				$body = sprintf( __( "Your ad \"%1\$s\" needs some changes before it can run:\n\n%2\$s\n\nMake the changes and submit it again: %3\$s", 'ad-network' ), $ad->post_title, '' !== $note ? $note : __( '(No note was left.)', 'ad-network' ), $link );
				if ( self::editOf( $ad->ID ) ) {
					$body .= "\n\n" . __( 'Your ad keeps running as it was meanwhile.', 'ad-network' );
				}
				break;
			case 'edit_approved':
				/* translators: 1: site name, 2: ad name */
				$subject = sprintf( __( '[%1$s] Your changes are live: %2$s', 'ad-network' ), $site, $ad->post_title );
				/* translators: %s: ad name */
				$body = sprintf( __( 'Your changes to "%s" were approved, and the ad now runs with them.', 'ad-network' ), $ad->post_title );
				break;
			default:
				/* translators: 1: site name, 2: ad name */
				$subject = sprintf( __( '[%1$s] Your ad was approved: %2$s', 'ad-network' ), $site, $ad->post_title );
				/* translators: %s: ad name */
				$body = sprintf( __( 'Your ad "%s" was approved and is now running.', 'ad-network' ), $ad->post_title );
		}
		wp_mail( $author->user_email, $subject, $body );
	}

	// ----- Screens ----------------------------------------------------------------------------------

	public static function metaBox( \WP_Post $post ): void {
		if ( 'auto-draft' === $post->post_status && ! Members::isMember() ) {
			return;
		}
		$show = Members::isMember() || 'pending' === $post->post_status || self::editOf( $post->ID ) || get_post_meta( $post->ID, self::META, true );
		if ( $show ) {
			add_meta_box( 'adn-review', __( 'Review', 'ad-network' ), array( self::class, 'renderBox' ), Ads::POST_TYPE, 'side', 'high' );
		}
	}

	public static function renderBox( \WP_Post $post ): void {
		$sent_back = get_post_meta( $post->ID, self::META, true );
		$edit_of   = self::editOf( $post->ID );
		if ( $edit_of ) {
			echo '<p class="adn-review__copy">' . wp_kses(
				sprintf(
					/* translators: %s: link to the running ad */
					__( 'These are changes to %s, which keeps running as it is until they\'re approved.', 'ad-network' ),
					Members::isReviewer() ? '<a href="' . esc_url( (string) get_edit_post_link( $edit_of ) ) . '">' . esc_html( get_the_title( $edit_of ) ) . '</a>' : '<strong>' . esc_html( get_the_title( $edit_of ) ) . '</strong>'
				),
				array(
					'a'      => array( 'href' => true ),
					'strong' => array(),
				)
			) . '</p>';
		}
		if ( is_array( $sent_back ) && 'draft' === $post->post_status ) {
			echo '<div class="adn-review__note"><p><strong>' . esc_html__( 'Changes requested', 'ad-network' ) . '</strong></p>';
			echo '<p>' . nl2br( esc_html( '' !== (string) ( $sent_back['note'] ?? '' ) ? (string) $sent_back['note'] : __( '(No note was left.)', 'ad-network' ) ) ) . '</p></div>';
		}

		if ( Members::isReviewer() && 'pending' === $post->post_status ) {
			$author = get_userdata( (int) $post->post_author );
			if ( $author ) {
				/* translators: %s: member's name */
				echo '<p>' . esc_html( sprintf( __( 'Submitted by %s.', 'ad-network' ), $author->display_name ) ) . '</p>';
			}
			?>
			<p>
				<label for="adn-review-note"><?php esc_html_e( 'Note to the member (for changes)', 'ad-network' ); ?></label>
				<textarea id="adn-review-note" name="<?php echo esc_attr( self::NOTE ); ?>" rows="3" class="widefat"></textarea>
			</p>
			<p class="adn-review__actions">
				<button type="submit" class="button button-primary" name="<?php echo esc_attr( self::ACTION ); ?>" value="<?php echo esc_attr( self::APPROVE ); ?>">
					<?php echo esc_html( $edit_of ? __( 'Approve changes', 'ad-network' ) : __( 'Approve', 'ad-network' ) ); ?>
				</button>
				<button type="submit" class="button" name="<?php echo esc_attr( self::ACTION ); ?>" value="<?php echo esc_attr( self::CHANGES ); ?>"><?php esc_html_e( 'Request changes', 'ad-network' ); ?></button>
			</p>
			<p class="description"><?php echo esc_html( $edit_of ? __( 'Approving puts these changes into the running ad.', 'ad-network' ) : __( 'Approving publishes the ad.', 'ad-network' ) ); ?></p>
			<?php
			return;
		}

		if ( Members::isMember() ) {
			if ( 'pending' === $post->post_status ) {
				echo '<p>' . esc_html__( 'Waiting for review. You\'ll get an email when it\'s approved, or if it needs changes.', 'ad-network' ) . '</p>';
			} elseif ( ! is_array( $sent_back ) ) {
				echo '<p>' . esc_html__( 'When it\'s ready, click Submit for Review. It runs once it\'s approved.', 'ad-network' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'Make the changes, then click Submit for Review again.', 'ad-network' ) . '</p>';
			}
		}
	}

	/**
	 * States in the Ads list.
	 *
	 * @param array<string, string> $states States.
	 * @return array<string, string>
	 */
	public static function states( array $states, \WP_Post $post ): array {
		if ( Ads::POST_TYPE !== $post->post_type ) {
			return $states;
		}
		$edit_of = self::editOf( $post->ID );
		if ( $edit_of ) {
			/* translators: %s: name of the running ad */
			$states['adn_edit_of'] = sprintf( __( 'Changes to “%s”', 'ad-network' ), get_the_title( $edit_of ) );
		}
		if ( 'draft' === $post->post_status && is_array( get_post_meta( $post->ID, self::META, true ) ) ) {
			unset( $states['draft'] );
			$states['adn_review'] = __( 'Changes requested', 'ad-network' );
		} elseif ( 'draft' === $post->post_status && Members::isMember( (int) $post->post_author ) ) {
			// "Paused" is for an ad the site stopped; a member's draft hasn't been sent yet.
			$states['draft'] = __( 'Not submitted yet', 'ad-network' );
		}
		$copy = self::copyOf( $post->ID );
		if ( $copy ) {
			$states['adn_edit'] = 'pending' === get_post_status( $copy ) ? __( 'Changes waiting for review', 'ad-network' ) : __( 'Changes being made', 'ad-network' );
		}
		return $states;
	}

	/**
	 * Members can't edit a running ad directly: its Edit link opens its edit copy.
	 *
	 * @param array<string, string> $actions Row actions.
	 * @return array<string, string>
	 */
	public static function rowActions( array $actions, \WP_Post $post ): array {
		if ( Ads::POST_TYPE !== $post->post_type || ! in_array( $post->post_status, array( 'publish', 'future' ), true ) || ! Members::isMember() || (int) $post->post_author !== get_current_user_id() ) {
			return $actions;
		}
		$label = self::copyOf( $post->ID ) ? __( 'Edit your changes', 'ad-network' ) : __( 'Make changes', 'ad-network' );
		return array( 'adn_edit' => '<a href="' . esc_url( admin_url( 'post.php?post=' . $post->ID . '&action=edit' ) ) . '">' . esc_html( $label ) . '</a>' ) + $actions;
	}

	/** How many ads are waiting for review. */
	public static function pendingCount(): int {
		$counts = wp_count_posts( Ads::POST_TYPE );
		return (int) ( $counts->pending ?? 0 );
	}

	/**
	 * A count on the Ads menu for reviewers, like Comments has.
	 *
	 * @internal Hooked to `admin_menu`.
	 */
	public static function menuCount(): void {
		global $menu;
		if ( ! Members::isReviewer() || ! is_array( $menu ) ) {
			return;
		}
		$count = self::pendingCount();
		if ( ! $count ) {
			return;
		}
		foreach ( $menu as $i => $item ) {
			if ( 'edit.php?post_type=' . Ads::POST_TYPE === ( $item[2] ?? '' ) ) {
				/* translators: %s: number of ads waiting for review */
				$label = sprintf( _n( '%s ad waiting for review', '%s ads waiting for review', $count, 'ad-network' ), number_format_i18n( $count ) );
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Adding a count, as core does for Comments.
				$menu[ $i ][0] .= ' <span class="awaiting-mod count-' . $count . '"><span class="pending-count" aria-hidden="true">' . number_format_i18n( $count ) . '</span><span class="screen-reader-text">' . esc_html( $label ) . '</span></span>';
				break;
			}
		}
	}

	public static function notices(): void {
		$screen = get_current_screen();
		if ( ! $screen || Ads::POST_TYPE !== $screen->post_type || 'post' !== $screen->base ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A flag in the address after saving.
		if ( isset( $_GET['adn_applied'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Changes approved. The ad now runs with them.', 'ad-network' ) . '</p></div>';
		}
		global $post;
		if ( $post instanceof \WP_Post && Members::isReviewer() ) {
			$copy = self::copyOf( $post->ID );
			if ( $copy && 'pending' === get_post_status( $copy ) ) {
				echo '<div class="notice notice-info"><p>' . esc_html__( 'The member has changed this ad, and the changes are waiting for review.', 'ad-network' ) . ' <a href="' . esc_url( (string) get_edit_post_link( $copy ) ) . '">' . esc_html__( 'Review the changes', 'ad-network' ) . '</a></p></div>';
			}
		}
	}
}
