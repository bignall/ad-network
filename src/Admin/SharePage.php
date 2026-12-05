<?php
/**
 * Ads → Share & import, on WP Foundation's settings page.
 *
 * Connected sites (saved with the Save button, see Sharing\Connections): other sites whose ads are
 * kept here as a synced copy, by category, with Sync now.
 *
 * Share: keys that let another site read this site's ads (one per site, revocable), the feed's
 * address, and "Download ads file" (images included) for a one-off copy.
 *
 * Import: from a downloaded ads file, or straight from another site with its address and a key it
 * made. Importing again updates ads that came from the same site instead of adding copies.
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Admin;

use AdNetwork\Ads;
use AdNetwork\Sharing\Connections;
use AdNetwork\Sharing\Feed;
use AdNetwork\Sharing\Importer;
use AdNetwork\Sharing\Keys;
use AdNetwork\Vendor\Bignall\WPFoundation\Plugin;
use AdNetwork\Vendor\Bignall\WPFoundation\Settings\Fields;
use AdNetwork\Vendor\Bignall\WPFoundation\Settings\SettingsPage as Page;

final class SharePage {

	public const SLUG       = 'adn-share';
	public const CAPABILITY = 'manage_options';

	/** Tabs. */
	public const TAB_CONNECTIONS = 'adn-share-connections';
	public const TAB_SHARE       = 'adn-share-out';
	public const TAB_IMPORT      = 'adn-share-import';

	/** Forms the fields inside the tabs belong to (through their form attribute). */
	private const FORM_KEY      = 'adn-share-key-form';
	private const FORM_REVOKE   = 'adn-share-revoke-form';
	private const FORM_DOWNLOAD = 'adn-share-download-form';
	private const FORM_IMPORT   = 'adn-share-import-form';
	private const FORM_SYNC     = 'adn-share-sync-form';

	/** Seconds a one-off message (a new key, an import's result) waits to be shown. */
	private const NOTICE_SECONDS = 5 * MINUTE_IN_SECONDS;

	public static function init( Plugin $plugin ): void {
		// Built on init, not while plugins load, so its labels can be translated.
		add_action( 'init', static fn () => $plugin->settingsPage( self::page() ) );
		add_action( 'admin_post_adn_share_key', array( self::class, 'createKey' ) );
		add_action( 'admin_post_adn_share_revoke', array( self::class, 'revokeKey' ) );
		add_action( 'admin_post_adn_share_download', array( self::class, 'download' ) );
		add_action( 'admin_post_adn_share_import', array( self::class, 'import' ) );
		add_action( 'admin_post_adn_share_sync', array( self::class, 'syncNow' ) );
	}

	public static function page(): Page {
		return ( new Page( Connections::store(), self::SLUG, __( 'Share & import ads', 'ad-network' ) ) )
			->parent( 'edit.php?post_type=' . Ads::POST_TYPE, __( 'Share & import', 'ad-network' ) )
			->capability( self::CAPABILITY )
			->before( array( self::class, 'before' ) )
			->tab( self::TAB_CONNECTIONS, __( 'Connected sites', 'ad-network' ), array( self::class, 'connectionsTab' ) )
			->tab( self::TAB_SHARE, __( 'Share', 'ad-network' ), array( self::class, 'shareTab' ), __( 'Share this site\'s ads', 'ad-network' ) )
			->tab( self::TAB_IMPORT, __( 'Import', 'ad-network' ), array( self::class, 'importTab' ), __( 'Import ads', 'ad-network' ) )
			->after( array( self::class, 'forms' ) );
	}

	public static function url( string $tab = '' ): string {
		$url = admin_url( 'edit.php?post_type=' . Ads::POST_TYPE . '&page=' . self::SLUG );
		return '' !== $tab ? $url . '#' . rawurlencode( $tab ) : $url;
	}

	/** The address another site reads the feed from. */
	public static function feedUrl(): string {
		return rest_url( 'adn/v1/feed' );
	}

	/** Messages from the last action, above the tabs. */
	public static function before(): void {
		self::renderNotice( self::takeNotice() );
		// Only Connected sites is saved with the Save button; the other tabs have their own buttons.
		$form = '#' . sanitize_html_class( Connections::OPTION ) . '-form';
		echo '<style>' . esc_html( $form ) . ':has(#' . esc_html( self::TAB_SHARE ) . ':not([hidden])) .wpf-settings__bar, ' . esc_html( $form ) . ':has(#' . esc_html( self::TAB_IMPORT ) . ':not([hidden])) .wpf-settings__bar { display: none; }'
			. ' .adn-conn-list { margin: 6px 0 0 24px; display: grid; gap: 4px; } .adn-conn-cats fieldset:has([value=all]:checked) .adn-conn-list { opacity: .5; pointer-events: none; }'
			. ' .adn-conn-remove { margin-left: 12px; }'
			. ' .adn-share-keys { max-width: 760px; } .form-table .adn-share-keys th, .form-table .adn-share-keys td { display: table-cell; width: auto; padding: 8px 10px; vertical-align: middle; }'
			. ' .adn-share-key-once code { font-size: 14px; padding: 4px 8px; user-select: all; }'
			. ' .wpf-settings__panel:has([name=from][value=site]:checked) .adn-from-file, .wpf-settings__panel:has([name=from][value=file]:checked) .adn-from-site { display: none; }</style>';
	}

	public static function connectionsTab( Fields $f ): void {
		$rows     = Connections::all();
		$name     = Connections::OPTION . '[connections]';
		$sync     = esc_attr( self::FORM_SYNC );
		$guard    = Fields::guard();
		$statuses = Connections::statuses();

		$f->rows(
			static function () use ( $rows ): void {
				echo '<tr><td colspan="2" style="padding-left:0"><p>' . esc_html__( 'Show another site\'s ads here too. Its ads join yours in the categories with the same names (slugs), and take turns with yours by their star rating. They\'re kept up to date every 15 minutes: new ads are added, changed ones updated, and ones it removes are removed here.', 'ad-network' ) . '</p>';
				echo '<p class="description">' . esc_html__( 'The other site makes a key for this one under Ads → Share & import → Share.', 'ad-network' ) . '</p></td></tr>';
				if ( ! $rows ) {
					echo '<tr><td colspan="2" style="padding-left:0"><p><em>' . esc_html__( 'No connected sites yet. Add one below.', 'ad-network' ) . '</em></p></td></tr>';
				}
			}
		);

		foreach ( $rows as $i => $row ) {
			$status = is_array( $statuses[ $row['id'] ] ?? null ) ? $statuses[ $row['id'] ] : array();
			$field  = $name . '[' . $i . ']';
			$id     = 'adn-conn-' . $row['id'];
			$f->heading( Connections::name( $row ), self::statusLine( $status ) );
			$f->rows(
				static function () use ( $row, $status, $field, $id, $sync, $guard ): void {
					$known  = (array) ( $status['categories'] ?? array() );
					$chosen = array_flip( (array) $row['categories'] );
					?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $id ); ?>-site"><?php esc_html_e( 'Site address', 'ad-network' ); ?></label></th>
						<td>
							<input type="hidden" name="<?php echo esc_attr( $field ); ?>[id]" value="<?php echo esc_attr( $row['id'] ); ?>">
							<input type="text" inputmode="url" id="<?php echo esc_attr( $id ); ?>-site" name="<?php echo esc_attr( $field ); ?>[site]" value="<?php echo esc_attr( $row['site'] ); ?>" class="regular-text" autocomplete="off" spellcheck="false" <?php echo $guard; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $id ); ?>-key"><?php esc_html_e( 'Key', 'ad-network' ); ?></label></th>
						<td>
							<input type="password" id="<?php echo esc_attr( $id ); ?>-key" name="<?php echo esc_attr( $field ); ?>[key]" value="" class="regular-text" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( '' !== $row['key'] ? __( 'Saved. Leave blank to keep it.', 'ad-network' ) : __( 'Not entered yet', 'ad-network' ) ); ?>" <?php echo $guard; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
						</td>
					</tr>
					<tr class="adn-conn-cats">
						<th scope="row"><?php esc_html_e( 'Take ads from', 'ad-network' ); ?></th>
						<td>
							<fieldset>
								<label><input type="radio" name="<?php echo esc_attr( $field ); ?>[mode]" value="<?php echo esc_attr( Connections::MODE_ALL ); ?>" <?php checked( Connections::MODE_ALL, $row['mode'] ); ?>> <?php esc_html_e( 'All its categories', 'ad-network' ); ?></label><br>
								<label><input type="radio" name="<?php echo esc_attr( $field ); ?>[mode]" value="<?php echo esc_attr( Connections::MODE_SOME ); ?>" <?php checked( Connections::MODE_SOME, $row['mode'] ); ?>> <?php esc_html_e( 'Only these categories:', 'ad-network' ); ?></label>
								<div class="adn-conn-list">
									<?php
									$listed = array();
									foreach ( $known as $category ) {
										$slug            = (string) $category['slug'];
										$listed[ $slug ] = true;
										printf(
											'<label><input type="checkbox" name="%1$s[categories][]" value="%2$s"%3$s> %4$s <span class="description">(%5$s)</span></label>',
											esc_attr( $field ),
											esc_attr( $slug ),
											isset( $chosen[ $slug ] ) ? ' checked' : '',
											esc_html( (string) $category['name'] ),
											/* translators: %d: number of ads */
											esc_html( sprintf( _n( '%d ad', '%d ads', (int) $category['count'], 'ad-network' ), (int) $category['count'] ) )
										);
									}
									foreach ( array_keys( $chosen ) as $slug ) {
										if ( ! isset( $listed[ $slug ] ) ) {
											printf(
												'<label><input type="checkbox" name="%1$s[categories][]" value="%2$s" checked> %2$s <span class="description">(%3$s)</span></label>',
												esc_attr( $field ),
												esc_attr( (string) $slug ),
												esc_html__( 'not on the site now', 'ad-network' )
											);
										}
									}
									if ( ! $known && ! $chosen ) {
										echo '<p class="description">' . esc_html__( 'Its categories are listed here once it has synced.', 'ad-network' ) . '</p>';
									}
									?>
								</div>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"></th>
						<td>
							<button type="submit" form="<?php echo $sync; // phpcs:ignore WordPress.Security.EscapeOutput ?>" name="connection" value="<?php echo esc_attr( $row['id'] ); ?>" class="button"><?php esc_html_e( 'Sync now', 'ad-network' ); ?></button>
							<label class="adn-conn-remove"><input type="checkbox" name="<?php echo esc_attr( $field ); ?>[remove]" value="1"> <?php esc_html_e( 'Disconnect this site (its ads are removed from this site when you save)', 'ad-network' ); ?></label>
						</td>
					</tr>
					<?php
				}
			);
		}

		$field = $name . '[' . count( $rows ) . ']';
		$f->heading( __( 'Connect a site', 'ad-network' ), __( 'Enter its address and the key it made for this site, then save. Its ads are copied straight away, and you can then choose which of its categories to take.', 'ad-network' ) );
		$f->rows(
			static function () use ( $field, $guard ): void {
				?>
				<tr>
					<th scope="row"><label for="adn-conn-new-site"><?php esc_html_e( 'Site address', 'ad-network' ); ?></label></th>
					<td><input type="text" inputmode="url" id="adn-conn-new-site" name="<?php echo esc_attr( $field ); ?>[site]" class="regular-text" placeholder="https://example.com" autocomplete="off" spellcheck="false" <?php echo $guard; // phpcs:ignore WordPress.Security.EscapeOutput ?>></td>
				</tr>
				<tr>
					<th scope="row"><label for="adn-conn-new-key"><?php esc_html_e( 'Key', 'ad-network' ); ?></label></th>
					<td><input type="password" id="adn-conn-new-key" name="<?php echo esc_attr( $field ); ?>[key]" class="regular-text" autocomplete="new-password" spellcheck="false" <?php echo $guard; // phpcs:ignore WordPress.Security.EscapeOutput ?>></td>
				</tr>
				<?php
			}
		);

		if ( $rows ) {
			$f->html(
				__( 'Sync', 'ad-network' ),
				static function () use ( $sync ): void {
					printf( '<button type="submit" form="%1$s" name="connection" value="all" class="button">%2$s</button>', $sync, esc_html__( 'Sync all now', 'ad-network' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
					$next = wp_next_scheduled( Connections::HOOK );
					echo '<p class="description">' . esc_html__( 'Connected sites are synced every 15 minutes.', 'ad-network' );
					if ( $next ) {
						/* translators: %s: time until the next sync, e.g. "5 mins" */
						echo ' ' . esc_html( sprintf( __( 'Next sync in about %s.', 'ad-network' ), human_time_diff( time(), max( time() + 60, $next ) ) ) );
					}
					echo '</p>';
				}
			);
		}
	}

	/**
	 * A connection's last sync, for its heading.
	 *
	 * @param array<string, mixed> $status Status.
	 */
	private static function statusLine( array $status ): string {
		if ( ! $status ) {
			return esc_html__( 'Not synced yet.', 'ad-network' );
		}
		$ago = static fn ( int $time ): string => sprintf(
			/* translators: %s: time, e.g. "5 mins" */
			__( '%s ago', 'ad-network' ),
			human_time_diff( $time, time() )
		);
		$ads = (int) ( $status['ads'] ?? 0 );
		/* translators: %d: number of ads */
		$count = sprintf( _n( '%d ad here', '%d ads here', $ads, 'ad-network' ), $ads );
		if ( empty( $status['ok'] ) ) {
			$line = '<span style="color:#b32d2e">' . esc_html(
				sprintf(
					/* translators: 1: when, 2: error message */
					__( 'Couldn\'t sync %1$s: %2$s', 'ad-network' ),
					$ago( (int) ( $status['checked'] ?? time() ) ),
					(string) ( $status['message'] ?? '' )
				)
			) . '</span>';
			if ( ! empty( $status['synced'] ) ) {
				/* translators: 1: when, 2: number of ads */
				$line .= ' ' . esc_html( sprintf( __( 'Last synced %1$s; %2$s, unchanged.', 'ad-network' ), $ago( (int) $status['synced'] ), $count ) );
			}
			return $line;
		}
		/* translators: 1: when, 2: number of ads */
		$line = esc_html( sprintf( __( 'Synced %1$s: %2$s.', 'ad-network' ), $ago( (int) $status['synced'] ), $count ) );
		if ( '' !== (string) ( $status['message'] ?? '' ) ) {
			$line .= ' <span style="color:#996800">' . esc_html( (string) $status['message'] ) . '</span>';
		}
		return $line;
	}

	public static function syncNow(): void {
		self::check( 'adn_share_sync' );
		$which = sanitize_key( wp_unslash( (string) ( $_POST['connection'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'all' === $which ) {
			delete_transient( 'adn_sync_lock' );
			Connections::syncAll();
			self::back( array( 'message' => __( 'All connected sites synced. Their results are below.', 'ad-network' ) ), self::TAB_CONNECTIONS );
		}
		$row = Connections::get( $which );
		if ( null === $row ) {
			self::back( array( 'error' => __( 'That site isn\'t connected any more.', 'ad-network' ) ), self::TAB_CONNECTIONS );
		}
		$status = Connections::sync( $row );
		$name   = Connections::name( $row );
		self::back(
			empty( $status['ok'] )
				/* translators: 1: site name, 2: error */
				? array( 'error' => sprintf( __( 'Couldn\'t sync %1$s: %2$s', 'ad-network' ), $name, (string) $status['message'] ) )
				/* translators: 1: site name, 2: number of ads */
				: array( 'message' => sprintf( _n( '%1$s synced: %2$d ad here.', '%1$s synced: %2$d ads here.', (int) $status['ads'], 'ad-network' ), $name, (int) $status['ads'] ) ),
			self::TAB_CONNECTIONS
		);
	}

	public static function shareTab( Fields $f ): void {
		$count = count( Feed::build()['ads'] );
		$keys  = Keys::all();

		$f->html(
			__( 'This site\'s address', 'ad-network' ),
			static function () use ( $count ): void {
				echo '<code>' . esc_html( home_url( '/' ) ) . '</code>';
				echo '<p class="description">';
				printf(
					/* translators: %d: number of ads */
					esc_html( _n( 'Another site can import this site\'s %d ready, published ad. Give it this address and a key made for it.', 'Another site can import this site\'s %d ready, published ads. Give it this address and a key made for it.', $count, 'ad-network' ) ),
					(int) $count
				);
				echo ' ' . esc_html__( 'Clicks on shared ads go to the same links they use here.', 'ad-network' ) . '</p>';
			}
		);

		$f->heading( __( 'Sharing keys', 'ad-network' ), __( 'Make one for each site you share with, so you can stop sharing with one without affecting the others.', 'ad-network' ) );
		if ( $keys ) {
			$f->html(
				__( 'Keys', 'ad-network' ),
				static function () use ( $keys ): void {
					$confirm = (string) wp_json_encode( __( 'Revoke this key? The site using it will no longer get this site\'s ads.', 'ad-network' ) );
					echo '<table class="widefat striped adn-share-keys"><thead><tr>';
					echo '<th>' . esc_html__( 'Site', 'ad-network' ) . '</th><th>' . esc_html__( 'Made', 'ad-network' ) . '</th><th>' . esc_html__( 'Last used', 'ad-network' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'ad-network' ) . '</span></th>';
					echo '</tr></thead><tbody>';
					foreach ( $keys as $key ) {
						printf(
							'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td><button type="submit" form="%4$s" name="key_id" value="%5$s" class="button-link button-link-delete" onclick="return confirm(%6$s);">%7$s</button></td></tr>',
							esc_html( (string) $key['label'] ),
							esc_html( self::date( (int) $key['created'] ) ),
							$key['used'] ? esc_html( self::date( (int) $key['used'] ) ) : esc_html__( 'Not yet', 'ad-network' ),
							esc_attr( self::FORM_REVOKE ),
							esc_attr( (string) $key['id'] ),
							esc_attr( $confirm ),
							esc_html__( 'Revoke', 'ad-network' )
						);
					}
					echo '</tbody></table>';
				}
			);
		}
		$f->html(
			__( 'Make a key for', 'ad-network' ),
			static function (): void {
				printf(
					'<input type="text" id="adn-key-label" name="label" form="%1$s" class="regular-text" placeholder="%2$s" required> ',
					esc_attr( self::FORM_KEY ),
					esc_attr__( 'e.g. pulsequestion.com', 'ad-network' )
				);
				printf( '<button type="submit" form="%1$s" class="button">%2$s</button>', esc_attr( self::FORM_KEY ), esc_html__( 'Make key', 'ad-network' ) );
				echo '<p class="description">' . esc_html__( 'The key is shown once, right after it\'s made.', 'ad-network' ) . '</p>';
			},
			'adn-key-label'
		);

		$f->heading( __( 'Ads file', 'ad-network' ) );
		$f->html(
			__( 'Download', 'ad-network' ),
			static function (): void {
				printf( '<button type="submit" form="%1$s" class="button">%2$s</button>', esc_attr( self::FORM_DOWNLOAD ), esc_html__( 'Download ads file', 'ad-network' ) );
				echo '<p class="description">' . esc_html__( 'All of this site\'s ready, published ads, images included, in one file to import into another site.', 'ad-network' ) . '</p>';
			}
		);
	}

	public static function importTab( Fields $f ): void {
		$form = esc_attr( self::FORM_IMPORT );
		$f->rows(
			static function () use ( $form ): void {
				?>
				<tr>
					<td colspan="2" style="padding-left:0">
						<p><?php esc_html_e( 'Copy another site\'s ads into this one. Their images are copied into the media library, missing categories and sizes are added, and importing again updates the ads instead of adding copies.', 'ad-network' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'From', 'ad-network' ); ?></th>
					<td>
						<fieldset>
							<label><input type="radio" name="from" value="site" form="<?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput ?>" checked> <?php esc_html_e( 'Another site', 'ad-network' ); ?></label><br>
							<label><input type="radio" name="from" value="file" form="<?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput ?>"> <?php esc_html_e( 'An ads file', 'ad-network' ); ?></label>
						</fieldset>
					</td>
				</tr>
				<tr class="adn-from-site">
					<th scope="row"><label for="adn-import-site"><?php esc_html_e( 'Site address', 'ad-network' ); ?></label></th>
					<td><input type="text" inputmode="url" id="adn-import-site" name="site" form="<?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="regular-text" placeholder="https://example.com" autocomplete="off" spellcheck="false" <?php echo Fields::guard(); // phpcs:ignore WordPress.Security.EscapeOutput ?>></td>
				</tr>
				<tr class="adn-from-site">
					<th scope="row"><label for="adn-import-key"><?php esc_html_e( 'Key', 'ad-network' ); ?></label></th>
					<td>
						<input type="password" id="adn-import-key" name="key" form="<?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="regular-text" autocomplete="new-password" spellcheck="false" <?php echo Fields::guard(); // phpcs:ignore WordPress.Security.EscapeOutput ?>>
						<p class="description"><?php esc_html_e( 'Made on the other site, under Ads → Share & import.', 'ad-network' ); ?></p>
					</td>
				</tr>
				<tr class="adn-from-file">
					<th scope="row"><label for="adn-import-file"><?php esc_html_e( 'Ads file', 'ad-network' ); ?></label></th>
					<td>
						<input type="file" id="adn-import-file" name="file" form="<?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput ?>" accept=".json,application/json">
						<p class="description">
							<?php
							/* translators: %s: size such as "8 MB" */
							printf( esc_html__( 'Files up to %s can be uploaded on this site.', 'ad-network' ), esc_html( size_format( self::uploadLimit() ) ) );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'New ads', 'ad-network' ); ?></th>
					<td>
						<label><input type="radio" name="publish" value="1" form="<?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput ?>" checked> <?php esc_html_e( 'Publish them, so they start showing', 'ad-network' ); ?></label><br>
						<label><input type="radio" name="publish" value="0" form="<?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput ?>"> <?php esc_html_e( 'Save them as drafts, to look over first', 'ad-network' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"></th>
					<td><button type="submit" form="<?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput ?>" class="button button-primary"><?php esc_html_e( 'Import ads', 'ad-network' ); ?></button></td>
				</tr>
				<?php
			}
		);
	}

	/** The forms the buttons and fields in the tabs belong to (forms can't be nested). */
	public static function forms(): void {
		$post = esc_url( admin_url( 'admin-post.php' ) );
		foreach (
			array(
				self::FORM_KEY      => 'adn_share_key',
				self::FORM_REVOKE   => 'adn_share_revoke',
				self::FORM_DOWNLOAD => 'adn_share_download',
				self::FORM_IMPORT   => 'adn_share_import',
				self::FORM_SYNC     => 'adn_share_sync',
			) as $id => $action
		) {
			printf(
				'<form id="%1$s" method="post" action="%2$s"%3$s hidden><input type="hidden" name="action" value="%4$s">',
				esc_attr( $id ),
				$post, // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped above.
				self::FORM_IMPORT === $id ? ' enctype="multipart/form-data" novalidate autocomplete="off"' : '',
				esc_attr( $action )
			);
			wp_nonce_field( $action, '_wpnonce', false );
			echo '</form>';
		}
	}

	public static function createKey(): void {
		self::check( 'adn_share_key' );
		$label = sanitize_text_field( wp_unslash( (string) ( $_POST['label'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$key   = Keys::create( $label );
		self::back( array( 'key' => $key, 'label' => $label ) );
	}

	public static function revokeKey(): void {
		self::check( 'adn_share_revoke' );
		Keys::revoke( sanitize_key( wp_unslash( (string) ( $_POST['key_id'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		self::back( array( 'message' => __( 'Key revoked.', 'ad-network' ) ) );
	}

	public static function download(): void {
		self::check( 'adn_share_download' );
		$name = sanitize_file_name( Feed::siteId() ) . '-ads-' . gmdate( 'Y-m-d' ) . '.json';
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		echo wp_json_encode( Feed::build( true ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function import(): void {
		// A post bigger than post_max_size arrives empty (no nonce): say why instead of "link expired".
		if ( empty( $_POST ) && (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 ) > 0 && current_user_can( self::CAPABILITY ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::back( array( 'error' => self::tooBig() ), self::TAB_IMPORT );
		}
		self::check( 'adn_share_import' );
		// phpcs:disable WordPress.Security.NonceVerification
		$from    = 'file' === ( $_POST['from'] ?? '' ) ? 'file' : 'site';
		$publish = '0' !== (string) ( $_POST['publish'] ?? '1' );
		if ( 'file' === $from ) {
			$file = $_FILES['file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$error = is_array( $file ) ? (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) : UPLOAD_ERR_NO_FILE;
			if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error || ( is_array( $file ) && (int) $file['size'] > Importer::MAX_BYTES ) ) {
				self::back( array( 'error' => self::tooBig() ), self::TAB_IMPORT );
			}
			if ( UPLOAD_ERR_NO_FILE === $error ) {
				self::back( array( 'error' => __( 'Choose an ads file to import.', 'ad-network' ) ), self::TAB_IMPORT );
			}
			if ( UPLOAD_ERR_OK !== $error || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
				/* translators: %d: PHP upload error code */
				self::back( array( 'error' => sprintf( __( 'The file didn\'t upload (error %d). Try again, or import straight from the other site instead.', 'ad-network' ), $error ) ), self::TAB_IMPORT );
			}
			$feed = Importer::parse( (string) file_get_contents( (string) $file['tmp_name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		} else {
			$feed = Importer::fetch( esc_url_raw( wp_unslash( (string) ( $_POST['site'] ?? '' ) ) ), sanitize_text_field( wp_unslash( (string) ( $_POST['key'] ?? '' ) ) ) );
		}
		// phpcs:enable
		if ( is_wp_error( $feed ) ) {
			self::back( array( 'error' => $feed->get_error_message() ), self::TAB_IMPORT );
		}
		$result = Importer::import( $feed, array( 'publish' => $publish ) );
		self::back(
			array(
				'result' => $result,
				'site'   => sanitize_text_field( (string) ( $feed['site']['name'] ?? '' ) ),
			),
			self::TAB_IMPORT
		);
	}

	/**
	 * @param array<string, mixed>|null $notice From takeNotice().
	 */
	private static function renderNotice( ?array $notice ): void {
		if ( ! $notice ) {
			return;
		}
		if ( ! empty( $notice['key'] ) ) {
			?>
			<div class="notice notice-success adn-share-key-once">
				<p>
					<?php
					/* translators: %s: site name */
					printf( esc_html__( 'Key made for %s. Copy it now: it won\'t be shown again.', 'ad-network' ), '<strong>' . esc_html( (string) $notice['label'] ) . '</strong>' );
					?>
				</p>
				<p><code><?php echo esc_html( (string) $notice['key'] ); ?></code></p>
				<p class="description"><?php esc_html_e( 'On the other site, go to Ads → Share & import and enter this site\'s address and this key.', 'ad-network' ); ?></p>
			</div>
			<?php
			return;
		}
		if ( ! empty( $notice['error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( (string) $notice['error'] ) . '</p></div>';
			return;
		}
		if ( ! empty( $notice['message'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( (string) $notice['message'] ) . '</p></div>';
			return;
		}
		$r = (array) ( $notice['result'] ?? array() );
		$parts = array(
			/* translators: %d: number of ads */
			sprintf( _n( '%d ad added', '%d ads added', (int) $r['created'], 'ad-network' ), (int) $r['created'] ),
			/* translators: %d: number of ads */
			sprintf( _n( '%d updated', '%d updated', (int) $r['updated'], 'ad-network' ), (int) $r['updated'] ),
		);
		if ( (int) $r['skipped'] ) {
			/* translators: %d: number of ads */
			$parts[] = sprintf( _n( '%d skipped', '%d skipped', (int) $r['skipped'], 'ad-network' ), (int) $r['skipped'] );
		}
		$from = '' !== (string) ( $notice['site'] ?? '' )
			/* translators: 1: site name, 2: what was imported */
			? sprintf( __( 'Imported from %1$s: %2$s.', 'ad-network' ), (string) $notice['site'], implode( ', ', $parts ) )
			/* translators: %s: what was imported */
			: sprintf( __( 'Imported: %s.', 'ad-network' ), implode( ', ', $parts ) );
		$class = $r['errors'] ? 'notice-warning' : 'notice-success';
		echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $from ) . ' <a href="' . esc_url( admin_url( 'edit.php?post_type=' . Ads::POST_TYPE ) ) . '">' . esc_html__( 'See ads', 'ad-network' ) . '</a></p>';
		if ( $r['errors'] ) {
			echo '<ul style="list-style:disc;margin-left:2em">';
			foreach ( array_slice( (array) $r['errors'], 0, 50 ) as $error ) {
				echo '<li>' . esc_html( (string) $error ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/** Largest upload this server accepts, in bytes. */
	private static function uploadLimit(): int {
		return (int) min( wp_max_upload_size(), Importer::MAX_BYTES );
	}

	private static function tooBig(): string {
		return sprintf(
			/* translators: %s: size such as "8 MB" */
			__( 'That file is bigger than this site accepts (%s). Import straight from the other site instead (choose Another site), or ask your host to raise the upload limit.', 'ad-network' ),
			size_format( self::uploadLimit() )
		);
	}

	private static function date( int $time ): string {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) ?: '';
	}

	private static function check( string $action ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'ad-network' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Back to the page, with a message for it.
	 *
	 * @param array<string, mixed> $notice Message.
	 * @param string               $tab    Tab to open.
	 * @return never
	 */
	private static function back( array $notice, string $tab = self::TAB_SHARE ): void {
		set_transient( self::noticeKey(), $notice, self::NOTICE_SECONDS );
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/** @return array<string, mixed>|null */
	private static function takeNotice(): ?array {
		$notice = get_transient( self::noticeKey() );
		if ( false === $notice ) {
			return null;
		}
		delete_transient( self::noticeKey() );
		return is_array( $notice ) ? $notice : null;
	}

	private static function noticeKey(): string {
		return 'adn_share_notice_' . get_current_user_id();
	}
}
