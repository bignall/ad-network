<?php
/**
 * Ads → Share & import, on WP Foundation's settings page, with WP Site Sync's sections.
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
use AdNetwork\Sharing\Sync;
use AdNetwork\Vendor\Bignall\WPFoundation\Plugin;
use AdNetwork\Vendor\Bignall\WPFoundation\Settings\Fields;
use AdNetwork\Vendor\Bignall\WPFoundation\Settings\SettingsPage as Page;
use AdNetwork\Vendor\Bignall\WPSiteSync\Admin\Screen;

final class SharePage {

	public const SLUG       = 'adn-share';
	public const CAPABILITY = 'manage_options';

	/** Tabs. */
	public const TAB_CONNECTIONS = 'adn-share-connections';
	public const TAB_SHARE       = 'adn-share-out';
	public const TAB_IMPORT      = 'adn-share-import';

	/** Ad Network's own forms (the key and sync forms are the Screen's). */
	private const FORM_DOWNLOAD = 'adn-share-download-form';
	private const FORM_IMPORT   = 'adn-share-import-form';

	private static ?Screen $screen = null;

	public static function init( Plugin $plugin ): void {
		// Built on init, not while plugins load, so their labels can be translated.
		add_action( 'init', static fn () => $plugin->settingsPage( self::page() ) );
		add_action( 'init', static fn () => self::screen()->init() );
		add_action( 'admin_post_adn_share_download', array( self::class, 'download' ) );
		add_action( 'admin_post_adn_share_import', array( self::class, 'import' ) );
	}

	/** Connected sites, keys, their buttons and messages. */
	public static function screen(): Screen {
		return self::$screen ??= new Screen(
			Sync::connections(),
			Sync::keys(),
			array( self::class, 'url' ),
			self::TAB_CONNECTIONS,
			self::TAB_SHARE,
			self::CAPABILITY,
			array(
				'connections_intro' => __( 'Show another site\'s ads here too. Its ads join yours in the categories with the same names (slugs), and take turns with yours by their star rating. They\'re kept up to date every 15 minutes: new ads are added, changed ones updated, and ones it removes are removed here.', 'ad-network' ),
				'connections_where' => __( 'The other site makes a key for this one under Ads → Share & import → Share.', 'ad-network' ),
				'connect'           => __( 'Enter its address and the key it made for this site, then save. Its ads are copied straight away, and you can then choose which of its categories to take.', 'ad-network' ),
				'disconnect'        => __( 'Disconnect this site (its ads are removed from this site when you save)', 'ad-network' ),
				'revoke_confirm'    => __( 'Revoke this key? The site using it will no longer get this site\'s ads.', 'ad-network' ),
				'key_placeholder'   => __( 'e.g. pulsequestion.com', 'ad-network' ),
				'key_hint'          => __( 'On the other site, go to Ads → Share & import and enter this site\'s address and this key.', 'ad-network' ),
			)
		);
	}

	public static function page(): Page {
		return ( new Page( Sync::connections()->store(), self::SLUG, __( 'Share & import ads', 'ad-network' ) ) )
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
		return Sync::channel()->feedUrl();
	}

	/** Messages from the last action, above the tabs. */
	public static function before(): void {
		self::screen()->before( array( self::class, 'renderImport' ) );
		// Only Connected sites is saved with the Save button; the other tabs have their own buttons.
		$form = '#' . sanitize_html_class( Connections::OPTION ) . '-form';
		echo '<style>' . esc_html( $form ) . ':has(#' . esc_html( self::TAB_SHARE ) . ':not([hidden])) .wpf-settings__bar, ' . esc_html( $form ) . ':has(#' . esc_html( self::TAB_IMPORT ) . ':not([hidden])) .wpf-settings__bar { display: none; }'
			. ' .adn-conn-list { margin: 6px 0 0 24px; display: grid; gap: 4px; } .adn-conn-cats fieldset:has([value=all]:checked) .adn-conn-list { opacity: .5; pointer-events: none; }'
			. ' .wpf-settings__panel:has([name=from][value=site]:checked) .adn-from-file, .wpf-settings__panel:has([name=from][value=file]:checked) .adn-from-site { display: none; }</style>';
	}

	public static function connectionsTab( Fields $f ): void {
		self::screen()->connections( $f, array( self::class, 'categoryRows' ) );
	}

	/**
	 * A connection's "Take ads from" row: all its categories, or only some.
	 *
	 * @param array<string, mixed> $row    Connection.
	 * @param array<string, mixed> $status Its status.
	 * @param string               $field  Its field name.
	 */
	public static function categoryRows( array $row, array $status, string $field ): void {
		$known  = (array) ( $status['categories'] ?? array() );
		$chosen = array_flip( (array) ( $row['categories'] ?? array() ) );
		$mode   = (string) ( $row['mode'] ?? Connections::MODE_ALL );
		?>
		<tr class="adn-conn-cats">
			<th scope="row"><?php esc_html_e( 'Take ads from', 'ad-network' ); ?></th>
			<td>
				<fieldset>
					<label><input type="radio" name="<?php echo esc_attr( $field ); ?>[mode]" value="<?php echo esc_attr( Connections::MODE_ALL ); ?>" <?php checked( Connections::MODE_ALL, $mode ); ?>> <?php esc_html_e( 'All its categories', 'ad-network' ); ?></label><br>
					<label><input type="radio" name="<?php echo esc_attr( $field ); ?>[mode]" value="<?php echo esc_attr( Connections::MODE_SOME ); ?>" <?php checked( Connections::MODE_SOME, $mode ); ?>> <?php esc_html_e( 'Only these categories:', 'ad-network' ); ?></label>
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
		<?php
	}

	public static function shareTab( Fields $f ): void {
		$count = count( Feed::build()['ads'] );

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

		self::screen()->keys( $f );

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
		self::screen()->forms(
			array(
				self::FORM_DOWNLOAD => array( 'adn_share_download' ),
				self::FORM_IMPORT   => array( 'adn_share_import', 'enctype="multipart/form-data" novalidate autocomplete="off"' ),
			)
		);
	}

	public static function download(): void {
		self::screen()->check( 'adn_share_download' );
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
			self::screen()->back( array( 'error' => self::tooBig() ), self::TAB_IMPORT );
		}
		self::screen()->check( 'adn_share_import' );
		// phpcs:disable WordPress.Security.NonceVerification
		$from    = 'file' === ( $_POST['from'] ?? '' ) ? 'file' : 'site';
		$publish = '0' !== (string) ( $_POST['publish'] ?? '1' );
		if ( 'file' === $from ) {
			$file = $_FILES['file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$error = is_array( $file ) ? (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) : UPLOAD_ERR_NO_FILE;
			if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error || ( is_array( $file ) && (int) $file['size'] > Importer::MAX_BYTES ) ) {
				self::screen()->back( array( 'error' => self::tooBig() ), self::TAB_IMPORT );
			}
			if ( UPLOAD_ERR_NO_FILE === $error ) {
				self::screen()->back( array( 'error' => __( 'Choose an ads file to import.', 'ad-network' ) ), self::TAB_IMPORT );
			}
			if ( UPLOAD_ERR_OK !== $error || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
				/* translators: %d: PHP upload error code */
				self::screen()->back( array( 'error' => sprintf( __( 'The file didn\'t upload (error %d). Try again, or import straight from the other site instead.', 'ad-network' ), $error ) ), self::TAB_IMPORT );
			}
			$feed = Importer::parse( (string) file_get_contents( (string) $file['tmp_name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		} else {
			$feed = Sync::client()->fetch( esc_url_raw( wp_unslash( (string) ( $_POST['site'] ?? '' ) ) ), sanitize_text_field( wp_unslash( (string) ( $_POST['key'] ?? '' ) ) ) );
		}
		// phpcs:enable
		if ( is_wp_error( $feed ) ) {
			self::screen()->back( array( 'error' => $feed->get_error_message() ), self::TAB_IMPORT );
		}
		$result = Importer::import( $feed, array( 'publish' => $publish ) );
		self::screen()->back(
			array(
				'result' => $result,
				'site'   => sanitize_text_field( (string) ( $feed['site']['name'] ?? '' ) ),
			),
			self::TAB_IMPORT
		);
	}

	/**
	 * An import's result.
	 *
	 * @param array<string, mixed> $notice From Screen::back().
	 */
	public static function renderImport( array $notice ): void {
		if ( ! isset( $notice['result'] ) ) {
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
}
