<?php
/**
 * Bulk editor: the SEO title, meta description, keyphrase and index rule
 * of many pages, typed in one grid.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Context;
use SEOsonar\Installer;
use SEOsonar\Meta_Store;
use SEOsonar\Resolver;
use SEOsonar\Roles;
use SEOsonar\Settings;
use SEOsonar\Store;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * A screen under Tools. The person chooses a kind of page and gets one
 * line per page, with four cells to type in. Nothing is saved while they
 * type: the changed cells are marked, and one button saves them all.
 *
 * The grid is the plugin's own script, without any library. The server
 * does two things only: it gives one screen of lines, and it saves a list
 * of changes. Every change goes through the same cleaning as the SEO box
 * of a page (Meta_Store), after three checks: the request comes from this
 * screen, the person may use the settings of SEOsonar, and they may edit
 * that very page. A change made to a page that someone else changed in
 * the meantime is not saved over theirs: the line comes back with what is
 * stored now, and the person decides.
 */
final class Bulk_Editor {

	const SLUG  = 'seosonar-bulk-editor';
	const NONCE = 'seosonar_bulk_editor';
	const ROWS  = 'seosonar_bulk_rows';
	const SAVE  = 'seosonar_bulk_save';

	/**
	 * Lines per screen the person may choose from. The first is the default.
	 */
	const PER_PAGE = array( 25, 50, 100 );

	/**
	 * Most pages one save request may change. The script sends more in several requests.
	 */
	const MAX_CHANGES = 50;

	/**
	 * Most save requests one person may send in a minute: a whole screen of
	 * a hundred lines, saved several times over, stays well under it.
	 */
	const PER_MINUTE = 40;

	/**
	 * Longest search typed above the grid.
	 */
	const MAX_SEARCH = 80;

	/**
	 * Keeping this many pages out of search engines within NOINDEX_WINDOW
	 * asks for a proof first (1.0.15): it is the one change of this grid that
	 * can take a site out of search results in a few clicks.
	 */
	const HOLD          = 'seosonar_bulk_saving_';
	const NOINDEX_LIMIT = 10;

	/**
	 * On a small site ten pages may be every page there is: the proof is
	 * also asked from half the pages of the kind (1.0.20), though never for
	 * fewer than this many, which are changed as easily one by one.
	 */
	const NOINDEX_LEAST = 3;

	/** The stretch of time, in seconds, over which hidden pages add up. */
	const NOINDEX_WINDOW = 600;

	/**
	 * The lists the person may ask for. The last four need the scores.
	 */
	const WHICH = array( 'all', 'missing', 'no_title', 'no_description', 'own', 'noindex', 'score_bad', 'score_warn', 'score_good', 'score_none' );

	/**
	 * The cells of a line.
	 */
	const FIELDS = array( 'title', 'description', 'keyphrase', 'index' );

	/** Longest text of each cell, in characters: what Meta_Store keeps of it. */
	const CELL_MAX = array(
		'title'       => 300,
		'description' => 1000,
		'keyphrase'   => 120,
	);

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'seosonar_admin_pages', array( __CLASS__, 'pages' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
		add_action( 'wp_ajax_' . self::ROWS, array( __CLASS__, 'ajax_rows' ) );
		add_action( 'wp_ajax_' . self::SAVE, array( __CLASS__, 'ajax_save' ) );
	}

	/**
	 * Adds the screen to the tools.
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Bulk editor', 'seosonar' ),
				'callback' => array( __CLASS__, 'page' ),
				'form'     => false,
				'order'    => 44,
				'group'    => 'tools',
			);
		}
		return $pages;
	}

	/**
	 * Loads the script of the screen, on the screen only.
	 *
	 * @param mixed $hook Current admin page.
	 */
	public static function assets( $hook ): void {
		if ( is_string( $hook ) && false !== strpos( $hook, self::SLUG ) ) {
			wp_enqueue_script( 'seosonar-bulk-editor', SEOSONAR_URL . 'assets/bulk-editor.js', array(), SEOSONAR_VERSION, true );
		}
	}

	/*
	 * Kinds of pages.
	 */

	/**
	 * The kinds of pages the grid shows: every public content type and
	 * every public taxonomy.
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
			return $post instanceof \WP_Post && $post->post_type === $kind['name'] && 'publish' === $post->post_status;
		}
		$term = get_term( $id, $kind['name'] );
		return $term instanceof \WP_Term;
	}

	/**
	 * Whether the current person may change the SEO values of an item:
	 * they may use this screen, they may use the SEO box, and they may
	 * edit that very page.
	 *
	 * @param string $object_type post or term.
	 * @param int    $id          Object ID.
	 */
	public static function may( string $object_type, int $id ): bool {
		if ( $id < 1 || ! Roles::tools() || ! Roles::box() ) {
			return false;
		}
		return 'post' === $object_type ? current_user_can( 'edit_post', $id ) : ( 'term' === $object_type ? current_user_can( 'edit_term', $id ) : false );
	}

	/**
	 * Whether the scores of the pages are kept on this site.
	 */
	private static function scores(): bool {
		return class_exists( '\SEOsonar\Modules\Scores\Store' ) && \SEOsonar\Modules\Scores\Store::ready();
	}

	/*
	 * Lists.
	 */

	/**
	 * The pages of a kind, by ID, in the order of their names.
	 *
	 * @param array  $kind   Kind.
	 * @param string $which  One of WHICH.
	 * @param string $search Words looked for in the name, or empty.
	 * @param int    $limit  Most IDs returned.
	 * @param int    $offset IDs skipped.
	 * @return array{ids:int[],total:int}
	 */
	public static function ids( array $kind, string $which, string $search, int $limit, int $offset = 0 ): array {
		global $wpdb;

		$limit  = max( 1, min( max( self::PER_PAGE ), $limit ) );
		$offset = max( 0, $offset );
		$which  = in_array( $which, self::WHICH, true ) ? $which : 'all';
		$scored = 0 === strpos( $which, 'score_' );
		if ( $scored && ! self::scores() ) {
			return array(
				'ids'   => array(),
				'total' => 0,
			);
		}

		$args = array( Installer::table() );
		if ( 'post' === $kind['object_type'] ) {
			$id   = 'p.ID';
			$name = 'p.post_title';
			$from = "FROM {$wpdb->posts} p LEFT JOIN %i m ON m.object_type = 'post' AND m.object_id = p.ID";
			$cond = " WHERE p.post_type = %s AND p.post_status = 'publish'";
		} else {
			$id   = 'p.term_id';
			$name = 't.name';
			$from = "FROM {$wpdb->term_taxonomy} p INNER JOIN {$wpdb->terms} t ON t.term_id = p.term_id LEFT JOIN %i m ON m.object_type = 'term' AND m.object_id = p.term_id";
			$cond = ' WHERE p.taxonomy = %s';
		}
		if ( $scored ) {
			$from  .= ' LEFT JOIN %i s ON s.object_type = ' . ( 'post' === $kind['object_type'] ? "'post'" : "'term'" ) . " AND s.object_id = {$id}";
			$args[] = \SEOsonar\Modules\Scores\Store::table();
		}
		$args[] = $kind['name'];

		$filters = array(
			'missing'        => " AND ( m.object_id IS NULL OR m.title = '' OR m.description = '' )",
			'no_title'       => " AND ( m.object_id IS NULL OR m.title = '' )",
			'no_description' => " AND ( m.object_id IS NULL OR m.description = '' )",
			'own'            => " AND ( m.title <> '' OR m.description <> '' )",
			'noindex'        => " AND ( m.robots = 'noindex' OR m.robots LIKE 'noindex,%%' )",
			'score_none'     => ' AND COALESCE(s.seo, 0) = 0',
			'score_bad'      => ' AND s.seo = 1',
			'score_warn'     => ' AND s.seo = 2',
			'score_good'     => ' AND s.seo = 3',
		);
		$cond   .= isset( $filters[ $which ] ) ? $filters[ $which ] : '';

		if ( '' !== $search ) {
			$cond  .= " AND {$name} LIKE %s";
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the parts put in the text are written above, never received; what is received goes through the placeholders; a list read once.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$from}{$cond}", $args ) );
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT {$id} {$from}{$cond} ORDER BY {$name} ASC, {$id} ASC LIMIT %d OFFSET %d", array_merge( $args, array( $limit, $offset ) ) ) );
		// phpcs:enable

		return array(
			'ids'   => array_values( array_filter( array_map( 'intval', is_array( $found ) ? $found : array() ) ) ),
			'total' => $total,
		);
	}

	/**
	 * What the grid shows of one item.
	 *
	 * @param array      $kind  Kind.
	 * @param int        $id    Object ID.
	 * @param array|null $score Its score when it is already known, to spare a query.
	 * @return array|null Null when the item is not a page of that kind.
	 */
	public static function row( array $kind, int $id, ?array $score = null ): ?array {
		if ( ! self::exists( $kind, $id ) ) {
			return null;
		}
		$context = Context::for_object( $kind['object_type'], $id );
		if ( null === $context ) {
			return null;
		}
		$object = $context->object;
		$stored = Meta_Store::get( $kind['object_type'], $id );
		$now    = Resolver::resolve( $context );
		$auto   = Resolver::resolve( $context, true );

		if ( $object instanceof \WP_Post ) {
			$name = (string) $object->post_title;
			$edit = get_edit_post_link( $id, 'raw' );
		} else {
			$name = $object instanceof \WP_Term ? (string) $object->name : '';
			$edit = get_edit_term_link( $id, $kind['name'] );
		}
		if ( $object instanceof \WP_Post ) {
			$link = get_permalink( $id );
		} else {
			$link = get_term_link( $id, $kind['name'] );
		}
		$view = is_string( $link ) ? Resolver::public_url( $link ) : '';

		if ( null === $score && self::scores() ) {
			$found = \SEOsonar\Modules\Scores\Store::many( $kind['object_type'], array( $id ) );
			$score = isset( $found[ $id ] ) ? $found[ $id ] : null;
		}

		$text = static function ( array $resolved, string $field ): string {
			return isset( $resolved[ $field ]['value'] ) && is_scalar( $resolved[ $field ]['value'] ) ? (string) $resolved[ $field ]['value'] : '';
		};

		return array(
			'id'          => $id,
			'name'        => Tokens::plain( $name ),
			'edit'        => is_string( $edit ) ? $edit : '',
			'view'        => $view,
			'may'         => self::may( $kind['object_type'], $id ),
			// What is stored for this page: the four cells.
			'title'       => (string) $stored['title'],
			'description' => (string) $stored['description'],
			'keyphrase'   => isset( $stored['extra']['keyphrase'] ) && is_scalar( $stored['extra']['keyphrase'] ) ? (string) $stored['extra']['keyphrase'] : '',
			'index'       => isset( $stored['robots']['index'] ) ? ( $stored['robots']['index'] ? '1' : '0' ) : '',
			// Whether this page leaves the name of the site out of its title: nothing is then added to what is typed.
			'plain'       => Meta_Store::no_site_name( $stored ),
			// What search engines get now, and what they would get from the templates alone.
			'now'         => array(
				'title'       => $text( $now, 'title' ),
				'description' => $text( $now, 'description' ),
				'index'       => ! empty( $now['robots']['value']['index'] ),
			),
			'auto'        => array(
				'title'       => $text( $auto, 'title' ),
				'description' => $text( $auto, 'description' ),
				'index'       => ! empty( $auto['robots']['value']['index'] ),
			),
			// Null when this site keeps no scores; "not scored" when this page has none yet.
			'score'       => ! self::scores() ? null : array(
				'state' => isset( $score['seo'] ) ? max( 0, min( 3, (int) $score['seo'] ) ) : 0,
				'good'  => isset( $score['seo_good'] ) ? (int) $score['seo_good'] : 0,
				'total' => isset( $score['seo_total'] ) ? (int) $score['seo_total'] : 0,
			),
		);
	}

	/**
	 * The lengths the counters of a kind compare with, and what the site
	 * name adds to a title typed by hand.
	 *
	 * @param string $type_key post:product, tax:category.
	 * @return array{title:int,description:int,added:int}
	 */
	public static function limits( string $type_key ): array {
		$settings = Settings::all();
		$type     = Settings::type_config( $type_key );
		$position = isset( $type['site_name_position'] ) && '' !== $type['site_name_position'] ? (string) $type['site_name_position'] : (string) $settings['site_name_position'];
		$added    = 'none' !== $position && '' !== Settings::site_name();

		return array(
			'title'       => max( 30, (int) $settings['max_title_length'] ),
			'description' => max( 70, (int) $settings['max_description_length'] ),
			'added'       => $added ? mb_strlen( ' ' . (string) $settings['separator'] . ' ' . Settings::site_name() ) : 0,
		);
	}

	/*
	 * Requests.
	 */

	/**
	 * Stops a request that does not come from the screen, or from a
	 * person who may not use it, and reads the kind it is about.
	 *
	 * @return array{key:string,object_type:string,name:string}
	 */
	private static function guard(): array {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! Roles::tools() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		$kind = self::kind( isset( $_POST['kind'] ) ? sanitize_text_field( wp_unslash( $_POST['kind'] ) ) : '' );
		if ( null === $kind ) {
			wp_send_json_error( array( 'message' => __( 'Choose a kind of page first.', 'seosonar' ) ), 400 );
		}
		return $kind;
	}

	/**
	 * Keeps one person from sending more save requests in a minute than a
	 * person at a screen does.
	 */
	private static function allowed(): bool {
		$key  = 'seosonar_bulk_' . (int) get_current_user_id() . '_' . (int) floor( time() / 60 );
		// Counted in one move (1.3.2): requests sent at the same instant cannot share a count. Not counted, not allowed.
		$sent = Store::bump_temp( $key, 1, 120 );
		return null !== $sent && $sent <= self::PER_MINUTE;
	}

	/**
	 * One screen of lines.
	 */
	public static function ajax_rows(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$kind   = self::guard();
		$which  = isset( $_POST['which'] ) ? sanitize_key( wp_unslash( $_POST['which'] ) ) : 'all';
		// Tags are removed as the search is read; clean_text() then removes control characters and cuts it. It only goes into a query through a placeholder.
		$search = isset( $_POST['search'] ) && is_string( $_POST['search'] ) ? Settings::clean_text( wp_strip_all_tags( wp_unslash( $_POST['search'] ) ), self::MAX_SEARCH ) : '';
		$page   = isset( $_POST['page'] ) && is_scalar( $_POST['page'] ) ? max( 1, min( 100000, absint( wp_unslash( $_POST['page'] ) ) ) ) : 1;
		$per    = isset( $_POST['per'] ) && is_scalar( $_POST['per'] ) ? absint( wp_unslash( $_POST['per'] ) ) : 0;
		$which = in_array( $which, self::WHICH, true ) ? $which : 'all';
		$per   = in_array( $per, self::PER_PAGE, true ) ? $per : self::PER_PAGE[0];

		$list = self::ids( $kind, $which, $search, $per, ( $page - 1 ) * $per );
		// A list that got shorter since the last screen: its last screen, not an empty one.
		$pages = (int) max( 1, ceil( $list['total'] / $per ) );
		if ( $page > $pages && $list['total'] > 0 ) {
			$page = $pages;
			$list = self::ids( $kind, $which, $search, $per, ( $page - 1 ) * $per );
		}

		$scores = self::scores() ? \SEOsonar\Modules\Scores\Store::many( $kind['object_type'], $list['ids'] ) : array();
		$rows   = array();
		foreach ( $list['ids'] as $id ) {
			$row = self::row( $kind, $id, isset( $scores[ $id ] ) ? $scores[ $id ] : array() );
			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		wp_send_json_success(
			array(
				'rows'   => $rows,
				'total'  => $list['total'],
				'page'   => $page,
				'pages'  => $pages,
				'per'    => $per,
				'limits' => self::limits( $kind['key'] ),
				'scores' => self::scores(),
				// From how many pages kept out of search engines this kind asks for a proof.
				'guard'  => self::noindex_limit( $kind ),
			)
		);
	}

	/**
	 * Reads the list of changes of a save request: at most MAX_CHANGES
	 * lines, each with the number of a page and the cells that changed.
	 * Anything that is not of that shape is left out.
	 *
	 * json_decode() cleans nothing, so every value is cleaned here, as soon as it is decoded (1.11.8):
	 *  - the number of a page with absint();
	 *  - a cell to write ("set") with the cleaner of its own field, the one a save from the SEO box uses:
	 *    no tag, no control character, the length of the field; the index rule is one of three known values;
	 *  - a cell as the screen had it ("was") is only ever compared, strictly, with what is stored, to see whether
	 *    someone else changed the page meanwhile. It is never written nor shown, so it is not rewritten (a value
	 *    rewritten here could differ from the stored one it must equal): broken letters and control characters
	 *    are removed, and it is refused past the length of a cell.
	 *
	 * @param string $json The JSON text of the request, already read and checked by the caller.
	 * @return array<int,array{set:array<string,string>,was:array<string,string>}> By page number.
	 */
	private static function changes( string $json ): array {
		if ( '' === $json || strlen( $json ) > 400000 ) {
			return array();
		}
		$list = json_decode( $json, true, 5 );
		if ( ! is_array( $list ) || JSON_ERROR_NONE !== json_last_error() ) {
			return array();
		}

		$read = static function ( $cells, bool $to_write ): array {
			$out = array();
			if ( ! is_array( $cells ) ) {
				return $out;
			}
			foreach ( self::FIELDS as $field ) {
				if ( ! array_key_exists( $field, $cells ) || ! is_string( $cells[ $field ] ) || strlen( $cells[ $field ] ) > 8000 ) {
					continue;
				}
				if ( 'index' === $field ) {
					if ( in_array( $cells[ $field ], array( '', '0', '1' ), true ) ) {
						$out[ $field ] = $cells[ $field ];
					}
					continue;
				}
				$out[ $field ] = $to_write
					? Settings::clean_text( $cells[ $field ], self::CELL_MAX[ $field ] )
					: (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_check_invalid_utf8( $cells[ $field ] ) );
			}
			return $out;
		};

		$out = array();
		foreach ( $list as $line ) {
			if ( count( $out ) >= self::MAX_CHANGES ) {
				break;
			}
			// The number of a page: a whole number above zero, as a number or as digits. Anything else is refused, not turned into a number.
			$sent = is_array( $line ) && isset( $line['id'] ) ? $line['id'] : 0;
			$id   = ( is_int( $sent ) && $sent > 0 ) || ( is_string( $sent ) && ctype_digit( $sent ) ) ? absint( $sent ) : 0;
			if ( $id < 1 || isset( $out[ $id ] ) ) {
				continue;
			}
			$set = $read( isset( $line['set'] ) ? $line['set'] : null, true );
			if ( empty( $set ) ) {
				continue;
			}
			$out[ $id ] = array(
				'set' => $set,
				'was' => $read( isset( $line['was'] ) ? $line['was'] : null, false ),
			);
		}
		return $out;
	}

	/**
	 * The cells of a page as they are stored, cleaned the way a save cleans them.
	 *
	 * @param array $stored Row of Meta_Store.
	 * @return array<string,string>
	 */
	private static function cells( array $stored ): array {
		return array(
			'title'       => (string) $stored['title'],
			'description' => (string) $stored['description'],
			'keyphrase'   => isset( $stored['extra']['keyphrase'] ) && is_scalar( $stored['extra']['keyphrase'] ) ? (string) $stored['extra']['keyphrase'] : '',
			'index'       => isset( $stored['robots']['index'] ) ? ( $stored['robots']['index'] ? '1' : '0' ) : '',
		);
	}

	/**
	 * How many pages of a list of changes would be newly kept out of search
	 * engines: asked to be hidden, not hidden yet, and that this person may edit.
	 *
	 * @param array $kind    Kind of pages.
	 * @param array $changes Changes, by page number.
	 * @return int
	 */
	private static function hiding( array $kind, array $changes ): int {
		$count = 0;
		foreach ( $changes as $id => $change ) {
			if ( ! isset( $change['set']['index'] ) || ! is_string( $change['set']['index'] ) ) {
				continue;
			}
			if ( ! self::exists( $kind, (int) $id ) || ! self::may( $kind['object_type'], (int) $id ) ) {
				continue;
			}
			if ( self::hides( $kind, (int) $id, $change['set']['index'] ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Whether a new index rule counts as taking a page out of search
	 * engines. Two ways lead there: "Kept out", and (1.3.0) "Default" on a
	 * page whose content type is kept out: it then inherits that rule.
	 *
	 * The answer never depends on the rule the page has of its own now
	 * (1.3.5): someone else can change that rule between this count and the
	 * moment the page is saved, and the count would then be too low. A page
	 * that was already out is counted once too often; a page is never
	 * hidden without being counted.
	 *
	 * @param array  $kind Kind.
	 * @param int    $id   Object ID.
	 * @param string $set  New rule: '0' kept out, '1' indexed, '' default.
	 */
	private static function hides( array $kind, int $id, string $set ): bool {
		if ( '0' === $set ) {
			return true;
		}
		if ( '' !== $set ) {
			return false;
		}
		$context = Context::for_object( $kind['object_type'], $id );
		if ( null === $context ) {
			return false;
		}
		$auto = Resolver::resolve( $context, true );
		return empty( $auto['robots']['value']['index'] );
	}

	/**
	 * Lets one save of a person run at a time through the count of pages
	 * hidden: of two requests sent at the same instant, each under the
	 * limit, the second waits its turn instead of slipping past the count.
	 *
	 * @return string Name of what is held, or '' when another save of this person is running.
	 */
	private static function hold(): string {
		$name = self::HOLD . (int) get_current_user_id();
		// What is held names its holder: a request only ever lets go of its own turn (1.3.1).
		$mine = time() . '|' . wp_generate_password( 20, false );
		if ( ! Store::add( $name, $mine ) ) {
			$theirs = Store::read_now( $name );
			if ( null === $theirs ) {
				if ( ! Store::add( $name, $mine ) ) {
					return '';
				}
			} elseif ( ! is_string( $theirs ) || time() - (int) $theirs < 2 * MINUTE_IN_SECONDS || ! Store::replace_if( $name, $theirs, $mine ) ) {
				// Held by a save that runs; or left behind by a request that died, and taken over, after two
				// minutes, by one request only: the one whose single statement finds it still there.
				return '';
			}
		}
		register_shutdown_function( array( Store::class, 'delete_if' ), $name, $mine );
		return $mine;
	}

	/**
	 * Lets go of the turn taken by hold(), if it is still this request's.
	 *
	 * @param string $mine What hold() returned.
	 */
	private static function release( string $mine ): void {
		Store::delete_if( self::HOLD . (int) get_current_user_id(), $mine );
	}

	/**
	 * From how many pages kept out of search engines a proof is asked, for a
	 * kind of pages: NOINDEX_LIMIT, or half the published pages of the kind
	 * when that is fewer, and never under NOINDEX_LEAST.
	 *
	 * @param array $kind Kind of pages, from kind().
	 * @return int
	 */
	public static function noindex_limit( array $kind ): int {
		return self::noindex_limit_for( (int) self::ids( $kind, 'all', '', 1 )['total'] );
	}

	/**
	 * The same, from the number of published pages of the kind.
	 *
	 * @param int $total Published pages of the kind.
	 * @return int
	 */
	public static function noindex_limit_for( int $total ): int {
		return (int) max( self::NOINDEX_LEAST, min( self::NOINDEX_LIMIT, (int) ceil( max( 0, $total ) / 2 ) ) );
	}

	/**
	 * What the screen needs to ask for the proof of a mass "noindex".
	 *
	 * @param array|null $kind Kind of pages when it is known: the limit is then the one of that kind.
	 * @return array{limit:int,proof:string,word:string}
	 */
	private static function noindex_guard( ?array $kind = null ): array {
		return array(
			'limit' => null === $kind ? self::NOINDEX_LIMIT : self::noindex_limit( $kind ),
			'proof' => Guard::lock_on() ? 'password' : 'word',
			'word'  => Guard::word( 'bulk_noindex' ),
		);
	}

	/**
	 * Saves a list of changes. Each page is taken on its own: one that
	 * cannot be saved never stops the others.
	 */
	public static function ajax_save(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$kind = self::guard();
		if ( ! self::allowed() ) {
			wp_send_json_error( array( 'message' => __( 'Too many saves in one minute. Wait a moment, then save again.', 'seosonar' ) ), 429 );
		}
		// The JSON text of the changes. Tags are removed as it is read; the screen writes "<" and ">" as \u003c and
		// \u003e, so its text holds none and comes out as it went in. A text that this changed is refused whole:
		// it is never read in part. Each value is then cleaned as soon as it is decoded, in changes().
		$json = isset( $_POST['changes'] ) && is_string( $_POST['changes'] ) ? wp_strip_all_tags( wp_unslash( $_POST['changes'] ) ) : '';
		if ( '' !== $json && ! hash_equals( $json, wp_unslash( $_POST['changes'] ) ) ) {
			wp_send_json_error( array( 'message' => __( 'These changes could not be read. Reload the page, then save again.', 'seosonar' ) ), 400 );
		}
		$changes = self::changes( $json );
		if ( empty( $changes ) ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to save.', 'seosonar' ) ), 400 );
		}

		$held = self::hold();
		if ( '' === $held ) {
			wp_send_json_error( array( 'message' => __( 'Another save of yours is still running. Wait a moment, then save again.', 'seosonar' ) ), 429 );
		}

		// Many pages kept out of search engines in a short time: a proof is asked first, and nothing of this request is saved without it.
		// The pages this request would hide are counted before any of them is saved (1.3.2), in one move no other
		// request can share: a count that cannot be written stops the save, so that no page is ever hidden uncounted.
		$hiding      = self::hiding( $kind, $changes );
		$hidden_name = 'seosonar_bulk_hidden_' . (int) get_current_user_id();
		$hidden_all  = $hiding > 0 ? Store::bump_temp( $hidden_name, $hiding, self::NOINDEX_WINDOW ) : 0;
		if ( null === $hidden_all ) {
			self::release( $held );
			wp_send_json_error( array( 'message' => __( 'Nothing was saved: the count of pages kept out of search engines could not be written. Try again in a moment.', 'seosonar' ) ), 503 );
		}
		if ( $hiding > 0 && $hidden_all >= self::noindex_limit( $kind ) && ! Guard::passed( 'bulk_noindex', self::NONCE, 'nonce' ) ) {
			// Refused: what was counted for this request is given back. If that cannot be written, the count stays too high, never too low.
			Store::bump_temp( $hidden_name, -$hiding, self::NOINDEX_WINDOW );
			$tried = Guard::tried( self::NONCE, 'nonce' );
			self::release( $held );
			wp_send_json_error(
				array_merge(
					self::noindex_guard( $kind ),
					array(
						'code'    => 'confirm',
						'wrong'   => $tried,
						'pages'   => $hidden_all,
						/* translators: %s: number of pages. */
						'message' => sprintf( __( 'You are about to keep %s pages out of search engines. Nothing was saved: confirm first.', 'seosonar' ), number_format_i18n( $hidden_all ) ),
					)
				),
				409
			);
		}
		$hidden = 0;

		$saved  = array();
		$errors = array();
		$scores = self::scores();

		foreach ( $changes as $id => $change ) {
			if ( ! self::exists( $kind, $id ) ) {
				$errors[ $id ] = array(
					'code'    => 'gone',
					'message' => __( 'This page is no longer published: nothing was saved for it.', 'seosonar' ),
				);
				continue;
			}
			if ( ! self::may( $kind['object_type'], $id ) ) {
				$errors[ $id ] = array(
					'code'    => 'forbidden',
					'message' => __( 'You may not edit this page.', 'seosonar' ),
				);
				continue;
			}

			$stored = Meta_Store::get( $kind['object_type'], $id );
			$cells  = self::cells( $stored );

			// Someone else changed one of these cells since the person's screen was drawn: theirs is not written over.
			$clash = false;
			foreach ( $change['set'] as $field => $value ) {
				if ( array_key_exists( $field, $change['was'] ) && $change['was'][ $field ] !== $cells[ $field ] ) {
					$clash = true;
					break;
				}
			}
			if ( $clash ) {
				$errors[ $id ] = array(
					'code'    => 'changed',
					'message' => __( 'Someone else changed this page since you opened this screen. Your text is still in the cells, and what is stored now is written under them. Save again to keep yours, or undo the changes.', 'seosonar' ),
					'row'     => self::row( $kind, $id ),
				);
				continue;
			}

			$raw = array();
			foreach ( array( 'title', 'description' ) as $field ) {
				if ( isset( $change['set'][ $field ] ) ) {
					$raw[ $field ] = $change['set'][ $field ];
				}
			}
			if ( isset( $change['set']['keyphrase'] ) ) {
				// Only the keyphrase changes: the other small values of the page stay.
				$extra              = $stored['extra'];
				$extra['keyphrase'] = $change['set']['keyphrase'];
				$raw['extra']       = $extra;
			}
			if ( isset( $change['set']['index'] ) && in_array( $change['set']['index'], array( '', '0', '1' ), true ) ) {
				// Only the index rule changes: the other robots rules of the page stay.
				$robots = $stored['robots'];
				unset( $robots['index'] );
				if ( '' !== $change['set']['index'] ) {
					$robots['index'] = '1' === $change['set']['index'];
				}
				$raw['robots'] = $robots;
			}
			if ( empty( $raw ) ) {
				continue;
			}

			if ( isset( $change['set']['index'] ) && is_string( $change['set']['index'] ) && array_key_exists( 'robots', $raw ) && self::hides( $kind, $id, $change['set']['index'] ) ) {
				++$hidden;
			}
			Meta_Store::save( $kind['object_type'], $id, $raw );
			if ( $scores ) {
				// The score of the page follows at once, as it does after its edit screen.
				\SEOsonar\Modules\Scores\Store::refresh( $kind['object_type'], $id );
			}
			$row = self::row( $kind, $id );
			if ( null !== $row ) {
				$saved[ $id ] = $row;
			}
		}

		if ( $hidden !== $hiding ) {
			// Fewer pages were hidden than counted (one was changed by someone else meanwhile): the difference is given back.
			// More (1.3.5; the count and the save follow the same rule, so this is not expected): the difference is added, the count is never left too low.
			Store::bump_temp( $hidden_name, $hidden - $hiding, self::NOINDEX_WINDOW );
		}
		self::release( $held );

		wp_send_json_success(
			array(
				'saved'  => $saved,
				'errors' => $errors,
			)
		);
	}

	/*
	 * Screen.
	 */

	/**
	 * Prints the screen.
	 */
	public static function page(): void {
		$kinds  = self::kinds();
		$scores = self::scores();

		$which = array(
			'all'            => __( 'All pages', 'seosonar' ),
			'missing'        => __( 'Pages with no title or description of their own', 'seosonar' ),
			'no_title'       => __( 'Pages with no title of their own', 'seosonar' ),
			'no_description' => __( 'Pages with no description of their own', 'seosonar' ),
			'own'            => __( 'Pages with a title or description of their own', 'seosonar' ),
			'noindex'        => __( 'Pages kept out of search engines', 'seosonar' ),
		);
		if ( $scores ) {
			$which['score_bad']  = __( 'SEO score: Problem', 'seosonar' );
			$which['score_warn'] = __( 'SEO score: To improve', 'seosonar' );
			$which['score_good'] = __( 'SEO score: Good', 'seosonar' );
			$which['score_none'] = __( 'SEO score: not scored yet', 'seosonar' );
		}

		$config = array(
			'url'     => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'actions' => array(
				'rows' => self::ROWS,
				'save' => self::SAVE,
			),
			'chunk'   => 25,
			'guard'   => self::noindex_guard(),
			'text'    => array(
				/* translators: %s: number of pages. */
				'hide_ask'      => __( 'You are about to keep %s pages out of search engines. They will leave Google and the others.', 'seosonar' ),
				/* translators: %s: a word to type, such as NOINDEX. */
				'hide_word'     => __( 'Type %s to confirm', 'seosonar' ),
				'hide_pass'     => __( 'Enter your SEOsonar password to confirm', 'seosonar' ),
				'hide_go'       => __( 'Confirm and save', 'seosonar' ),
				'hide_cancel'   => __( 'Cancel', 'seosonar' ),
				'hide_wrong'    => __( 'That is not it. Nothing was saved: try again.', 'seosonar' ),
				'hide_stopped'  => __( 'Not confirmed: nothing more was saved. Your changes are still on the screen.', 'seosonar' ),
				'listing'     => __( 'Looking for the pages…', 'seosonar' ),
				'none'        => __( 'No page to show here.', 'seosonar' ),
				/* translators: %s: number of pages. */
				'found'       => __( 'Pages found: %s', 'seosonar' ),
				'page'        => __( 'Page', 'seosonar' ),
				'title'       => __( 'SEO title', 'seosonar' ),
				'description' => __( 'Meta description', 'seosonar' ),
				'keyphrase'   => __( 'Focus keyphrase', 'seosonar' ),
				'index'       => __( 'Search engines', 'seosonar' ),
				'edit'        => __( 'Edit', 'seosonar' ),
				'view'        => __( 'View', 'seosonar' ),
				/* translators: %s: name of a page. */
				'title_of'    => __( 'SEO title of %s', 'seosonar' ),
				/* translators: %s: name of a page. */
				'desc_of'     => __( 'Meta description of %s', 'seosonar' ),
				/* translators: %s: name of a page. */
				'key_of'      => __( 'Focus keyphrase of %s', 'seosonar' ),
				/* translators: %s: name of a page. */
				'index_of'    => __( 'Search engines, for %s', 'seosonar' ),
				'default_in'  => __( 'Default: shown', 'seosonar' ),
				'default_out' => __( 'Default: kept out', 'seosonar' ),
				'show'        => __( 'Shown (index)', 'seosonar' ),
				'hide'        => __( 'Kept out (noindex)', 'seosonar' ),
				/* translators: 1: number of characters, 2: recommended maximum. */
				'count'       => __( '%1$s / %2$s', 'seosonar' ),
				'variables'   => __( 'With variables: counted once saved.', 'seosonar' ),
				'no_right'    => __( 'You may not edit this page.', 'seosonar' ),
				'state_1'     => __( 'Problem', 'seosonar' ),
				'state_2'     => __( 'To improve', 'seosonar' ),
				'state_3'     => __( 'Good', 'seosonar' ),
				'state_0'     => __( 'Not scored', 'seosonar' ),
				/* translators: 1: checks passed, 2: checks in all. */
				'score'       => __( 'SEO: %1$s / %2$s', 'seosonar' ),
				'nothing'     => __( 'No change to save.', 'seosonar' ),
				/* translators: %s: number of changed lines. */
				'changed'     => __( 'Lines changed, not saved yet: %s', 'seosonar' ),
				'save'        => __( 'Save the changes', 'seosonar' ),
				'discard'     => __( 'Undo the changes', 'seosonar' ),
				'saving'      => __( 'Saving…', 'seosonar' ),
				/* translators: 1: lines saved, 2: lines not saved. */
				'done'        => __( 'Lines saved: %1$s. Lines not saved: %2$s.', 'seosonar' ),
				'saved'       => __( 'Saved.', 'seosonar' ),
				/* translators: %s: the text stored for a page. */
				'stored_now'  => __( 'Stored now: %s', 'seosonar' ),
				'stored_empty' => __( 'Stored now: empty, the template is used.', 'seosonar' ),
				'failed'      => __( 'It could not be saved. Your changes are still on the screen: try again.', 'seosonar' ),
				'wait'        => __( 'Too many saves in one minute. Wait a moment, then save again.', 'seosonar' ),
				'leave'       => __( 'Some lines are changed and not saved. Save or undo them first.', 'seosonar' ),
				'previous'    => __( 'Previous', 'seosonar' ),
				'next'        => __( 'Next', 'seosonar' ),
				/* translators: 1: current screen, 2: number of screens. */
				'screen'      => __( 'Screen %1$s of %2$s', 'seosonar' ),
			),
		);

		echo '<div class="nx-bulk" data-nx-bulk="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';

		Settings_Page::card_open(
			__( 'Titles and descriptions of many pages, in one grid', 'seosonar' ),
			__( 'Choose a kind of page and type in the cells: SEO title, meta description, focus keyphrase, and whether search engines may show the page. Nothing is saved while you type. The lines you changed are marked, and one button saves them all. An empty cell follows the template, shown in grey.', 'seosonar' ),
			'bulk-editor'
		);

		echo '<div class="nx-bulk-choose">';

		echo '<label><span>' . esc_html__( 'Kind of page', 'seosonar' ) . '</span><select data-nx-bulk-kind>';
		foreach ( $kinds as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( 'post:product' === $key || ( ! isset( $kinds['post:product'] ) && 'post:post' === $key ), true, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';

		echo '<label><span>' . esc_html__( 'Which pages', 'seosonar' ) . '</span><select data-nx-bulk-which>';
		foreach ( $which as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';

		echo '<label><span>' . esc_html__( 'Name contains', 'seosonar' ) . '</span><input type="search" maxlength="' . esc_attr( (string) self::MAX_SEARCH ) . '" data-nx-bulk-search autocomplete="off" /></label>';

		echo '<label><span>' . esc_html__( 'Lines per screen', 'seosonar' ) . '</span><select data-nx-bulk-per>';
		foreach ( self::PER_PAGE as $per ) {
			echo '<option value="' . esc_attr( (string) $per ) . '">' . esc_html( number_format_i18n( $per ) ) . '</option>';
		}
		echo '</select></label>';

		echo '<button type="button" class="button button-primary" data-nx-bulk-show>' . esc_html__( 'Show the pages', 'seosonar' ) . '</button>';
		echo '</div>';

		echo '<p class="nx-bulk-status" data-nx-bulk-status role="status" aria-live="polite"></p>';
		Settings_Page::card_close();

		echo '<div class="nx-bulk-list" data-nx-bulk-list></div>';
		echo '<div class="nx-bulk-pager" data-nx-bulk-pager hidden></div>';
		echo '<div class="nx-bulk-bar" data-nx-bulk-bar hidden></div>';
		echo '</div>';
	}
}
