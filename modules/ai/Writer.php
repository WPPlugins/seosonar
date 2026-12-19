<?php
/**
 * AI writer: titles and descriptions for many pages at once.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\AI;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Context;
use SEOsonar\Installer;
use SEOsonar\Meta_Store;
use SEOsonar\Panel;
use SEOsonar\Resolver;
use SEOsonar\Roles;
use SEOsonar\Settings;
use SEOsonar\Store;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * The screen that lists the pages of one kind (products, posts, categories)
 * and asks the AI service for a title and a description for each.
 *
 * Three rules hold everywhere in this class:
 *
 * 1. The service writes from what the page says about itself: its name,
 *    its text, and for a product its brand, SKU, category and attributes.
 *    A page that says too little is not guessed at: a keyword is asked for.
 * 2. What the service answers is a proposal. It waits, on this site, until
 *    a person accepts it, changes it or throws it away. Nothing reaches a
 *    public page by itself.
 * 3. A person can only write for, and save to, an item they may edit.
 *
 * An image is only ever proposed among the images of the media library.
 */
final class Writer {

	const SLUG   = 'seosonar-ai-writer';
	const NONCE  = 'seosonar_ai_writer';
	const ROWS   = 'seosonar_ai_writer_rows';
	const IDS    = 'seosonar_ai_writer_ids';
	const WRITE  = 'seosonar_ai_writer_write';
	const APPLY  = 'seosonar_ai_writer_apply';
	const DROP   = 'seosonar_ai_writer_drop';
	const IMAGES = 'seosonar_ai_writer_images';
	const IMAGE  = 'seosonar_ai_writer_image';

	/**
	 * Pages shown at once.
	 */
	const PER_PAGE = 20;

	/**
	 * Most pages one run goes through.
	 */
	const MAX_IDS = 20000;

	/**
	 * Most requests one user may send to the service in a minute.
	 */
	const PER_MINUTE = 30;

	/**
	 * Start of the name a proposal is kept under, and how long it waits.
	 */
	const DRAFT      = 'aidraft/';
	const DRAFT_LIFE = 2592000; // 30 days.

	/**
	 * Under this many characters of text, and with no brand, SKU or
	 * attribute, a page says too little to be written about.
	 */
	const THIN = 120;

	const FIELDS = array( 'title', 'description' );

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_admin_pages', array( __CLASS__, 'pages' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
		foreach ( array(
			self::ROWS   => 'ajax_rows',
			self::IDS    => 'ajax_ids',
			self::WRITE  => 'ajax_write',
			self::APPLY  => 'ajax_apply',
			self::DROP   => 'ajax_drop',
			self::IMAGES => 'ajax_images',
			self::IMAGE  => 'ajax_image',
		) as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Adds the screen to the tools.
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( ! is_array( $pages ) || ! Setup::enabled() ) {
			return $pages;
		}
		$pages[ self::SLUG ] = array(
			'title'    => __( 'AI writer', 'seosonar' ),
			'callback' => array( __CLASS__, 'page' ),
			'form'     => false,
			'order'    => 62,
			'group'    => 'tools',
		);
		return $pages;
	}

	/**
	 * Loads the script of the screen, on the screen only.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function assets( $hook ): void {
		if ( is_string( $hook ) && false !== strpos( $hook, self::SLUG ) ) {
			wp_enqueue_script( 'seosonar-ai-writer', SEOSONAR_URL . 'modules/ai/writer.js', array(), SEOSONAR_VERSION, true );
		}
	}

	/*
	 * Kinds of pages.
	 */

	/**
	 * The kinds of pages the writer works on: every public content type
	 * and every public taxonomy.
	 *
	 * @return array<string,string> Kind (post:product, tax:category) => label.
	 */
	public static function kinds(): array {
		$out = array();
		foreach ( Settings::type_keys() as $key => $label ) {
			if ( is_string( $key ) && 1 === preg_match( '/^(post|tax):[a-z0-9_\-]{1,32}$/', $key ) && 'post:attachment' !== $key ) {
				$out[ $key ] = is_scalar( $label ) ? (string) $label : $key;
			}
		}
		return $out;
	}

	/**
	 * Reads a kind.
	 *
	 * @param mixed $raw Kind as received.
	 * @return array{key:string,object_type:string,name:string}|null Null when it is not one of the site.
	 */
	public static function kind( $raw ): ?array {
		$key = is_string( $raw ) ? $raw : '';
		if ( '' === $key || ! isset( self::kinds()[ $key ] ) ) {
			return null;
		}
		list( $family, $name ) = explode( ':', $key, 2 );
		return array(
			'key'         => $key,
			'object_type' => 'post' === $family ? 'post' : 'term',
			'name'        => $name,
		);
	}

	/**
	 * Whether an item is a published page of a kind.
	 *
	 * @param array $kind Kind, from kind().
	 * @param int   $id   Object ID.
	 */
	public static function exists( array $kind, int $id ): bool {
		if ( $id < 1 ) {
			return false;
		}
		if ( 'post' === $kind['object_type'] ) {
			$post = get_post( $id );
			// A page behind a password is never part of a run (1.3.2): a run sends the text of each page to the service chosen by the owner.
			return $post instanceof \WP_Post && $post->post_type === $kind['name'] && 'publish' === $post->post_status && '' === (string) $post->post_password;
		}
		$term = get_term( $id, $kind['name'] );
		return $term instanceof \WP_Term;
	}

	/**
	 * The fields asked for: the title, the description, or both.
	 *
	 * @param mixed $raw Fields as received.
	 * @return string[] Both when none is named.
	 */
	public static function fields( $raw ): array {
		$out = array_values( array_intersect( self::FIELDS, is_array( $raw ) ? array_filter( $raw, 'is_string' ) : array() ) );
		return empty( $out ) ? self::FIELDS : $out;
	}

	/*
	 * Proposals.
	 */

	/**
	 * Name a proposal is kept under.
	 *
	 * @param array $kind Kind.
	 * @param int   $id   Object ID.
	 */
	private static function draft_name( array $kind, int $id ): string {
		return self::DRAFT . $kind['key'] . '/' . $id;
	}

	/**
	 * The proposal that waits for an item.
	 *
	 * @param array $kind Kind.
	 * @param int   $id   Object ID.
	 * @return array{title:string,description:string,keyphrase:string}|null
	 */
	public static function draft( array $kind, int $id ): ?array {
		$kept = Store::get_temp( self::draft_name( $kind, $id ) );
		if ( ! is_array( $kept ) ) {
			return null;
		}
		$draft = array(
			'title'       => isset( $kept['title'] ) ? Settings::clean_text( $kept['title'], Generator::LIMITS['title'] ) : '',
			'description' => isset( $kept['description'] ) ? Settings::clean_text( $kept['description'], Generator::LIMITS['description'] ) : '',
			'keyphrase'   => isset( $kept['keyphrase'] ) ? Settings::clean_text( $kept['keyphrase'], Generator::LIMITS['keyphrase'] ) : '',
		);
		// The texts the page would be shared with, proposed along (1.3.0).
		foreach ( Generator::SOCIAL as $key ) {
			$draft[ $key ] = isset( $kept[ $key ] ) ? Settings::clean_text( $kept[ $key ], Generator::LIMITS[ $key ] ) : '';
		}
		return '' === $draft['title'] && '' === $draft['description'] ? null : $draft;
	}

	/**
	 * Puts the social texts of a proposal among the values of a page, where
	 * the page has none of its own: a text someone typed is never replaced.
	 *
	 * @param array $extra  The small values of the page, as stored.
	 * @param array $social social_title and social_description proposed.
	 * @return array|null The values to save, or null when nothing changes.
	 */
	public static function social_into( array $extra, array $social ): ?array {
		$changed = false;
		foreach ( Generator::SOCIAL as $key ) {
			$text = isset( $social[ $key ] ) ? Settings::clean_text( $social[ $key ], Generator::LIMITS[ $key ] ) : '';
			if ( '' !== $text && ( ! isset( $extra[ $key ] ) || '' === trim( (string) $extra[ $key ] ) ) ) {
				$extra[ $key ] = $text;
				$changed       = true;
			}
		}
		return $changed ? $extra : null;
	}

	/**
	 * Keeps a proposal until it is accepted or thrown away.
	 *
	 * @param array $kind  Kind.
	 * @param int   $id    Object ID.
	 * @param array $draft Title, description, keyphrase.
	 */
	public static function keep( array $kind, int $id, array $draft ): void {
		Store::set_temp( self::draft_name( $kind, $id ), $draft, self::DRAFT_LIFE );
	}

	/**
	 * Throws a proposal away.
	 *
	 * @param array $kind Kind.
	 * @param int   $id   Object ID.
	 */
	public static function forget( array $kind, int $id ): void {
		Store::delete_temp( self::draft_name( $kind, $id ) );
	}

	/*
	 * Lists.
	 */

	/**
	 * The pages of a kind, by ID.
	 *
	 * @param array    $kind   Kind.
	 * @param string   $which  missing (no title or description of their own), all, or drafts (a proposal waits).
	 * @param string[] $fields Fields looked at when $which is missing.
	 * @param int      $limit  Most IDs returned.
	 * @param int      $offset IDs skipped.
	 * @return array{ids:int[],total:int}
	 */
	public static function ids( array $kind, string $which, array $fields, int $limit, int $offset = 0 ): array {
		global $wpdb;

		$limit  = max( 1, min( self::MAX_IDS, $limit ) );
		$offset = max( 0, $offset );

		if ( 'drafts' === $which ) {
			$all = Store::temp_numbers( self::DRAFT . $kind['key'] . '/', self::MAX_IDS );
			return array(
				'ids'   => array_slice( $all, $offset, $limit ),
				'total' => count( $all ),
			);
		}

		$missing = '';
		if ( 'missing' === $which ) {
			$empty = array();
			foreach ( self::fields( $fields ) as $field ) {
				$empty[] = 'title' === $field ? "m.title = ''" : "m.description = ''";
			}
			$missing = ' AND ( m.object_id IS NULL OR ' . implode( ' OR ', $empty ) . ' )';
		}

		if ( 'post' === $kind['object_type'] ) {
			$id   = 'p.ID';
			$from = "FROM {$wpdb->posts} p LEFT JOIN %i m ON m.object_type = 'post' AND m.object_id = p.ID WHERE p.post_type = %s AND p.post_status = 'publish' AND LENGTH(p.post_password) = 0" . $missing;
		} else {
			$id   = 'p.term_id';
			$from = "FROM {$wpdb->term_taxonomy} p LEFT JOIN %i m ON m.object_type = 'term' AND m.object_id = p.term_id WHERE p.taxonomy = %s" . $missing;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the parts put in the text are written above, never received; a list read once for a screen.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$from}", Installer::table(), $kind['name'] ) );
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT {$id} {$from} ORDER BY {$id} ASC LIMIT %d OFFSET %d", Installer::table(), $kind['name'], $limit, $offset ) );
		// phpcs:enable

		return array(
			'ids'   => array_values( array_filter( array_map( 'intval', is_array( $found ) ? $found : array() ) ) ),
			'total' => $total,
		);
	}

	/**
	 * Whether a page says too little about itself to be written about
	 * without a keyword: almost no text, and no brand, SKU or attribute.
	 *
	 * @param Context $context The page.
	 */
	public static function thin( Context $context ): bool {
		$object = $context->object;
		$text   = '';
		if ( $object instanceof \WP_Post ) {
			$text = (string) $object->post_excerpt . ' ' . strip_shortcodes( \SEOsonar\Content::html( $object ) );
		} elseif ( $object instanceof \WP_Term ) {
			$text = (string) $object->description;
		}
		$plain = Tokens::plain( Panel::without_code( mb_substr( $text, 0, 8000 ) ) );
		if ( mb_strlen( $plain ) >= self::THIN ) {
			return false;
		}
		foreach ( array( 'brand', 'sku' ) as $token ) {
			if ( '' !== Tokens::plain( Tokens::value( $token, $context ) ) ) {
				return false;
			}
		}
		return '' === Generator::attributes( $context );
	}

	/**
	 * What the screen shows of one item.
	 *
	 * @param array $kind Kind.
	 * @param int   $id   Object ID.
	 * @return array|null Null when the item is not a page of that kind.
	 */
	public static function row( array $kind, int $id ): ?array {
		if ( ! self::exists( $kind, $id ) ) {
			return null;
		}
		$context = Context::for_object( $kind['object_type'], $id );
		if ( null === $context ) {
			return null;
		}
		$object   = $context->object;
		$resolved = Resolver::resolve( $context );
		$stored   = Meta_Store::get( $kind['object_type'], $id );

		$image = null;
		if ( $object instanceof \WP_Post && post_type_supports( $object->post_type, 'thumbnail' ) ) {
			$thumb = (int) get_post_thumbnail_id( $id );
			$url   = $thumb > 0 ? wp_get_attachment_image_url( $thumb, 'thumbnail' ) : '';
			$image = array(
				'has'   => $thumb > 0 && is_string( $url ) && '' !== $url,
				'thumb' => is_string( $url ) ? $url : '',
			);
		}

		if ( $object instanceof \WP_Post ) {
			$name = (string) $object->post_title;
			$edit = get_edit_post_link( $id, 'raw' );
		} else {
			$name = $object instanceof \WP_Term ? (string) $object->name : '';
			$edit = get_edit_term_link( $id, $kind['name'] );
		}

		return array(
			'id'        => $id,
			'name'      => Tokens::plain( $name ),
			'edit'      => is_string( $edit ) ? $edit : '',
			'sku'       => Tokens::plain( Tokens::value( 'sku', $context ) ),
			'brand'     => Tokens::plain( Tokens::value( 'brand', $context ) ),
			'now'       => array(
				'title'           => isset( $resolved['title']['value'] ) ? (string) $resolved['title']['value'] : '',
				'description'     => isset( $resolved['description']['value'] ) ? (string) $resolved['description']['value'] : '',
				'own_title'       => '' !== $stored['title'],
				'own_description' => '' !== $stored['description'],
			),
			'keyphrase' => isset( $stored['extra']['keyphrase'] ) && is_scalar( $stored['extra']['keyphrase'] ) ? (string) $stored['extra']['keyphrase'] : '',
			'thin'      => self::thin( $context ),
			'draft'     => self::draft( $kind, $id ),
			'image'     => $image,
			'may'       => Generator::may( $kind['object_type'], $id ),
		);
	}

	/**
	 * The name of another page that already has exactly this title of its
	 * own: two pages with one title compete in search results.
	 *
	 * @param string $object_type post or term.
	 * @param int    $id          Object ID of the page asked about.
	 * @param string $title       Title.
	 * @return string Empty when no other page has it.
	 */
	public static function same_title( string $object_type, int $id, string $title ): string {
		global $wpdb;
		if ( '' === $title ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table; asked once, for one proposal.
		$other = $wpdb->get_row( $wpdb->prepare( 'SELECT object_type, object_id FROM %i WHERE title = %s AND NOT ( object_type = %s AND object_id = %d ) LIMIT 1', Installer::table(), $title, $object_type, $id ), ARRAY_A );
		if ( ! is_array( $other ) ) {
			return '';
		}
		$other_id = (int) $other['object_id'];
		if ( 'post' === $other['object_type'] ) {
			$post = get_post( $other_id );
			$name = $post instanceof \WP_Post ? (string) $post->post_title : '';
		} else {
			$term = 'term' === $other['object_type'] ? get_term( $other_id ) : null;
			$name = $term instanceof \WP_Term ? (string) $term->name : '';
		}
		$name = Tokens::plain( $name );
		/* translators: %d: ID of a page. */
		return '' !== $name ? $name : sprintf( __( 'page %d', 'seosonar' ), $other_id );
	}

	/*
	 * Images.
	 */

	/**
	 * The words of a name that can be looked for: three letters or more,
	 * the first five.
	 *
	 * @param string $name Name of a page.
	 * @return string[]
	 */
	public static function words( string $name ): array {
		$parts = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( Tokens::plain( $name ) ) );
		$out   = array();
		foreach ( is_array( $parts ) ? $parts : array() as $part ) {
			if ( mb_strlen( $part ) >= 3 && ! in_array( $part, $out, true ) ) {
				$out[] = $part;
			}
		}
		return array_slice( $out, 0, 5 );
	}

	/**
	 * Images of the media library that look like they belong to a page:
	 * first those whose file or title carries its SKU, then those whose
	 * title carries every word of its name. Three at most. Nothing is
	 * made up and nothing comes from outside the site.
	 *
	 * @param \WP_Post $post    The page.
	 * @param Context  $context Its context.
	 * @return array<int,array{id:int,thumb:string,name:string,why:string}>
	 */
	public static function image_candidates( \WP_Post $post, Context $context ): array {
		global $wpdb;

		$found   = array();
		$current = (int) get_post_thumbnail_id( $post->ID );
		$sku     = Tokens::plain( Tokens::value( 'sku', $context ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- asked on a click, for one page; every value goes through prepare().
		if ( mb_strlen( $sku ) >= 4 ) {
			$like = '%' . $wpdb->esc_like( $sku ) . '%';
			$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file' WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND ( f.meta_value LIKE %s OR p.post_title LIKE %s ) ORDER BY p.ID DESC LIMIT 6", 'image/%', $like, $like ) );
			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				$found[ (int) $id ] = 'sku';
			}
		}

		$words = self::words( (string) $post->post_title );
		if ( count( $found ) < 3 && count( $words ) >= 2 ) {
			$where = '';
			$args  = array( 'image/%' );
			foreach ( $words as $word ) {
				$where .= ' AND p.post_title LIKE %s';
				$args[] = '%' . $wpdb->esc_like( $word ) . '%';
			}
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is written just above: the same fixed words once per word of the title, each word going through a placeholder.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s{$where} ORDER BY p.ID DESC LIMIT 6", $args ) );
			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				if ( ! isset( $found[ (int) $id ] ) ) {
					$found[ (int) $id ] = 'name';
				}
			}
		}
		// phpcs:enable

		$out = array();
		foreach ( $found as $id => $why ) {
			if ( count( $out ) >= 3 ) {
				break;
			}
			if ( $id === $current || ! wp_attachment_is_image( $id ) ) {
				continue;
			}
			$thumb = wp_get_attachment_image_url( $id, 'thumbnail' );
			if ( ! is_string( $thumb ) || '' === $thumb ) {
				continue;
			}
			$out[] = array(
				'id'    => $id,
				'thumb' => $thumb,
				'name'  => Tokens::plain( (string) get_the_title( $id ) ),
				'why'   => $why,
			);
		}
		return $out;
	}

	/*
	 * Requests of the screen.
	 */

	/**
	 * Stops a request that does not come from the screen, or from a
	 * person who may not use it, and reads the kind it is about.
	 *
	 * @return array{key:string,object_type:string,name:string}
	 */
	private static function guard(): array {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! Roles::settings() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		$kind = self::kind( isset( $_POST['kind'] ) ? sanitize_text_field( wp_unslash( $_POST['kind'] ) ) : '' );
		if ( null === $kind ) {
			wp_send_json_error( array( 'message' => __( 'Choose a kind of page first.', 'seosonar' ) ), 400 );
		}
		return $kind;
	}

	/**
	 * Reads the item a request is about, and stops when the person may
	 * not edit that very item.
	 *
	 * @param array $kind Kind.
	 */
	private static function item( array $kind ): int {
		$id = self::number( 'id' );
		if ( ! self::exists( $kind, $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'seosonar' ) ), 404 );
		}
		if ( ! Generator::may( $kind['object_type'], $id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		return $id;
	}

	/**
	 * A whole number of a request. Anything that is not one number counts for nothing.
	 *
	 * @param string $name Field name.
	 */
	private static function number( string $name ): int {
		check_ajax_referer( self::NONCE, 'nonce' );
		return isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ? absint( wp_unslash( $_POST[ $name ] ) ) : 0;
	}

	/**
	 * A text of a request, cleaned and cut.
	 *
	 * @param string $name Field name.
	 * @param int    $max  Longest text kept.
	 */
	private static function text( string $name, int $max ): string {
		check_ajax_referer( self::NONCE, 'nonce' );
		return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? Settings::clean_text( wp_strip_all_tags( wp_unslash( $_POST[ $name ] ) ), $max ) : '';
	}

	/**
	 * What a list request asks for.
	 *
	 * @return array{which:string,fields:string[]}
	 */
	private static function asked(): array {
		check_ajax_referer( self::NONCE, 'nonce' );
		$which  = isset( $_POST['which'] ) ? sanitize_key( wp_unslash( $_POST['which'] ) ) : 'missing';
		$fields = isset( $_POST['fields'] ) && is_array( $_POST['fields'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['fields'] ) ) : array();
		return array(
			'which'  => in_array( $which, array( 'missing', 'all', 'drafts' ), true ) ? $which : 'missing',
			'fields' => self::fields( $fields ),
		);
	}

	/**
	 * Keeps one user from sending more requests to the service in a minute
	 * than a run needs.
	 */
	private static function allowed(): bool {
		$key  = 'seosonar_ai_wr_' . (int) get_current_user_id() . '_' . (int) floor( time() / 60 );
		// Counted in one move (1.3.2): requests sent at the same instant cannot share a count. Not counted, not allowed.
		$sent = Store::bump_temp( $key, 1, 120 );
		return null !== $sent && $sent <= self::PER_MINUTE;
	}

	/**
	 * One screen of pages.
	 */
	public static function ajax_rows(): void {
		$kind  = self::guard();
		$asked = self::asked();
		$page  = max( 1, min( 100000, self::number( 'page' ) ) );

		$list = self::ids( $kind, $asked['which'], $asked['fields'], self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$rows = array();
		foreach ( $list['ids'] as $id ) {
			$row = self::row( $kind, $id );
			if ( null !== $row ) {
				$rows[] = $row;
			} elseif ( 'drafts' === $asked['which'] ) {
				// The page is gone: its proposal has nowhere to go.
				self::forget( $kind, $id );
			}
		}

		$limits = Generator::limits( $kind['key'] );
		wp_send_json_success(
			array(
				'rows'   => $rows,
				'total'  => $list['total'],
				'page'   => $page,
				'pages'  => (int) max( 1, ceil( $list['total'] / self::PER_PAGE ) ),
				'limits' => array(
					'title'       => $limits['title'],
					'description' => $limits['description'],
				),
			)
		);
	}

	/**
	 * Every page a run over "all the pages found" goes through.
	 */
	public static function ajax_ids(): void {
		$kind  = self::guard();
		$asked = self::asked();
		$list  = self::ids( $kind, 'drafts' === $asked['which'] ? 'missing' : $asked['which'], $asked['fields'], self::MAX_IDS );

		// A page whose proposal already waits is not written for again: a run that was stopped goes on where it stopped, and nothing is billed twice.
		$ids = array_values( array_diff( $list['ids'], Store::temp_numbers( self::DRAFT . $kind['key'] . '/', self::MAX_IDS ) ) );
		wp_send_json_success(
			array(
				'ids'     => $ids,
				'total'   => count( $ids ),
				'waiting' => count( $list['ids'] ) - count( $ids ),
			)
		);
	}

	/**
	 * Asks the service for a proposal for one page, and keeps it.
	 */
	public static function ajax_write(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$kind = self::guard();
		$id   = self::item( $kind );

		if ( ! Generator::ready() ) {
			wp_send_json_error( array( 'message' => __( 'The AI generator is not set up: choose a service and save its key in SEOsonar → AI generator.', 'seosonar' ) ), 400 );
		}

		$context = Context::for_object( $kind['object_type'], $id );
		if ( null === $context ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'seosonar' ) ), 404 );
		}

		$stored    = Meta_Store::get( $kind['object_type'], $id );
		$keyphrase = isset( $stored['extra']['keyphrase'] ) && is_scalar( $stored['extra']['keyphrase'] ) ? Settings::clean_text( $stored['extra']['keyphrase'], Generator::LIMITS['keyphrase'] ) : '';
		if ( isset( $_POST['keyphrase'] ) ) {
			$keyphrase = self::text( 'keyphrase', Generator::LIMITS['keyphrase'] );
		}

		// Too little to write from: a keyword is asked for, nothing is guessed and nothing is billed.
		if ( '' === $keyphrase && self::thin( $context ) ) {
			wp_send_json_error(
				array(
					'code'    => 'keyword',
					'message' => __( 'This page says too little about itself. Type a keyword for it, then write again.', 'seosonar' ),
				),
				409
			);
		}
		if ( ! self::allowed() ) {
			wp_send_json_error(
				array(
					'code'    => 'wait',
					'message' => __( 'Too many requests in a row. Wait a minute and try again.', 'seosonar' ),
				),
				429
			);
		}

		$fields   = self::asked()['fields'];
		$settings = Setup::settings();
		$provider = (string) $settings['provider'];

		// The service's own error text can name the account behind the key: for those who manage the site only.
		$answer = Providers::ask( $provider, Generator::model( $settings ), Setup::key( $provider ), Generator::prompt( $context, Generator::with_social( $fields, $settings ), $keyphrase ), 1200, current_user_can( 'manage_options' ) );
		if ( $answer['input'] > 0 || $answer['output'] > 0 || $answer['ok'] ) {
			Setup::count( $answer['input'], $answer['output'] );
		}
		if ( ! $answer['ok'] ) {
			wp_send_json_error( array( 'message' => $answer['error'] ), 502 );
		}
		$suggestions = Generator::parse( $answer['text'], Generator::with_social( $fields, $settings ) );
		if ( empty( $suggestions ) || ( ! isset( $suggestions['title'] ) && ! isset( $suggestions['description'] ) ) ) {
			wp_send_json_error( array( 'message' => __( 'The answer of the service could not be read. Try again.', 'seosonar' ) ), 502 );
		}

		$draft = array(
			'title'       => isset( $suggestions['title'] ) ? $suggestions['title'] : '',
			'description' => isset( $suggestions['description'] ) ? $suggestions['description'] : '',
			'keyphrase'   => $keyphrase,
		);
		foreach ( Generator::SOCIAL as $key ) {
			$draft[ $key ] = isset( $suggestions[ $key ] ) ? $suggestions[ $key ] : '';
		}
		self::keep( $kind, $id, $draft );

		$images = array();
		$object = $context->object;
		if ( $object instanceof \WP_Post && post_type_supports( $object->post_type, 'thumbnail' ) && ! has_post_thumbnail( $id ) ) {
			$images = self::image_candidates( $object, $context );
		}

		wp_send_json_success(
			array(
				'draft'      => $draft,
				'same_title' => self::same_title( $kind['object_type'], $id, $draft['title'] ),
				'images'     => $images,
			)
		);
	}

	/**
	 * Saves what the person accepted for one page: the title and the
	 * description as they stand on the screen, changed or not.
	 */
	public static function ajax_apply(): void {
		$kind = self::guard();
		$id   = self::item( $kind );

		$title       = self::text( 'title', Generator::LIMITS['title'] );
		$description = self::text( 'description', Generator::LIMITS['description'] );
		$keyphrase   = self::text( 'keyphrase', Generator::LIMITS['keyphrase'] );
		if ( '' === $title && '' === $description ) {
			wp_send_json_error( array( 'message' => __( 'There is nothing to save for this page.', 'seosonar' ) ), 400 );
		}

		$raw = array();
		if ( '' !== $title ) {
			$raw['title'] = $title;
		}
		if ( '' !== $description ) {
			$raw['description'] = $description;
		}
		$extra = Meta_Store::get( $kind['object_type'], $id )['extra'];
		$extra = is_array( $extra ) ? $extra : array();
		if ( '' !== $keyphrase && ( ! isset( $extra['keyphrase'] ) || $extra['keyphrase'] !== $keyphrase ) ) {
			$extra['keyphrase'] = $keyphrase;
			$raw['extra']       = $extra;
		}
		// The social texts proposed with it, shown on the screen under the proposal: saved where the page has none.
		$kept   = self::draft( $kind, $id );
		$social = null === $kept ? null : self::social_into( $extra, $kept );
		if ( null !== $social ) {
			$raw['extra'] = $social;
		}

		Meta_Store::save( $kind['object_type'], $id, $raw );
		self::forget( $kind, $id );

		$saved = Meta_Store::get( $kind['object_type'], $id );
		wp_send_json_success(
			array(
				'row'        => self::row( $kind, $id ),
				'same_title' => self::same_title( $kind['object_type'], $id, (string) $saved['title'] ),
			)
		);
	}

	/**
	 * Throws the proposal of one page away.
	 */
	public static function ajax_drop(): void {
		$kind = self::guard();
		$id   = self::item( $kind );
		self::forget( $kind, $id );
		wp_send_json_success( array( 'row' => self::row( $kind, $id ) ) );
	}

	/**
	 * Images of the media library proposed for one page.
	 */
	public static function ajax_images(): void {
		$kind = self::guard();
		$id   = self::item( $kind );
		$post = 'post' === $kind['object_type'] ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || ! post_type_supports( $post->post_type, 'thumbnail' ) ) {
			wp_send_json_error( array( 'message' => __( 'This kind of page has no main image.', 'seosonar' ) ), 400 );
		}
		$context = Context::for_object( 'post', $id );
		wp_send_json_success( array( 'images' => null === $context ? array() : self::image_candidates( $post, $context ) ) );
	}

	/**
	 * Makes an image of the media library the main image of one page.
	 */
	public static function ajax_image(): void {
		$kind = self::guard();
		$id   = self::item( $kind );
		$image = self::number( 'image' );
		$post  = 'post' === $kind['object_type'] ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || ! post_type_supports( $post->post_type, 'thumbnail' ) ) {
			wp_send_json_error( array( 'message' => __( 'This kind of page has no main image.', 'seosonar' ) ), 400 );
		}
		if ( $image < 1 || 'attachment' !== get_post_type( $image ) || ! wp_attachment_is_image( $image ) ) {
			wp_send_json_error( array( 'message' => __( 'This is not an image of the media library.', 'seosonar' ) ), 400 );
		}
		set_post_thumbnail( $id, $image );
		if ( (int) get_post_thumbnail_id( $id ) !== $image ) {
			wp_send_json_error( array( 'message' => __( 'The image could not be set.', 'seosonar' ) ), 500 );
		}
		wp_send_json_success( array( 'row' => self::row( $kind, $id ) ) );
	}

	/*
	 * Screen.
	 */

	/**
	 * Prints the screen.
	 */
	public static function page(): void {
		$kinds    = self::kinds();
		$settings = Setup::settings();
		$all      = Providers::all();
		$service  = $all[ (string) $settings['provider'] ]['name'];
		$ready    = Generator::ready();

		if ( ! $ready ) {
			printf(
				'<div class="notice notice-warning inline"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'The AI writer needs a service and its key, and "SEO title and meta description" switched on.', 'seosonar' ),
				esc_url( admin_url( 'admin.php?page=' . Admin::SLUG ) ),
				esc_html__( 'Open AI generator', 'seosonar' )
			);
		}

		$config = array(
			'url'     => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'ready'   => $ready,
			'actions' => array(
				'rows'   => self::ROWS,
				'ids'    => self::IDS,
				'write'  => self::WRITE,
				'apply'  => self::APPLY,
				'drop'   => self::DROP,
				'images' => self::IMAGES,
				'image'  => self::IMAGE,
			),
			'text'    => array(
				'listing'      => __( 'Looking for the pages…', 'seosonar' ),
				'none'         => __( 'No page to show here.', 'seosonar' ),
				/* translators: %s: number of pages. */
				'found'        => __( 'Pages found: %s', 'seosonar' ),
				'page'         => __( 'Page', 'seosonar' ),
				'now'          => __( 'What search engines get now', 'seosonar' ),
				'proposal'     => __( 'Proposal', 'seosonar' ),
				'title'        => __( 'SEO title', 'seosonar' ),
				'description'  => __( 'Meta description', 'seosonar' ),
				'keyphrase'    => __( 'Keyword', 'seosonar' ),
				'keyphrase_ph' => __( 'Keyword for this page', 'seosonar' ),
				'social'       => __( 'Shared on social networks as:', 'seosonar' ),
				'social_kept'  => __( 'Saved with the page where it has no social text of its own.', 'seosonar' ),
				'own'          => __( 'written by you', 'seosonar' ),
				'template'     => __( 'from a template', 'seosonar' ),
				'write'        => __( 'Write', 'seosonar' ),
				'again'        => __( 'Write again', 'seosonar' ),
				'accept'       => __( 'Accept', 'seosonar' ),
				'skip'         => __( 'Skip', 'seosonar' ),
				'writing'      => __( 'Writing…', 'seosonar' ),
				'saving'       => __( 'Saving…', 'seosonar' ),
				'accepted'     => __( 'Saved. The page now uses this text.', 'seosonar' ),
				'skipped'      => __( 'Proposal thrown away.', 'seosonar' ),
				'waiting'      => __( 'A proposal waits. Read it, change it if you like, then accept or skip.', 'seosonar' ),
				'thin'         => __( 'Says too little about itself: type a keyword first.', 'seosonar' ),
				'failed'       => __( 'It could not be done.', 'seosonar' ),
				'no_right'     => __( 'You may not edit this page.', 'seosonar' ),
				/* translators: %d: number of characters. */
				'too_long'     => __( 'Longer than %d characters: search engines may cut it.', 'seosonar' ),
				'no_keyword'   => __( 'The keyword is not in the title.', 'seosonar' ),
				/* translators: %s: name of a page. */
				'same_title'   => __( 'Another page already has this title: %s', 'seosonar' ),
				'select_all'   => __( 'Select every page shown', 'seosonar' ),
				/* translators: %s: number of pages. */
				'write_sel'    => __( 'Write for the selected pages (%s)', 'seosonar' ),
				/* translators: %s: number of pages. */
				'write_all'    => __( 'Write for all the pages found (%s)', 'seosonar' ),
				'accept_all'   => __( 'Accept every proposal shown', 'seosonar' ),
				'stop'         => __( 'Stop', 'seosonar' ),
				'stopping'     => __( 'Stopping after this page…', 'seosonar' ),
				/* translators: 1: pages done, 2: pages to do. */
				'progress'     => __( 'Page %1$s of %2$s… Keep this screen open until it is done.', 'seosonar' ),
				/* translators: 1: proposals written, 2: pages that need a keyword, 3: pages that failed. */
				'summary'      => __( 'Done. Proposals written: %1$s. Pages that need a keyword: %2$s. Pages that failed: %3$s.', 'seosonar' ),
				'review'       => __( 'Nothing is saved yet. Choose "Pages with a proposal waiting" above to read the proposals.', 'seosonar' ),
				'halted'       => __( 'Stopped: the service refused several requests in a row. Check the key and the account, then start again.', 'seosonar' ),
				'pausing'      => __( 'Going a little slower for the service…', 'seosonar' ),
				'previous'     => __( 'Previous', 'seosonar' ),
				'next'         => __( 'Next', 'seosonar' ),
				/* translators: 1: number of the screen shown, 2: number of screens. */
				'of'           => __( '%1$s of %2$s', 'seosonar' ),
				'image'        => __( 'Main image', 'seosonar' ),
				'no_image'     => __( 'No main image', 'seosonar' ),
				'find_image'   => __( 'Propose an image', 'seosonar' ),
				'looking'      => __( 'Looking in the media library…', 'seosonar' ),
				'no_match'     => __( 'No image of the media library matches this page.', 'seosonar' ),
				'use_image'    => __( 'Use this image', 'seosonar' ),
				'by_sku'       => __( 'carries the SKU', 'seosonar' ),
				'by_name'      => __( 'carries the name', 'seosonar' ),
				'image_set'    => __( 'Image set.', 'seosonar' ),
				'open'         => __( 'Edit the page', 'seosonar' ),
			),
		);

		Settings_Page::card_open( __( 'Titles and descriptions for many pages', 'seosonar' ), __( 'Choose a kind of page. SEOsonar lists its pages, and the AI service proposes a title and a description for each, from what the page says about itself. You read each proposal, change it if you like, then accept or skip it. Nothing is saved by itself.', 'seosonar' ), 'ai' );
		?>
		<div class="nx-aiw" data-nx-aiw="<?php echo esc_attr( (string) wp_json_encode( $config ) ); ?>">
			<div class="nx-aiw-choose">
				<label>
					<span><?php esc_html_e( 'Kind of page', 'seosonar' ); ?></span>
					<select data-nx-aiw-kind>
						<?php foreach ( $kinds as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( 'post:product', $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<span><?php esc_html_e( 'Which pages', 'seosonar' ); ?></span>
					<select data-nx-aiw-which>
						<option value="missing"><?php esc_html_e( 'Pages with no title or description of their own', 'seosonar' ); ?></option>
						<option value="all"><?php esc_html_e( 'Every page, also those you wrote yourself', 'seosonar' ); ?></option>
						<option value="drafts"><?php esc_html_e( 'Pages with a proposal waiting', 'seosonar' ); ?></option>
					</select>
				</label>
				<span class="nx-aiw-fields">
					<span><?php esc_html_e( 'Write', 'seosonar' ); ?></span>
					<label><input type="checkbox" data-nx-aiw-field value="title" checked="checked" /> <?php esc_html_e( 'SEO title', 'seosonar' ); ?></label>
					<label><input type="checkbox" data-nx-aiw-field value="description" checked="checked" /> <?php esc_html_e( 'Meta description', 'seosonar' ); ?></label>
				</span>
				<button type="button" class="button button-primary" data-nx-aiw-list><?php esc_html_e( 'List the pages', 'seosonar' ); ?></button>
			</div>
			<p class="nx-aiw-status" data-nx-aiw-status aria-live="polite"></p>
			<div class="nx-aiw-bar" data-nx-aiw-bar hidden></div>
			<div class="nx-aiw-out" data-nx-aiw-out></div>
			<div class="nx-aiw-pager" data-nx-aiw-pager hidden></div>
		</div>
		<?php
		Settings_Page::card_close();

		Settings_Page::card_open(
			__( 'What is sent', 'seosonar' ),
			/* translators: %s: name of the AI service. */
			sprintf( __( 'For each page you write for, and only then: its name, its text (up to 6,000 characters), its keyword, and for a product its brand, SKU, category and the attributes shown on its page. It goes to %s, on your own key: the service bills you for each page. Nothing about visitors or customers is sent. Images are only looked for in your media library: no image is sent, made or fetched.', 'seosonar' ), $service ),
			'ai-privacy'
		);
		Settings_Page::card_close();
	}
}
