<?php
/**
 * What Ad Network does with a connected site's feed: imports its ads (see Importer), deletes the
 * ones that are gone or no longer in a chosen category, and copies their images.
 *
 * Each connection also says which of the site's categories to take (all, or only some) and whether
 * its ads may keep scripts (decided by whoever saved it).
 *
 * @package AdNetwork
 */

declare(strict_types=1);

namespace AdNetwork\Sharing;

use AdNetwork\Ads;
use AdNetwork\Vendor\Bignall\WPSiteSync\Receiver;

final class AdsReceiver extends Receiver {

	/**
	 * Which categories to take, and whether scripts are trusted.
	 *
	 * @param array<string, mixed>      $input Submitted row.
	 * @param array<string, mixed>|null $saved Saved row.
	 * @return array{mode: string, categories: list<string>, trusted: int}
	 */
	public function fields( array $input, ?array $saved ): array {
		return array(
			'mode'       => Connections::MODE_SOME === ( $input['mode'] ?? '' ) ? Connections::MODE_SOME : Connections::MODE_ALL,
			'categories' => array_values( array_unique( array_filter( array_map( static fn ( $c ): string => sanitize_title( (string) $c ), (array) ( $input['categories'] ?? array() ) ) ) ) ),
			// Whether its ads may keep scripts: decided by whoever saves (see Importer).
			'trusted'    => current_user_can( 'unfiltered_html' ) ? 1 : 0,
		);
	}

	/** Saving again as someone else doesn't need a sync. */
	public function quietFields(): array {
		return array( 'trusted' );
	}

	/**
	 * Import the feed's ads and remove the ones that are gone.
	 *
	 * @param array<string, mixed> $connection Connection.
	 * @param array<string, mixed> $document   Feed.
	 * @return array<string, mixed>
	 */
	public function receive( array $connection, array $document ): array {
		$id     = (string) $connection['id'];
		$counts = array();
		foreach ( (array) $document['ads'] as $ad ) {
			foreach ( is_array( $ad ) ? (array) ( $ad['categories'] ?? array() ) : array() as $slug ) {
				$slug            = sanitize_title( (string) $slug );
				$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + 1;
			}
		}
		$categories = array();
		foreach ( (array) ( $document['categories'] ?? array() ) as $category ) {
			$slug = is_array( $category ) ? sanitize_title( (string) ( $category['slug'] ?? '' ) ) : '';
			if ( '' !== $slug ) {
				$categories[] = array(
					'slug'  => $slug,
					'name'  => sanitize_text_field( (string) ( $category['name'] ?? $slug ) ),
					'count' => (int) ( $counts[ $slug ] ?? 0 ),
				);
			}
		}

		$result = Importer::import(
			$document,
			array(
				'publish'      => true,
				'connection'   => $id,
				'categories'   => Connections::MODE_SOME === ( $connection['mode'] ?? '' ) ? (array) $connection['categories'] : null,
				'allow_active' => ! empty( $connection['trusted'] ),
			)
		);

		// Gone from the other site, or no longer in a chosen category.
		$removed = 0;
		$keep    = array_flip( $result['uids'] );
		foreach ( Connections::ads( $id ) as $ad_id ) {
			if ( ! isset( $keep[ (string) get_post_meta( $ad_id, Importer::META_UID, true ) ] ) ) {
				wp_delete_post( $ad_id, true );
				++$removed;
			}
		}
		Connections::pruneImages();
		if ( $removed ) {
			Ads::flushCache();
		}

		return array(
			'categories' => $categories,
			'ads'        => count( Connections::ads( $id ) ),
			'changed'    => $result['created'] + $result['updated'] + $removed,
			'message'    => implode( ' ', array_slice( $result['errors'], 0, 5 ) ),
		);
	}

	/** Delete a connection's ads and their images. */
	public function forget( string $id ): void {
		foreach ( Connections::ads( $id ) as $ad_id ) {
			wp_delete_post( $ad_id, true );
		}
		Connections::pruneImages();
		Ads::flushCache();
	}

	/** Connections that have ads here. */
	public function held(): array {
		return Connections::connectionIds();
	}

	/**
	 * "12 ads here".
	 *
	 * @param array<string, mixed> $status Status.
	 */
	public function describe( array $status ): string {
		$ads = (int) ( $status['ads'] ?? 0 );
		/* translators: %d: number of ads */
		return sprintf( _n( '%d ad here', '%d ads here', $ads, 'ad-network' ), $ads );
	}
}
