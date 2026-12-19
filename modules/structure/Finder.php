<?php
/**
 * Finds the pages no other page links to, and the key pages of the site.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Structure;

use SEOsonar\Installer;
use SEOsonar\Meta_Store;
use SEOsonar\Modules\Links\Scanner;
use SEOsonar\Modules\Links\Store as Links;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only: two lists built from what the site already keeps.
 */
final class Finder {

	/** Lines shown on one screen. */
	const PER_PAGE = 50;

	/** The most key pages listed. */
	const MAX_KEY = 500;

	/** A key page left alone for this many days is due for a look. */
	const STALE_DAYS = 183;

	/**
	 * Whether the links of the site were read: the scan of the links has
	 * run to its end at least once.
	 */
	public static function scanned(): bool {
		return class_exists( Links::class ) && Links::ready() && Scanner::state()['finished_at'] > 0;
	}

	/**
	 * The kinds of content looked at: those the scan of the links reads,
	 * with their names.
	 *
	 * @return array<string,string> Post type => name.
	 */
	public static function kinds(): array {
		$out = array();
		if ( ! class_exists( Links::class ) ) {
			return $out;
		}
		foreach ( Links::types()['post'] as $type ) {
			$object = get_post_type_object( $type );
			if ( $object && is_post_type_viewable( $object ) ) {
				$out[ $type ] = (string) $object->labels->name;
			}
		}
		return $out;
	}

	/**
	 * Pages that are reached another way than by a link in a text: the
	 * home page, the page of the posts, the pages of a shop that every
	 * theme links to, and what stands in a menu.
	 *
	 * @return int[]
	 */
	public static function reached(): array {
		global $wpdb;
		$ids = array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) );
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $page ) {
				$ids[] = (int) wc_get_page_id( $page );
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the menus of the site, read once for the screen.
		$menu = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT o.meta_value FROM {$wpdb->postmeta} o INNER JOIN {$wpdb->postmeta} t ON t.post_id = o.post_id AND t.meta_key = %s AND t.meta_value = %s INNER JOIN {$wpdb->posts} i ON i.ID = o.post_id AND i.post_type = %s AND i.post_status = %s WHERE o.meta_key = %s LIMIT 2000",
				'_menu_item_type',
				'post_type',
				'nav_menu_item',
				'publish',
				'_menu_item_object_id'
			)
		);
		foreach ( is_array( $menu ) ? $menu : array() as $id ) {
			$ids[] = (int) $id;
		}
		return array_values( array_unique( array_filter( $ids, static function ( $id ) { return $id > 0; } ) ) );
	}

	/**
	 * The end of the question shared by the list and its count.
	 *
	 * @param string $post_type Kind of content.
	 * @return array{0:string,1:array<int,mixed>} SQL from "FROM" on, and its values.
	 */
	private static function orphan_sql( string $post_type ): array {
		global $wpdb;
		$reached = self::reached();
		$not_in  = empty( $reached ) ? '' : ' AND p.ID NOT IN ( ' . implode( ', ', array_fill( 0, count( $reached ), '%d' ) ) . ' )';
		$sql     = "FROM {$wpdb->posts} p WHERE p.post_status = %s AND p.post_type = %s AND LENGTH(p.post_password) = %d"
			. ' AND NOT EXISTS ( SELECT 1 FROM %i l WHERE l.target_type = %s AND l.target_id = p.ID AND l.kind = %d AND l.scope = %d AND NOT ( l.source_type = %s AND l.source_id = p.ID ) )'
			. ' AND NOT EXISTS ( SELECT 1 FROM %i m WHERE m.object_type = %s AND m.object_id = p.ID AND m.robots LIKE %s )'
			. $not_in;
		$values  = array_merge(
			array( 'publish', $post_type, 0, Links::table(), 'post', Links::LINK, Links::INTERNAL, 'post', Installer::table(), 'post', $wpdb->esc_like( 'noindex' ) . '%' ),
			$reached
		);
		return array( $sql, $values );
	}

	/**
	 * How many published pages of a kind no other page links to.
	 *
	 * @param string $post_type Kind of content.
	 */
	public static function count_orphans( string $post_type ): int {
		global $wpdb;
		if ( ! self::scanned() || ! isset( self::kinds()[ $post_type ] ) ) {
			return 0;
		}
		list( $sql, $values ) = self::orphan_sql( $post_type );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- built above with placeholders only; read for the screen.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) ' . $sql, $values ) );
	}

	/**
	 * The published pages of a kind no other page links to, the last
	 * changed first. A page kept out of search engines, one behind a
	 * password and one reached by a menu are not listed.
	 *
	 * @param string $post_type Kind of content.
	 * @param int    $page      Page of the list, from 1.
	 * @return array<int,array{id:int,title:string,modified:string}>
	 */
	public static function orphans( string $post_type, int $page = 1 ): array {
		global $wpdb;
		if ( ! self::scanned() || ! isset( self::kinds()[ $post_type ] ) ) {
			return array();
		}
		list( $sql, $values ) = self::orphan_sql( $post_type );
		$values[]             = self::PER_PAGE;
		$values[]             = ( max( 1, $page ) - 1 ) * self::PER_PAGE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- built above with placeholders only; read for the screen.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID, p.post_title, p.post_modified_gmt ' . $sql . ' ORDER BY p.post_modified_gmt DESC, p.ID DESC LIMIT %d OFFSET %d', $values ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'       => (int) $row['ID'],
				'title'    => (string) $row['post_title'],
				'modified' => (string) $row['post_modified_gmt'],
			);
		}
		return $out;
	}

	/**
	 * The IDs of the pages marked as key pages of the site.
	 *
	 * @param mixed $ids IDs given so far (this is also a filter).
	 * @return int[]
	 */
	public static function key_ids( $ids = array() ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; LIKE only narrows the search, the stored value decides below.
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT object_id, extra FROM %i WHERE object_type = %s AND extra LIKE %s ORDER BY object_id ASC LIMIT %d',
				Installer::table(),
				'post',
				'%' . $wpdb->esc_like( '"' . Meta_Store::CORNERSTONE . '"' ) . '%',
				self::MAX_KEY
			),
			ARRAY_A
		);
		$found = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$extra = json_decode( (string) $row['extra'], true );
			if ( Meta_Store::cornerstone( array( 'extra' => $extra ) ) ) {
				$found[] = (int) $row['object_id'];
			}
		}
		return array_values( array_unique( array_merge( is_array( $ids ) ? array_map( 'intval', $ids ) : array(), $found ) ) );
	}

	/** How many pages the workshop of a key page reads at most. */
	const MAX_MENTIONS = 40;

	/** From how many pages linking to it a key page is well supported. */
	const ENOUGH_LINKS = 3;

	/**
	 * The workshop of a key page (1.0.15): the words it is known by, the
	 * published pages whose text holds those words, and for each whether it
	 * already links to the key page. Only reads; null when the page is not a
	 * published key page.
	 *
	 * @param int $id Post ID.
	 * @return array{id:int,title:string,phrase:string,from_title:bool,url:string,days:int,stale:bool,incoming:?int,linking:array,missing:array}|null
	 */
	public static function workshop( int $id ): ?array {
		global $wpdb;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! in_array( $id, self::key_ids(), true ) ) {
			return null;
		}
		$stored     = Meta_Store::get( 'post', $id );
		$keyphrase  = isset( $stored['extra']['keyphrase'] ) && is_scalar( $stored['extra']['keyphrase'] ) ? \SEOsonar\Settings::clean_text( (string) $stored['extra']['keyphrase'], 120 ) : '';
		$title      = \SEOsonar\Settings::clean_text( (string) $post->post_title, 200 );
		$phrase     = '' !== $keyphrase ? $keyphrase : $title;
		$changed    = strtotime( $post->post_modified_gmt . ' UTC' );
		$days       = false === $changed ? 0 : max( 0, (int) floor( ( time() - $changed ) / DAY_IN_SECONDS ) );
		$has_linker = class_exists( '\SEOsonar\Modules\Linking\Suggest' );
		$url        = (string) get_permalink( $post );
		$out        = array(
			'id'         => $id,
			'title'      => $title,
			'phrase'     => $phrase,
			'from_title' => '' === $keyphrase,
			'url'        => $url,
			'days'       => $days,
			'stale'      => $days >= self::stale_days(),
			'incoming'   => $has_linker ? \SEOsonar\Modules\Linking\Suggest::incoming( 'post', $id ) : null,
			'linking'    => array(),
			'missing'    => array(),
		);
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $object ) {
			if ( 'attachment' !== $object->name && is_post_type_viewable( $object ) ) {
				$types[] = $object->name;
			}
		}
		if ( '' === $phrase || empty( $types ) ) {
			return $out;
		}
		// The address of the key page as a link to it is written in a text, read the way the links of a text are read.
		$target = $has_linker ? \SEOsonar\Modules\Linking\Suggest::links( '<a href="' . esc_url( $url ) . '">x</a>' )['paths'] : array();
		$target = isset( $target[0] ) ? (string) $target[0] : '';
		$in     = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- read once, on a screen a person opens; $in is a list of %s placeholders, one per content type, and every value goes through a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND LENGTH(post_password) = 0 AND ID <> %d AND post_type IN ({$in}) AND post_content LIKE %s ORDER BY post_modified_gmt DESC LIMIT %d", array_merge( array( $id ), $types, array( '%' . $wpdb->esc_like( $phrase ) . '%', self::MAX_MENTIONS ) ) ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( (string) $row['post_content'] ), true ) ) );
			$at   = function_exists( 'mb_stripos' ) ? mb_stripos( $text, $phrase ) : stripos( $text, $phrase );
			if ( false === $at ) {
				continue; // The words were in the markup only (an address, an attribute): not a mention a reader sees.
			}
			$from    = max( 0, (int) $at - 70 );
			$length  = ( function_exists( 'mb_strlen' ) ? mb_strlen( $phrase ) : strlen( $phrase ) ) + 140;
			$snippet = function_exists( 'mb_substr' ) ? mb_substr( $text, $from, $length ) : substr( $text, $from, $length );
			$kind    = get_post_type_object( (string) $row['post_type'] );
			$links   = '' !== $target ? in_array( $target, \SEOsonar\Modules\Linking\Suggest::links( (string) $row['post_content'] )['paths'], true ) : ( false !== strpos( (string) $row['post_content'], (string) wp_parse_url( $url, PHP_URL_PATH ) ) && '/' !== (string) wp_parse_url( $url, PHP_URL_PATH ) );
			$line    = array(
				'id'      => (int) $row['ID'],
				'title'   => \SEOsonar\Tokens::plain( (string) $row['post_title'] ),
				'kind'    => $kind ? (string) $kind->labels->singular_name : (string) $row['post_type'],
				'snippet' => ( $from > 0 ? '…' : '' ) . trim( $snippet ) . '…',
			);
			if ( $links ) {
				$out['linking'][] = $line;
			} else {
				$out['missing'][] = $line;
			}
		}
		return $out;
	}

	/**
	 * After how many days without a change a key page is due for a look.
	 */
	public static function stale_days(): int {
		/**
		 * Filters the number of days after which a key page that was not
		 * changed is marked "to update".
		 *
		 * @param int $days Days; 183 (six months) by default.
		 */
		$days = apply_filters( 'seosonar_cornerstone_stale_days', self::STALE_DAYS );
		return is_numeric( $days ) ? max( 1, min( 3650, (int) $days ) ) : self::STALE_DAYS;
	}

	/**
	 * The key pages that are online, with what to do about each: the
	 * ones to update first, then the ones no page links to.
	 *
	 * @return array<int,array{id:int,title:string,kind:string,days:int,stale:bool,incoming:?int}>
	 */
	public static function key_pages(): array {
		$out   = array();
		$limit = self::stale_days();
		$now   = time();
		foreach ( self::key_ids() as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
				continue;
			}
			$kind     = get_post_type_object( $post->post_type );
			$changed  = strtotime( $post->post_modified_gmt . ' UTC' );
			$days     = false === $changed ? 0 : max( 0, (int) floor( ( $now - $changed ) / DAY_IN_SECONDS ) );
			$incoming = class_exists( '\SEOsonar\Modules\Linking\Suggest' ) ? \SEOsonar\Modules\Linking\Suggest::incoming( 'post', $id ) : null;
			$out[]    = array(
				'id'       => $id,
				'title'    => (string) $post->post_title,
				'kind'     => $kind ? (string) $kind->labels->singular_name : (string) $post->post_type,
				'days'     => $days,
				'stale'    => $days >= $limit,
				'incoming' => $incoming,
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return array( (int) $b['stale'], (int) ( 0 === $b['incoming'] ), $b['days'] ) <=> array( (int) $a['stale'], (int) ( 0 === $a['incoming'] ), $a['days'] );
			}
		);
		return $out;
	}
}
