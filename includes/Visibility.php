<?php
/**
 * Says when a page that was public stops being so.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Some of what the plugin writes for the public is kept in files or in
 * stored texts, rebuilt a few minutes after a change: the sitemaps,
 * llms.txt. None of it may go on showing a page once the page is put
 * behind a password, unpublished, deleted, or kept out of search engines.
 *
 * This class watches for that moment and fires one action, at once, in the
 * request that hides the page: `seosonar_page_hidden`. Whatever keeps
 * something of pages listens to it and follows without waiting (1.3.1).
 *
 * Since 1.3.2 it also keeps a number, raised each time a page is hidden.
 * Whoever builds a public file reads it before and after: a file made from
 * what was read before a page was hidden is never written over the one
 * made after (see Store::acquire() and Sitemaps::fresh()).
 */
final class Visibility {

	/** The number raised each time a page is hidden. */
	const EPOCH = 'seosonar_hidden_epoch';

	/** Which content types were public at the last save of the settings. */
	const TYPES = 'seosonar_public_types';

	/**
	 * Pages already announced in this request.
	 *
	 * @var array<int,bool>
	 */
	private static $told = array();

	/**
	 * Pages as they were before the save that is running.
	 *
	 * @var array<int,\WP_Post>
	 */
	private static $before = array();

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'pre_post_update', array( __CLASS__, 'remember' ), 1, 1 );
		add_action( 'transition_post_status', array( __CLASS__, 'status' ), 20, 3 );
		add_action( 'post_updated', array( __CLASS__, 'updated' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'remember' ), 1, 1 );
		add_action( 'deleted_post', array( __CLASS__, 'deleted' ), 5, 2 );
		add_action( 'seosonar_meta_changed', array( __CLASS__, 'meta' ), 5, 2 );
		add_action( 'seosonar_settings_updated', array( __CLASS__, 'settings' ), 1, 0 );
	}

	/**
	 * The number as the database holds it now.
	 */
	public static function epoch(): int {
		$now = Store::read_now( self::EPOCH );
		return is_numeric( $now ) ? (int) $now : 0;
	}

	/**
	 * Lets go of everything this process remembers about pages and
	 * settings (1.3.4): what WordPress keeps in memory of the posts, of
	 * their fields and of its own queries, and what the plugin keeps of its
	 * settings. A build that starts again because a page was hidden by
	 * another request must read the site again, not its own memory of it:
	 * in that memory the page is still public.
	 */
	public static function forget(): void {
		Store::forget();
		Settings::flush();
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Of some pages, those that are public now, as the database itself
	 * says at this instant (1.3.4): published, without a password, and not
	 * kept out of search engines by their own rule. Asked past every
	 * memory of this process and of WordPress, just before something of
	 * these pages is written for the public or sent to another service.
	 *
	 * @param int[] $ids Post IDs.
	 * @return int[] The IDs that are public, in the order given.
	 */
	public static function public_now( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		$open = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- read uncached on purpose; $marks is a list of %d, one per ID.
			$found = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_status = 'publish' AND LENGTH(post_password) = 0 AND ID IN ({$marks})", array_merge( array( $wpdb->posts ), $chunk ) ) );
			$found = array_map( 'intval', is_array( $found ) ? $found : array() );
			if ( ! empty( $found ) ) {
				$marks = implode( ',', array_fill( 0, count( $found ), '%d' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, read uncached on purpose; $marks is a list of %d, one per ID.
				$kept_out = $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM %i WHERE object_type = 'post' AND robots LIKE %s AND object_id IN ({$marks})", array_merge( array( Installer::table(), $wpdb->esc_like( 'noindex' ) . '%' ), $found ) ) );
				$found    = array_diff( $found, array_map( 'intval', is_array( $kept_out ) ? $kept_out : array() ) );
			}
			foreach ( $found as $id ) {
				$open[ $id ] = true;
			}
		}
		return array_values( array_filter( $ids, static function ( $id ) use ( $open ) {
			return isset( $open[ $id ] );
		} ) );
	}

	/**
	 * Keeps a page as it is before it is saved or deleted: its address then
	 * is the one the public files carry.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function remember( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status && ! isset( self::$before[ (int) $post->ID ] ) ) {
			self::$before[ (int) $post->ID ] = clone $post;
		}
	}

	/**
	 * A published page that is no longer published.
	 *
	 * @param mixed $new  New status.
	 * @param mixed $old  Old status.
	 * @param mixed $post Page.
	 */
	public static function status( $new, $old, $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( 'publish' === $old && 'publish' !== $new ) {
			self::tell( $post );
		} elseif ( 'publish' === $new && 'publish' !== $old ) {
			// Public again: if it is hidden once more in this same request (an import, a command line), that is said again.
			unset( self::$told[ (int) $post->ID ], self::$before[ (int) $post->ID ] );
		}
	}

	/**
	 * A published page that has just been given a password.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $after   Page as saved.
	 * @param mixed $before  Page as it was.
	 */
	public static function updated( $post_id, $after, $before ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || 'publish' !== $after->post_status ) {
			return;
		}
		if ( '' === (string) $before->post_password && '' !== (string) $after->post_password ) {
			self::tell( $after );
		} elseif ( '' !== (string) $before->post_password && '' === (string) $after->post_password ) {
			unset( self::$told[ (int) $after->ID ], self::$before[ (int) $after->ID ] );
		}
	}

	/**
	 * A published page deleted for good, without passing by the trash.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Page as it was.
	 */
	public static function deleted( $post_id, $post = null ): void {
		$was = isset( self::$before[ (int) $post_id ] ) ? self::$before[ (int) $post_id ] : $post;
		if ( $was instanceof \WP_Post && 'publish' === $was->post_status ) {
			self::tell( $was );
		}
	}

	/**
	 * A page kept out of search engines: by its own rule, or (1.3.2) by
	 * the rule of its content type once its own no longer says otherwise.
	 *
	 * @param mixed $object_type post or term.
	 * @param mixed $object_id   Object ID.
	 */
	public static function meta( $object_type, $object_id ): void {
		if ( 'post' !== $object_type ) {
			return;
		}
		$post = get_post( (int) $object_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return;
		}
		$own = Meta_Store::get( 'post', (int) $post->ID );
		if ( isset( $own['robots']['index'] ) ) {
			if ( false === $own['robots']['index'] ) {
				self::tell( $post );
			} elseif ( '' === (string) $post->post_password ) {
				unset( self::$told[ (int) $post->ID ] );
			}
			return;
		}
		$context = Context::for_object( 'post', (int) $post->ID );
		$auto    = null === $context ? array() : Resolver::resolve( $context );
		if ( isset( $auto['robots']['value'] ) && is_array( $auto['robots']['value'] ) && empty( $auto['robots']['value']['index'] ) ) {
			self::tell( $post );
		}
	}

	/**
	 * The settings were saved: a content type that was public and no
	 * longer is (kept out of search engines, or taken out of the sitemaps)
	 * hides all its pages at once (1.3.2).
	 */
	public static function settings(): void {
		$now = array();
		foreach ( array_keys( Sitemaps::types() ) as $key ) {
			$now[ (string) $key ] = '' === Sitemaps::type_excluded( (string) $key );
		}
		$was = Store::get( self::TYPES, null );
		if ( $was !== $now ) {
			Store::set( self::TYPES, $now, false );
		}
		if ( ! is_array( $was ) ) {
			return;
		}
		foreach ( $was as $key => $public ) {
			if ( $public && empty( $now[ $key ] ) ) {
				self::tell_all();
				return;
			}
		}
	}

	/**
	 * The addresses a page had while it was public: as it was before the
	 * save that hides it, as it is now, and as it would be if published.
	 * The public files carry one of them.
	 *
	 * @param \WP_Post $post Page.
	 * @return string[] Addresses, each as WordPress gives it and as the public sees it.
	 */
	public static function addresses( \WP_Post $post ): array {
		// A page that is not published has no public address of its own: WordPress gives "?p=…" for it.
		$views = 'publish' === $post->post_status ? array( $post ) : array();
		if ( isset( self::$before[ (int) $post->ID ] ) ) {
			$views[] = self::$before[ (int) $post->ID ];
		}
		if ( 'publish' !== $post->post_status ) {
			$as_public              = clone $post;
			$as_public->post_status = 'publish';
			$views[]                = $as_public;
		}
		foreach ( $views as $i => $view ) {
			// WordPress adds this to the name of a page on its way to the trash, before it says the page is being saved.
			$name = (string) preg_replace( '/__trashed(-\d+)?$/', '', (string) $view->post_name );
			if ( $name !== (string) $view->post_name ) {
				$views[ $i ]            = clone $view;
				$views[ $i ]->post_name = $name;
			}
		}
		$out = array();
		foreach ( $views as $view ) {
			$url = get_permalink( $view );
			if ( is_string( $url ) && '' !== $url ) {
				$out[] = $url;
				$out[] = Resolver::public_url( $url );
			}
		}
		return array_values( array_unique( array_filter( $out, 'is_string' ) ) );
	}

	/**
	 * Fires the action, once per page and per request.
	 *
	 * @param \WP_Post $post Page.
	 */
	private static function tell( \WP_Post $post ): void {
		if ( isset( self::$told[ (int) $post->ID ] ) || wp_is_post_revision( $post ) ) {
			return;
		}
		self::$told[ (int) $post->ID ] = true;
		// Raised first: a file being built from what was read before this moment will not be written.
		Store::bump( self::EPOCH );
		/**
		 * Fires when a page that was public stops being so: unpublished,
		 * deleted, put behind a password, or kept out of search engines.
		 *
		 * @param \WP_Post|null $post Page; null when many pages are hidden at once (a setting changed).
		 */
		do_action( 'seosonar_page_hidden', $post );
	}

	/**
	 * Fires the action for "many pages at once", once per request.
	 */
	private static function tell_all(): void {
		if ( isset( self::$told[0] ) ) {
			return;
		}
		self::$told[0] = true;
		Store::bump( self::EPOCH );
		/** This action is documented in includes/Visibility.php */
		do_action( 'seosonar_page_hidden', null );
	}
}
