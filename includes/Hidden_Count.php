<?php
/**
 * One count for every way a person keeps pages out of search engines.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * The bulk editor and the spreadsheet import count the pages a person
 * keeps out of search engines and ask for a proof past a limit. Until
 * 1.3.6 every other way to write the same rule went uncounted: the SEO box
 * of a page, Quick Edit, the "Bulk Edit" of WordPress itself, the REST
 * route of an item. Thirty pages could leave Google in one request of
 * WordPress' own Bulk Edit, with no question asked.
 *
 * Every save a person makes of one item now goes through save() here. A
 * save that takes the item out of search engines is added to the same
 * count the bulk editor and the import use, in one move no other request
 * can share. Past the limit, without the proof, the item keeps the index
 * rule it had; its other fields are saved, and the person is told on the
 * next admin screen where to confirm.
 */
final class Hidden_Count {

	/** Store key, followed by the user ID: pages whose noindex was refused, to say so once. */
	const REFUSED = 'seosonar_hidden_refused_';

	/**
	 * Registers the notice.
	 */
	public static function init(): void {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * Saves what a person sent for one item.
	 *
	 * @param string $object_type "post" or "term".
	 * @param int    $object_id   Object ID.
	 * @param array  $raw         Fields, as Meta_Store::save() takes them.
	 * @param array  $nonce       Nonce action and nonce field of the request that carries the save, for the proof.
	 * @return array The stored row.
	 */
	public static function save( string $object_type, int $object_id, array $raw, array $nonce = array() ): array {
		if ( array_key_exists( 'robots', $raw ) ) {
			$clean  = Meta_Store::sanitize( array( 'robots' => $raw['robots'] ) );
			$robots = isset( $clean['robots'] ) && is_array( $clean['robots'] ) ? $clean['robots'] : array();
			$stored = Meta_Store::fresh( $object_type, $object_id )['robots'];
			if ( self::hides( $object_type, $object_id, $stored, $robots ) && ! self::counted( 1, self::type_key( $object_type, $object_id ), $nonce ) ) {
				// Refused: the index rule stays as it is stored; the other robots rules of this save are kept.
				unset( $robots['index'] );
				if ( isset( $stored['index'] ) ) {
					$robots['index'] = (bool) $stored['index'];
				}
			}
			$raw['robots'] = $robots;
		}
		return Meta_Store::save( $object_type, $object_id, $raw );
	}

	/**
	 * Whether new robots rules take out of search engines an item that is
	 * in them by its stored rules: "noindex" on an item that did not say
	 * so, or the rule given back to a content type that is kept out by an
	 * item that said "index" of its own.
	 *
	 * @param string $object_type "post" or "term".
	 * @param int    $object_id   Object ID.
	 * @param array  $stored      Robots rules stored now.
	 * @param array  $robots      Robots rules about to be stored.
	 */
	private static function hides( string $object_type, int $object_id, array $stored, array $robots ): bool {
		$was_out = isset( $stored['index'] ) && false === $stored['index'];
		if ( isset( $robots['index'] ) ) {
			return false === $robots['index'] && ! $was_out;
		}
		if ( ! isset( $stored['index'] ) || true !== $stored['index'] ) {
			return false;
		}
		$type_key = self::type_key( $object_type, $object_id );
		return '' !== $type_key && ! Sitemaps::type_indexable( $type_key );
	}

	/**
	 * The key of the content type of an item ("post:page", "tax:category"), or empty.
	 *
	 * @param string $object_type "post" or "term".
	 * @param int    $object_id   Object ID.
	 */
	private static function type_key( string $object_type, int $object_id ): string {
		if ( 'term' === $object_type ) {
			$term = get_term( $object_id );
			return $term instanceof \WP_Term ? 'tax:' . $term->taxonomy : '';
		}
		$type = get_post_type( $object_id );
		return is_string( $type ) ? 'post:' . $type : '';
	}

	/**
	 * Adds pages to those the person kept out of search engines lately, and
	 * says whether they may be hidden: under the limit of the bulk editor,
	 * or with the proof it asks for, read under the nonce of the request
	 * that carries the save (1.11.8). No person (a background task) is not
	 * counted. A count that cannot be written refuses.
	 *
	 * The limit is the one of the bulk editor for that content type (1.3.7),
	 * not a fixed number: a type of a few pages has a lower one, so that it
	 * cannot be emptied from search engines here without the question the
	 * bulk editor would ask.
	 *
	 * @param int    $pages    Pages about to be hidden.
	 * @param string $type_key Key of their content type.
	 * @param array  $nonce    Nonce action and nonce field of the request, for the proof; none, no proof is read.
	 */
	private static function counted( int $pages, string $type_key = '', array $nonce = array() ): bool {
		$user = Visitor::person();
		if ( $user < 1 ) {
			return true;
		}
		$name = 'seosonar_bulk_hidden_' . $user;
		$all  = Store::bump_temp( $name, $pages, Admin\Bulk_Editor::NOINDEX_WINDOW );
		$kind  = '' !== $type_key ? Admin\Bulk_Editor::kind( $type_key ) : null;
		$limit = is_array( $kind ) ? Admin\Bulk_Editor::noindex_limit( $kind ) : Admin\Bulk_Editor::NOINDEX_LIMIT;
		// The proof is read by the guard under the nonce of the request that carries this save, which the guard checks itself (1.11.8).
		$proved = 2 === count( $nonce ) && is_string( $nonce[0] ) && is_string( $nonce[1] ) && Admin\Guard::passed( 'bulk_noindex', $nonce[0], $nonce[1] );
		if ( null !== $all && ( $all < $limit || $proved ) ) {
			return true;
		}
		if ( null !== $all ) {
			// Given back: what is refused is not hidden. If that cannot be written, the count stays too high, never too low.
			Store::bump_temp( $name, -$pages, Admin\Bulk_Editor::NOINDEX_WINDOW );
		}
		Store::bump_temp( self::REFUSED . $user, $pages, HOUR_IN_SECONDS );
		return false;
	}

	/**
	 * Says once, on the next admin screen, that pages were not hidden.
	 */
	public static function notice(): void {
		$user = (int) get_current_user_id();
		if ( $user < 1 ) {
			return;
		}
		$pages = (int) Store::get_temp( self::REFUSED . $user );
		if ( $pages < 1 ) {
			return;
		}
		Store::delete_temp( self::REFUSED . $user );
		$where = Roles::tools() ? __( 'To hide many pages at once, use SEOsonar, Bulk editor: it asks you to confirm first.', 'seosonar' ) : __( 'Wait a few minutes, or ask an administrator: hiding many pages at once is done in the bulk editor of SEOsonar, which asks to confirm first.', 'seosonar' );
		/* translators: %s: number of pages. */
		$text = sprintf( _n( '%s page was not kept out of search engines: you have hidden many pages in a few minutes.', '%s pages were not kept out of search engines: you have hidden many pages in a few minutes.', $pages, 'seosonar' ), number_format_i18n( $pages ) );
		echo '<div class="notice notice-warning is-dismissible"><p><strong>' . esc_html( $text ) . '</strong> ' . esc_html__( 'Their other SEO fields were saved.', 'seosonar' ) . ' ' . esc_html( $where ) . '</p></div>';
	}
}
