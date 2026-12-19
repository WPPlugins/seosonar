<?php
/**
 * Image SEO: the images of the media library without alternative text.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Images;

use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Counts the images of the library that have no alternative text, fills
 * them in short steps, and remembers which ones it filled so that the
 * last run can be undone.
 *
 * The text is written where WordPress keeps it, with the image: every
 * theme, every page builder and every headless front then reads it.
 */
final class Library {

	const STATE  = 'seosonar_images_fill';
	const LOCK   = 'seosonar_images_lock';
	const BATCH  = 50;
	const BUDGET = 8.0;
	const MAX    = 50000;
	const META   = '_wp_attachment_image_alt';

	/**
	 * Images of the library without alternative text, from an ID on.
	 *
	 * @param int $after Last ID seen.
	 * @param int $limit Most to return.
	 * @return int[]
	 */
	public static function missing( int $after = 0, int $limit = self::BATCH ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read in short pages; nothing to cache.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND ( m.meta_value IS NULL OR m.meta_value = '' ) AND p.ID > %d
				ORDER BY p.ID ASC LIMIT %d",
				self::META,
				$wpdb->esc_like( 'image/' ) . '%',
				$after,
				$limit
			)
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * How many images have one, and how many have none.
	 *
	 * @return array{total:int,missing:int}
	 */
	public static function counts(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- two counts for the screen.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s", $wpdb->esc_like( 'image/' ) . '%' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above.
		$missing = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND ( m.meta_value IS NULL OR m.meta_value = '' )",
				self::META,
				$wpdb->esc_like( 'image/' ) . '%'
			)
		);
		return array(
			'total'   => $total,
			'missing' => $missing,
		);
	}

	/**
	 * Where the fill stands.
	 *
	 * @return array{phase:string,after:int,done:int,filled:int,skipped:int,total:int,ids:array<int,string>,finished_at:int,undone:bool}
	 */
	public static function state(): array {
		$stored = Store::get( self::STATE, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'phase'       => isset( $stored['phase'] ) && in_array( $stored['phase'], array( 'running', 'done' ), true ) ? $stored['phase'] : 'done',
			'after'       => (int) ( $stored['after'] ?? 0 ),
			'done'        => (int) ( $stored['done'] ?? 0 ),
			'filled'      => (int) ( $stored['filled'] ?? 0 ),
			'skipped'     => (int) ( $stored['skipped'] ?? 0 ),
			'total'       => (int) ( $stored['total'] ?? 0 ),
			'ids'         => isset( $stored['ids'] ) && is_array( $stored['ids'] ) ? array_filter( array_map( 'strval', $stored['ids'] ), 'strlen' ) : array(),
			'finished_at' => (int) ( $stored['finished_at'] ?? 0 ),
			'undone'      => ! empty( $stored['undone'] ),
		);
	}

	/**
	 * Starts a fill.
	 */
	public static function start(): array {
		$state = array(
			'phase'       => 'running',
			'after'       => 0,
			'done'        => 0,
			'filled'      => 0,
			'skipped'     => 0,
			'total'       => self::counts()['missing'],
			'ids'         => array(),
			'finished_at' => 0,
			'undone'      => false,
		);
		Store::set( self::STATE, $state, false );
		return $state;
	}

	/**
	 * Fills the next images. The text of each is written only if it is
	 * still empty: a text typed meanwhile is never replaced.
	 */
	public static function step(): array {
		$state = self::state();
		if ( 'done' === $state['phase'] ) {
			return $state;
		}
		$format = Alt::settings()['alt_format'];
		$began  = microtime( true );
		$ids    = self::missing( $state['after'] );
		foreach ( $ids as $id ) {
			$state['after'] = $id;
			++$state['done'];
			$post = get_post( $id );
			// Each image is asked for (1.4.0): the right to open the screen does not give the right to change every image.
			$text = $post instanceof \WP_Post && current_user_can( 'edit_post', $id ) ? Alt::fill( $format, $id, (string) get_post_meta( $id, '_wp_attached_file', true ), (int) $post->post_parent ) : '';
			if ( '' !== $text && '' === trim( (string) get_post_meta( $id, self::META, true ) ) ) {
				update_post_meta( $id, self::META, $text );
				++$state['filled'];
				if ( count( $state['ids'] ) < self::MAX ) {
					// The image, and a short print of what was written: undoing leaves alone a text changed since.
					$state['ids'][ $id ] = substr( md5( $text ), 0, 10 );
				}
			} else {
				++$state['skipped'];
			}
			if ( microtime( true ) - $began >= self::BUDGET ) {
				break;
			}
		}
		if ( empty( $ids ) || count( $ids ) < self::BATCH && end( $ids ) === $state['after'] ) {
			$state['phase']       = 'done';
			$state['finished_at'] = time();
		}
		$state['total'] = max( $state['total'], $state['done'] );
		Store::set( self::STATE, $state, false );
		return $state;
	}

	/**
	 * One step for the screen, never two at once.
	 *
	 * @param bool $restart Whether a new fill starts.
	 */
	public static function turn( bool $restart ): array {
		if ( ! Store::take_temp( self::LOCK, MINUTE_IN_SECONDS ) ) {
			usleep( 700000 );
			return self::state();
		}
		try {
			if ( $restart ) {
				self::start();
			}
			$state = self::step();
		} finally {
			Store::delete_temp( self::LOCK );
		}
		return $state;
	}

	/**
	 * Empties again the texts the last fill wrote, when they are still
	 * the ones it wrote.
	 *
	 * @return int How many were emptied.
	 */
	public static function undo(): int {
		$state = self::state();
		$count = 0;
		foreach ( $state['ids'] as $id => $print ) {
			$id   = (int) $id;
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$now = (string) get_post_meta( $id, self::META, true );
			// A text changed by hand since is kept.
			if ( '' !== $now && hash_equals( (string) $print, substr( md5( $now ), 0, 10 ) ) ) {
				delete_post_meta( $id, self::META );
				++$count;
			}
		}
		$state['ids']    = array();
		$state['undone'] = true;
		Store::set( self::STATE, $state, false );
		return $count;
	}
}
