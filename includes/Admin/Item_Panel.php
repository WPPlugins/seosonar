<?php
/**
 * Per-item panel.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Context;
use SEOsonar\Item_Templates;
use SEOsonar\Meta_Store;
use SEOsonar\Panel;
use SEOsonar\Resolver;
use SEOsonar\Settings;
use SEOsonar\Tokens;
use SEOsonar\Visitor;

defined( 'ABSPATH' ) || exit;

/**
 * The SEO panel on the edit screens of posts, pages, products and terms:
 * how search engines will show the page, its title and description, its
 * keyphrase, and the advanced choices. Empty fields inherit.
 */
final class Item_Panel {

	const NONCE_ACTION = 'seosonar_item';
	const NONCE_NAME   = 'seosonar_item_nonce';
	const PREVIEW      = 'seosonar_panel';

	/**
	 * Restrictions an item can add for itself.
	 */
	const RESTRICTIONS = array( 'noarchive', 'nosnippet', 'noimageindex' );

	/**
	 * Unsaved text the edit screen may send for a preview.
	 */
	/** Fields of the draft that are HTML; the others are plain text. */
	const DRAFT_HTML = array( 'content', 'excerpt' );

	const DRAFT_KEYS = array( 'seo_title', 'seo_description', 'canonical', 'no_site_name', 'keyphrase', 'title', 'content', 'excerpt', 'slug', 'social_title', 'social_description', 'social_image', 'featured_image', 'gallery', 'sku', 'gtin', 'mpn' );

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_box' ), 10, 1 );
		add_action( 'save_post', array( __CLASS__, 'save_post' ), 10, 1 );
		add_action( 'admin_init', array( __CLASS__, 'register_term_fields' ) );
		add_action( 'edited_term', array( __CLASS__, 'save_term' ), 10, 1 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_' . self::PREVIEW, array( __CLASS__, 'preview' ) );
		add_action( 'wp_ajax_seosonar_save_item', array( __CLASS__, 'save_item' ) );
		add_action( 'wp_ajax_seosonar_keyphrase_suggest', array( __CLASS__, 'suggest' ) );
		add_action( 'admin_footer', array( __CLASS__, 'render_standalone' ) );
		add_action( 'init', array( __CLASS__, 'register_touch' ) );
		add_filter( 'update_post_metadata', array( __CLASS__, 'skip_touch' ), 10, 3 );
		add_action( 'post_submitbox_misc_actions', array( __CLASS__, 'render_score_line' ), 20, 1 );
	}

	/**
	 * State worked out for the Publish box, handed once to the panel that
	 * WordPress prints right after it on the same screen.
	 *
	 * @var array<string,array>
	 */
	private static $shown = array();

	/**
	 * The three states of a check, in words.
	 *
	 * @return array<string,string>
	 */
	private static function states(): array {
		return array(
			'good' => __( 'Good', 'seosonar' ),
			'warn' => __( 'To improve', 'seosonar' ),
			'bad'  => __( 'Problem', 'seosonar' ),
		);
	}

	/**
	 * The SEO result of a post in its Publish box, at a glance: three
	 * bars, lit and coloured by the state of the worst check, and the
	 * number of checks passed. The block editor has no such box; the script adds the line to
	 * its summary instead.
	 *
	 * @param \WP_Post $post Post being edited.
	 */
	public static function render_score_line( $post ): void {
		if ( ! $post instanceof \WP_Post || ! \SEOsonar\Roles::box() ) {
			return;
		}
		$type = get_post_type_object( (string) $post->post_type );
		if ( ! $type || ! is_post_type_viewable( $type ) ) {
			return;
		}
		$snapshot = self::snapshot( 'post', (int) $post->ID );
		if ( null === $snapshot ) {
			return;
		}
		self::$shown = array( 'post:' . (int) $post->ID => $snapshot );
		$lines       = '';
		foreach ( array( 'seo', 'readability' ) as $kind ) {
			$line = self::score_markup( self::score_of( $snapshot, $kind ), $kind, true );
			if ( '' !== $line ) {
				$lines .= '<div class="nxp-score-item">' . $line . '</div>';
			}
		}
		if ( '' !== $lines ) {
			echo '<div class="misc-pub-section nxp-score-line">' . wp_kses( $lines, \SEOsonar\Kses::admin() ) . '</div>';
		}
	}

	/**
	 * The score of one kind of checks in a snapshot.
	 *
	 * @param array  $snapshot Preview and checks.
	 * @param string $kind     seo or readability.
	 */
	private static function score_of( array $snapshot, string $kind ): array {
		if ( 'readability' === $kind ) {
			return isset( $snapshot['readability']['score'] ) && is_array( $snapshot['readability']['score'] ) ? $snapshot['readability']['score'] : array();
		}
		return isset( $snapshot['score'] ) && is_array( $snapshot['score'] ) ? $snapshot['score'] : array();
	}

	/**
	 * The name the two kinds of checks go by.
	 *
	 * @return array<string,string>
	 */
	private static function kinds(): array {
		return array(
			'seo'         => __( 'SEO:', 'seosonar' ),
			'readability' => __( 'Readability:', 'seosonar' ),
		);
	}

	/**
	 * Share of checks passed, between 0 and 100.
	 *
	 * @param array $score Score of a snapshot.
	 */
	private static function percent( array $score ): int {
		$total = isset( $score['total'] ) ? (int) $score['total'] : 0;
		$good  = isset( $score['good'] ) ? (int) $score['good'] : 0;
		return $total > 0 ? (int) max( 0, min( 100, round( 100 * $good / $total ) ) ) : 0;
	}

	/**
	 * The score icon: three bars that rise, as Kais drew them (17/11/2026).
	 * Three green bars for good, two orange and one grey for "to improve",
	 * one red and two grey for a problem, three empty outlined bars when
	 * there is no score yet. The number of bars that are lit changes with
	 * the state, not only the colour. The stylesheet lights them from the
	 * state of the element around the icon (BARS_CSS), so a change of state
	 * never needs new markup.
	 */
	const BARS_SVG = '<svg viewBox="0 0 24 24" width="%1$d" height="%1$d" focusable="false"><rect class="nxp-b nxp-b1" x="3" y="14" width="4.5" height="7" rx="1.4"></rect><rect class="nxp-b nxp-b2" x="9.75" y="9" width="4.5" height="12" rx="1.4"></rect><rect class="nxp-b nxp-b3" x="16.5" y="4" width="4.5" height="17" rx="1.4"></rect><g class="nxp-none"><rect x="3.7" y="14.7" width="3.1" height="5.6" rx="1"></rect><rect x="10.45" y="9.7" width="3.1" height="10.6" rx="1"></rect><rect x="17.2" y="4.7" width="3.1" height="15.6" rx="1"></rect></g></svg>';

	/**
	 * Colours and hands of the score icon by state, shared by the stylesheet
	 * of the plugin and the few lines printed on the lists of posts.
	 */
	const BARS_CSS = '.nxp-bars{display:inline-flex;flex:none;--nxp-1:none;--nxp-2:none;--nxp-3:none;--nxp-line:inline}.nxp-bars svg{display:block}.nxp-bars .nxp-b{transition:fill .2s ease}.nxp-bars .nxp-b1{fill:var(--nxp-1)}.nxp-bars .nxp-b2{fill:var(--nxp-2)}.nxp-bars .nxp-b3{fill:var(--nxp-3)}.nxp-bars .nxp-none{display:var(--nxp-line);fill:none;stroke:#7b8696;stroke-width:1.4}.is-bad>.nxp-bars,.is-bad .nxp-bars{--nxp-1:#c62828;--nxp-2:#d9dee5;--nxp-3:#d9dee5;--nxp-line:none}.is-warn>.nxp-bars,.is-warn .nxp-bars{--nxp-1:#c2740a;--nxp-2:#c2740a;--nxp-3:#d9dee5;--nxp-line:none}.is-good>.nxp-bars,.is-good .nxp-bars{--nxp-1:#15803d;--nxp-2:#15803d;--nxp-3:#15803d;--nxp-line:none}@media (prefers-reduced-motion:reduce){.nxp-bars .nxp-b{transition:none}}';

	/**
	 * The score icon.
	 *
	 * @param int $size Width and height, in pixels.
	 * @return string Fixed SVG markup.
	 */
	public static function bars( int $size = 22 ): string {
		$size = max( 12, min( 48, $size ) );
		return '<span class="nxp-bars" aria-hidden="true">' . sprintf( self::BARS_SVG, $size ) . '</span>';
	}

	/**
	 * The bars of a score and its words.
	 *
	 * @param array  $score Score of one kind of checks.
	 * @param string $kind  seo or readability.
	 * @param bool   $link  True for a link that leads to the box.
	 * @return string Escaped markup, empty when there is nothing to score.
	 */
	private static function score_markup( array $score, string $kind, bool $link ): string {
		$kinds = self::kinds();
		if ( ! isset( $kinds[ $kind ] ) ) {
			return '';
		}
		$states = self::states();
		$state  = isset( $score['state'] ) && isset( $states[ $score['state'] ] ) ? (string) $score['state'] : '';
		$total  = isset( $score['total'] ) ? (int) $score['total'] : 0;
		if ( '' === $state || $total < 1 ) {
			return '';
		}
		$good = isset( $score['good'] ) ? (int) $score['good'] : 0;
		/* translators: 1: number of checks passed, 2: number of checks. */
		$told = sprintf( __( '%1$s of %2$s checks passed', 'seosonar' ), number_format_i18n( $good ), number_format_i18n( $total ) );

		$inner = sprintf(
			'%1$s<span class="nxp-score-text">%2$s <strong data-nxp-score-word>%3$s</strong></span> <span class="nxp-score-count" data-nxp-score-count>%4$s</span>',
			self::bars(),
			esc_html( $kinds[ $kind ] ),
			esc_html( $states[ $state ] ),
			/* translators: 1: number of checks passed, 2: number of checks. */
			esc_html( sprintf( __( '%1$s / %2$s', 'seosonar' ), number_format_i18n( $good ), number_format_i18n( $total ) ) )
		);

		return sprintf(
			$link ? '<a href="#seosonar" class="nxp-score is-%1$s" data-nxp-score="%4$s" title="%2$s">%3$s</a>' : '<span class="nxp-score is-%1$s" data-nxp-score="%4$s" title="%2$s">%3$s</span>',
			esc_attr( $state ),
			esc_attr( $told ),
			$inner,
			esc_attr( $kind )
		);
	}

	/**
	 * Loads the stylesheet and the small script of the panel on edit screens.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function assets( $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php', 'term.php' ), true ) || ! \SEOsonar\Roles::box() ) {
			return;
		}
		self::enqueue();
	}

	/**
	 * The stylesheet and the scripts of the panel, wherever it is shown:
	 * an edit screen of WordPress, or the editor of a page builder.
	 */
	public static function enqueue(): void {
		wp_enqueue_style( 'seosonar-admin', SEOSONAR_URL . 'assets/admin.css', array(), SEOSONAR_VERSION );
		wp_add_inline_style( 'seosonar-admin', self::title_icon_css() );
		wp_enqueue_script( 'seosonar-admin', SEOSONAR_URL . 'assets/admin.js', array(), SEOSONAR_VERSION, true );
		// In the block editor, a sidebar that opens from the top bar: the box
		// below stays, hidden, and keeps saving; the sidebar is a view onto it.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			wp_enqueue_script( 'seosonar-sidebar', SEOSONAR_URL . 'assets/sidebar.js', array( 'wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n' ), SEOSONAR_VERSION, true );
			// The logo as real SVG markup, so the sidebar and the Panels menu draw a true
			// icon element rather than a CSS background that some menus do not style.
			wp_localize_script( 'seosonar-sidebar', 'SEOsonarSidebar', array( 'icon' => Brand::logo( 20 ) ) );
			if ( function_exists( 'wp_set_script_translations' ) ) {
				wp_set_script_translations( 'seosonar-sidebar', 'seosonar' );
			}
		}
		// The media library, to choose the image a page is shared with.
		if ( function_exists( 'wp_enqueue_media' ) && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}

		/**
		 * Fires once the scripts of the SEO panel are asked for. A module
		 * that adds a part to the panel loads its own script here.
		 */
		do_action( 'seosonar_panel_scripts' );
	}

	/**
	 * The icon before the title of the box, drawn from the same shapes as the
	 * logo. Written in the code: nothing comes from the request.
	 */
	public static function title_icon_css(): string {
		$icon = 'background-image:url("' . Brand::data_uri() . '")';
		// The same icon heads the tabs SEOsonar adds to the data of a product.
		return '#seosonar-title::before{' . $icon . '}.nxp-tab-head::before{' . $icon . '}.seosonar-sb-logo{' . $icon . '}';
	}

	/**
	 * Adds the box to every viewable post type.
	 *
	 * @param string $post_type Post type of the screen.
	 */
	public static function register_box( $post_type ): void {
		$object = get_post_type_object( (string) $post_type );
		if ( ! $object || ! is_post_type_viewable( $object ) || ! \SEOsonar\Roles::box() ) {
			return;
		}
		// In the block editor the box is shown only in the sidebar, printed on its
		// own in the footer (render_standalone). A classic meta box here would leave
		// an empty "Meta Boxes" strip at the bottom of the page, so none is added.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return;
		}
		add_meta_box( 'seosonar', 'SEOsonar', array( __CLASS__, 'render_post' ), $post_type, 'normal', 'default' );
	}

	/**
	 * A tiny field the block-editor sidebar writes to so the editor knows the page
	 * changed when a SEO field is edited (the fields sit outside the post form).
	 * It only carries a timestamp; the SEO data itself is saved in the background.
	 */
	/**
	 * Keeps the "changed" flag out of wp_postmeta: the editor still marks the page
	 * changed, but nothing is written to the database for it. SEOsonar stores no
	 * post meta of its own.
	 *
	 * @param mixed  $check     Short-circuit value (null to proceed).
	 * @param int    $object_id The post.
	 * @param string $meta_key  The meta key.
	 * @return mixed True to skip the write for our flag; the value untouched otherwise.
	 */
	public static function skip_touch( $check, $object_id, $meta_key ) {
		unset( $object_id );
		return '_seosonar_touch' === $meta_key ? true : $check;
	}

	public static function register_touch(): void {
		register_meta(
			'post',
			'_seosonar_touch',
			array(
				'show_in_rest'  => true,
				'single'        => true,
				'type'          => 'string',
				'default'       => '',
				'auth_callback' => static function ( $allowed, $meta_key, $object_id ) {
					return current_user_can( 'edit_post', (int) $object_id );
				},
			)
		);
	}

	/**
	 * In the block editor, prints the box on its own in the footer, hidden, so the
	 * sidebar can lift it in without a classic meta box leaving an empty strip at the
	 * bottom. It is outside the post form; the sidebar saves it in the background.
	 */
	public static function render_standalone(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! method_exists( $screen, 'is_block_editor' ) || ! $screen->is_block_editor() || 'post' !== $screen->base ) {
			return;
		}
		global $post;
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$object = get_post_type_object( $post->post_type );
		if ( ! $object || ! is_post_type_viewable( $object ) || ! \SEOsonar\Roles::box() ) {
			return;
		}
		echo '<div id="seosonar" class="seosonar-standalone" hidden>';
		self::render_post( $post );
		echo '</div>';
	}

	/**
	 * Adds the fields to the edit screen of every viewable taxonomy.
	 */
	public static function register_term_fields(): void {
		if ( ! \SEOsonar\Roles::box() ) {
			return;
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( 'post_format' === $taxonomy->name || ! is_taxonomy_viewable( $taxonomy ) ) {
				continue;
			}
			add_action( $taxonomy->name . '_edit_form_fields', array( __CLASS__, 'render_term' ), 20, 1 );
		}
	}

	/**
	 * Prints the box of a post.
	 *
	 * @param \WP_Post $post Post being edited.
	 */
	public static function render_post( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		self::render_panel( 'post', (int) $post->ID );
	}

	/**
	 * Prints the panel of a post outside the edit screen of WordPress:
	 * in the editor of a page builder. Whoever calls it has checked that
	 * the person may edit that post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function print_post( int $post_id ): void {
		if ( $post_id > 0 && get_post( $post_id ) instanceof \WP_Post ) {
			self::render_panel( 'post', $post_id );
		}
	}

	/**
	 * Prints the panel of a term, as one row of its edit form.
	 *
	 * @param \WP_Term $term Term being edited.
	 */
	public static function render_term( $term ): void {
		if ( ! $term instanceof \WP_Term ) {
			return;
		}
		echo '<tr class="form-field seosonar-term"><th scope="row"><span class="seosonar-heading">SEOsonar</span></th><td>';
		self::render_panel( 'term', (int) $term->term_id );
		echo '</td></tr>';
	}

	/**
	 * What the panel shows, worked out as a visitor would see the page:
	 * never with the prices or the rights of whoever is editing.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 * @param array  $draft       Unsaved text.
	 */
	private static function snapshot( string $object_type, int $object_id, array $draft = array() ): ?array {
		return Visitor::run(
			static function () use ( $object_type, $object_id, $draft ) {
				return Panel::snapshot( $object_type, $object_id, $draft );
			}
		);
	}

	/**
	 * The panel: search preview, title, description, keyphrase, advanced.
	 * It works without JavaScript (the preview then shows the saved state);
	 * with it, the preview and the checks follow what is being typed.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	private static function render_panel( string $object_type, int $object_id ): void {
		$key = $object_type . ':' . $object_id;
		if ( isset( self::$shown[ $key ] ) ) {
			// Worked out a moment ago for the Publish box of this screen.
			$snapshot    = self::$shown[ $key ];
			self::$shown = array();
		} else {
			$snapshot = self::snapshot( $object_type, $object_id );
		}
		if ( null === $snapshot ) {
			return;
		}
		$stored    = Meta_Store::get( $object_type, $object_id );
		$context   = Context::for_object( $object_type, $object_id );
		$inherited = null !== $context ? Resolver::resolve( $context, true ) : null;

		$title_tpl = null !== $inherited ? (string) $inherited['title']['template'] : '';
		$desc_tpl  = null !== $inherited ? (string) $inherited['description']['template'] : '';
		$url_now   = null !== $inherited ? (string) $inherited['canonical']['value'] : '';
		$robots    = null !== $inherited ? (array) $inherited['robots']['value'] : array(
			'index'  => true,
			'follow' => true,
		);

		$states = self::states();
		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::PREVIEW,
			'nonce'  => wp_create_nonce( self::NONCE_ACTION ),
			'type'   => $object_type,
			'id'     => $object_id,
			'states' => $states,
			'score'  => $snapshot['score'],
			'scores' => array(
				'seo'         => self::score_of( $snapshot, 'seo' ),
				'readability' => self::score_of( $snapshot, 'readability' ),
			),
			'kinds'  => self::kinds(),
			// What the page inherits when its own choice is left on "inherit".
			'robots' => array(
				'index'  => ! empty( $robots['index'] ),
				'follow' => ! empty( $robots['follow'] ),
			),
			'forced' => Settings::is_forced_noindex(),
			'text'   => array(
				/* translators: 1: number of characters, 2: limit. */
				'length' => __( '%1$s / %2$s', 'seosonar' ),
				'hidden' => __( 'Kept out of search engines', 'seosonar' ),
				'failed' => __( 'The preview could not be updated. Save to see the result.', 'seosonar' ),
				/* translators: 1: number of checks passed, 2: number of checks. */
				'passed' => __( '%1$s of %2$s checks passed', 'seosonar' ),
				/* translators: %1$s: the number 1. */
				'passed_one'        => __( '%1$s check passed', 'seosonar' ),
				/* translators: %1$s: number of checks, more than one. */
				'passed_many'       => __( '%1$s checks passed', 'seosonar' ),
				// The line under "Social preview" and under "Advanced": what applies now.
				'social_title_own'  => __( 'Title: written here', 'seosonar' ),
				'social_title_auto' => __( 'Title: the SEO title', 'seosonar' ),
				'social_image_own'  => __( 'Image: chosen here', 'seosonar' ),
				'social_image_auto' => __( 'Image: found by itself', 'seosonar' ),
				'social_image_none' => __( 'Image: none', 'seosonar' ),
				/* translators: 1: index or noindex, 2: follow or nofollow. */
				'robots'            => __( 'Search engines: %1$s, %2$s', 'seosonar' ),
				'canonical_auto'    => __( 'Canonical: automatic', 'seosonar' ),
				'canonical_own'     => __( 'Canonical: set here', 'seosonar' ),
				'suggest'           => __( 'Suggest from Google', 'seosonar' ),
				'suggest_wait'      => __( 'Asking Google…', 'seosonar' ),
				'suggest_none'      => __( 'No ideas came back. Try a shorter keyphrase.', 'seosonar' ),
				'suggest_empty'     => __( 'Type a focus keyphrase first.', 'seosonar' ),
				'suggest_full'      => __( 'The related keyphrases are all filled.', 'seosonar' ),
				'suggest_add'       => __( 'Add as related keyphrase', 'seosonar' ),
			),
			'suggest' => 'seosonar_keyphrase_suggest',
			// 1.5.0: the checks shown under the field they are about, and what a field says when all of its checks are good.
			'hints'   => array(
				'ok'    => Panel::place_texts(),
				'first' => array_values( array_filter( (array) $snapshot['checks'], static function ( $check ) {
					return is_array( $check ) && isset( $check['at'] );
				} ) ),
			),
		);

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<div class="seosonar-panel" data-nxp="<?php echo esc_attr( (string) wp_json_encode( $config ) ); ?>">

			<div class="nxp-frame">
			<div class="nxp-top">
			<div class="nxp-fields">

			<?php
			/**
			 * Fires above the fields of the SEO panel. A module prints its
			 * own tools here.
			 *
			 * @param string $object_type post or term.
			 * @param int    $object_id   Object ID.
			 */
			do_action( 'seosonar_panel_before_fields', $object_type, $object_id );
			self::render_category_note( $inherited );
			?>

			<div class="nxp-field">
				<div class="nxp-field-head">
					<label class="nxp-label" for="nxp-field-title"><?php esc_html_e( 'SEO title', 'seosonar' ); ?></label>
					<?php self::render_variables( 'nxp-field-title' ); ?>
				</div>
				<input type="text" class="large-text" id="nxp-field-title" name="seosonar[title]" value="<?php echo esc_attr( $stored['title'] ); ?>" placeholder="<?php echo esc_attr( $title_tpl ); ?>" maxlength="300" data-nxp-draft="seo_title" />
				<?php self::render_bar( 'title', $snapshot['title'], $config['text']['length'] ); ?>
				<p class="description"><?php echo esc_html( self::template_hint( $inherited, 'title' ) ); ?></p>
				<label class="nxp-tick nxp-plain-title">
					<input type="hidden" name="seosonar[no_site_name]" value="0" />
					<input type="checkbox" id="nxp-field-no-site-name" name="seosonar[no_site_name]" value="1" data-nxp-draft="no_site_name" <?php checked( Meta_Store::no_site_name( $stored ) ); ?> />
					<?php esc_html_e( 'Leave the site name out of the title of this page', 'seosonar' ); ?>
				</label>
			</div>

			<div class="nxp-field">
				<div class="nxp-field-head">
					<label class="nxp-label" for="nxp-field-description"><?php esc_html_e( 'Meta description', 'seosonar' ); ?></label>
					<?php self::render_variables( 'nxp-field-description' ); ?>
				</div>
				<textarea class="large-text" rows="3" id="nxp-field-description" name="seosonar[description]" placeholder="<?php echo esc_attr( $desc_tpl ); ?>" maxlength="1000" data-nxp-draft="seo_description"><?php echo esc_textarea( $stored['description'] ); ?></textarea>
				<?php self::render_bar( 'description', $snapshot['description'], $config['text']['length'] ); ?>
				<p class="description"><?php echo esc_html( self::template_hint( $inherited, 'description' ) ); ?></p>
			</div>

			<div class="nxp-field">
				<div class="nxp-field-head">
					<label class="nxp-label" for="nxp-field-keyphrase"><?php esc_html_e( 'Focus keyphrase', 'seosonar' ); ?></label>
				</div>
				<input type="text" class="large-text" id="nxp-field-keyphrase" name="seosonar[keyphrase]" value="<?php echo esc_attr( (string) $snapshot['keyphrase'] ); ?>" maxlength="120" data-nxp-draft="keyphrase" />
				<p class="description"><?php esc_html_e( 'The words you want this page to be found for. The checks below tell you where they appear.', 'seosonar' ); ?></p>
			</div>

			<?php self::render_related_fields( $stored ); ?>

			</div><!-- .nxp-fields -->

			<aside class="nxp-preview" data-view="mobile" aria-label="<?php esc_attr_e( 'Search preview', 'seosonar' ); ?>">
				<div class="nxp-head">
					<span class="nxp-label"><?php esc_html_e( 'Search preview', 'seosonar' ); ?></span>
					<span class="nxp-views" role="group" aria-label="<?php esc_attr_e( 'Preview size', 'seosonar' ); ?>">
						<button type="button" class="nxp-view is-current" data-view="mobile" aria-pressed="true"><?php esc_html_e( 'Mobile', 'seosonar' ); ?></button>
						<button type="button" class="nxp-view" data-view="desktop" aria-pressed="false"><?php esc_html_e( 'Desktop', 'seosonar' ); ?></button>
					</span>
				</div>
				<?php self::render_result( $snapshot, $config['text']['hidden'] ); ?>
				<p class="nxp-status" aria-live="polite"></p>
				<p class="nxp-preview-note"><?php esc_html_e( 'Changes as you type.', 'seosonar' ); ?></p>
				<?php
				/**
				 * Fires under the search preview of the SEO panel. A module
				 * prints what it knows of this page here.
				 *
				 * @param string $object_type post or term.
				 * @param int    $object_id   Object ID.
				 */
				do_action( 'seosonar_panel_after_preview', $object_type, $object_id );
				?>
			</aside>

			</div><!-- .nxp-top -->

			<?php self::render_analysis( $snapshot, $states ); ?>

			<?php self::render_social( $snapshot, $stored, $config['text'] ); ?>

			<?php
			/**
			 * Fires between the folded sections of the SEO panel. A module
			 * prints its own section here.
			 *
			 * @param string $object_type post or term.
			 * @param int    $object_id   Object ID.
			 */
			do_action( 'seosonar_panel_folds', $object_type, $object_id );
			if ( 'term' === $object_type ) {
				self::render_items( $object_id, $stored );
			}
			?>

			<details class="nxp-fold nxp-advanced">
				<?php
				echo wp_kses( self::fold_head( 'advanced', __( 'Advanced', 'seosonar' ), self::advanced_state( $stored, $robots, $config['text'] ) ), \SEOsonar\Kses::admin() );
				?>
				<div class="nxp-fold-body">

				<?php if ( 'post' === $object_type ) : ?>
				<div class="nxp-field nxp-cornerstone">
					<label class="nxp-tick">
						<input type="hidden" name="seosonar[cornerstone]" value="0" />
						<input type="checkbox" id="nxp-field-cornerstone" name="seosonar[cornerstone]" value="1" <?php checked( Meta_Store::cornerstone( $stored ) ); ?> />
						<?php esc_html_e( 'Key page of the site', 'seosonar' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'For the few pages you most want found. A key page comes first among the pages suggested for a link, and Tools, Site structure tells you when it has not been updated for a long time or when no page links to it.', 'seosonar' ); ?></p>
				</div>
				<?php endif; ?>

				<div class="nxp-field">
					<span class="nxp-label" id="nxp-field-robots-label"><?php esc_html_e( 'Search engines', 'seosonar' ); ?></span>
					<div class="nxp-row" role="group" aria-labelledby="nxp-field-robots-label">
						<?php
						echo wp_kses( self::select(
							'nxp-field-index',
							'seosonar[index]',
							$stored['robots'],
							'index',
							__( 'Index', 'seosonar' ),
							__( 'Noindex', 'seosonar' ),
							! empty( $robots['index'] ) ? __( 'Inherit (index)', 'seosonar' ) : __( 'Inherit (noindex)', 'seosonar' )
						), \SEOsonar\Kses::admin() );
						echo ' ';
						echo wp_kses( self::select(
							'nxp-field-follow',
							'seosonar[follow]',
							$stored['robots'],
							'follow',
							__( 'Follow', 'seosonar' ),
							__( 'Nofollow', 'seosonar' ),
							! empty( $robots['follow'] ) ? __( 'Inherit (follow)', 'seosonar' ) : __( 'Inherit (nofollow)', 'seosonar' )
						), \SEOsonar\Kses::admin() );
						?>
					</div>
					<div class="nxp-row">
						<?php foreach ( self::RESTRICTIONS as $flag ) : ?>
							<label class="nxp-tick">
								<input type="hidden" name="seosonar[<?php echo esc_attr( $flag ); ?>]" value="0" />
								<input type="checkbox" name="seosonar[<?php echo esc_attr( $flag ); ?>]" value="1" <?php checked( ! empty( $stored['robots'][ $flag ] ) ); ?> />
								<code><?php echo esc_html( $flag ); ?></code>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="description">
						<?php
						echo esc_html(
							Settings::is_forced_noindex()
								? __( 'This site currently keeps search engines out, so every page is noindex whatever is chosen here.', 'seosonar' )
								: __( 'Tick a restriction to add it to this page only: no cached copy, no text snippet, no image indexing.', 'seosonar' )
						);
						?>
					</p>
				</div>

				<?php if ( null !== $context && self::has_breadcrumb_title( $context ) ) : ?>
					<div class="nxp-field">
						<label class="nxp-label" for="nxp-field-breadcrumb"><?php esc_html_e( 'Breadcrumb title', 'seosonar' ); ?></label>
						<input type="text" class="large-text" id="nxp-field-breadcrumb" name="seosonar[breadcrumb_title]" value="<?php echo esc_attr( isset( $stored['extra']['breadcrumb_title'] ) ? (string) $stored['extra']['breadcrumb_title'] : '' ); ?>" maxlength="120" />
						<p class="description"><?php esc_html_e( 'A shorter name for this page in breadcrumbs. Leave empty to use its title.', 'seosonar' ); ?></p>
					</div>
				<?php endif; ?>

				<div class="nxp-field">
					<label class="nxp-label" for="nxp-field-canonical"><?php esc_html_e( 'Canonical URL', 'seosonar' ); ?></label>
					<input type="url" class="large-text code" id="nxp-field-canonical" name="seosonar[canonical]" value="<?php echo esc_attr( $stored['canonical'] ); ?>" placeholder="<?php echo esc_attr( $url_now ); ?>" maxlength="2083" data-nxp-draft="canonical" />
					<p class="description"><?php esc_html_e( 'Leave empty for the automatic canonical. Fill in only when this content duplicates another page.', 'seosonar' ); ?></p>
				</div>
				</div><!-- .nxp-fold-body -->
			</details>
			</div><!-- .nxp-frame -->
		</div>
		<?php
	}

	/**
	 * The line under the title or the description field: what the page
	 * follows while the field is left empty. It names the category when the
	 * template comes from one, so that the line never points to the wrong place.
	 *
	 * @param array|null $inherited What the page inherits.
	 * @param string     $field     title or description.
	 */
	private static function template_hint( ?array $inherited, string $field ): string {
		if ( null !== $inherited && isset( $inherited[ $field ]['source'], $inherited[ $field ]['term'] ) && 'category' === $inherited[ $field ]['source'] ) {
			$term = get_term( (int) $inherited[ $field ]['term'] );
			if ( $term instanceof \WP_Term && '' !== (string) $term->name ) {
				/* translators: %s: name of a category. */
				return sprintf( __( 'Leave empty to use the template of its category "%s".', 'seosonar' ), $term->name );
			}
		}
		return __( 'Leave empty to use the template of this content type.', 'seosonar' );
	}

	/**
	 * The note above the fields of a page whose category gives it a title or a description.
	 *
	 * @param array|null $inherited What the page inherits.
	 */
	private static function render_category_note( ?array $inherited ): void {
		if ( null === $inherited ) {
			return;
		}
		$terms = array();
		foreach ( array( 'title', 'description' ) as $field ) {
			if ( isset( $inherited[ $field ]['source'], $inherited[ $field ]['term'] ) && 'category' === $inherited[ $field ]['source'] ) {
				$terms[ $field ] = (int) $inherited[ $field ]['term'];
			}
		}
		if ( empty( $terms ) ) {
			return;
		}
		$link = static function ( int $term_id ): string {
			$term = get_term( $term_id );
			if ( ! $term instanceof \WP_Term ) {
				return '';
			}
			$edit = current_user_can( 'edit_term', $term_id ) ? get_edit_term_link( $term ) : '';
			return is_string( $edit ) && '' !== $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $term->name ) . '</a>' : esc_html( $term->name );
		};
		$lines = array();
		if ( isset( $terms['title'], $terms['description'] ) && $terms['title'] === $terms['description'] ) {
			/* translators: %s: name of a category. */
			$lines[] = sprintf( esc_html__( 'While they are left empty, the title and the description of this page follow the templates of its category %s.', 'seosonar' ), $link( $terms['title'] ) );
		} else {
			if ( isset( $terms['title'] ) ) {
				/* translators: %s: name of a category. */
				$lines[] = sprintf( esc_html__( 'While it is left empty, the title of this page follows the template of its category %s.', 'seosonar' ), $link( $terms['title'] ) );
			}
			if ( isset( $terms['description'] ) ) {
				/* translators: %s: name of a category. */
				$lines[] = sprintf( esc_html__( 'While it is left empty, the description of this page follows the template of its category %s.', 'seosonar' ), $link( $terms['description'] ) );
			}
		}
		echo '<p class="description nxp-from-category">' . wp_kses( implode( ' ', $lines ), \SEOsonar\Kses::admin() ) . '</p>';
	}

	/**
	 * On the screen of a category: the title and the description it
	 * gives to its own pages.
	 *
	 * @param int   $term_id Term ID.
	 * @param array $stored  Stored values of the term.
	 */
	private static function render_items( int $term_id, array $stored ): void {
		$term = get_term( $term_id );
		if ( ! $term instanceof \WP_Term ) {
			return;
		}
		$types = Item_Templates::post_types( $term->taxonomy );
		if ( empty( $types ) ) {
			return;
		}
		$labels = array();
		foreach ( $types as $post_type ) {
			$object   = get_post_type_object( $post_type );
			$labels[] = $object ? (string) $object->labels->name : $post_type;
		}
		$title       = isset( $stored['extra'][ Item_Templates::TITLE ] ) ? (string) $stored['extra'][ Item_Templates::TITLE ] : '';
		$description = isset( $stored['extra'][ Item_Templates::DESCRIPTION ] ) ? (string) $stored['extra'][ Item_Templates::DESCRIPTION ] : '';
		$inherited   = Item_Templates::inherited_by( $term, $types[0] );

		if ( '' !== $title && '' !== $description ) {
			$state = __( 'Their own title and description', 'seosonar' );
		} elseif ( '' !== $title ) {
			$state = __( 'Their own title', 'seosonar' );
		} elseif ( '' !== $description ) {
			$state = __( 'Their own description', 'seosonar' );
		} else {
			$state = __( 'As the rest of the site', 'seosonar' );
		}
		?>
		<details class="nxp-fold nxp-items"<?php echo '' !== $title || '' !== $description ? ' open' : ''; ?>>
			<?php
			/* translators: %s: a kind of page, in the plural: Products, Posts. */
			echo wp_kses( self::fold_head( 'items', sprintf( __( '%s of this category', 'seosonar' ), implode( ', ', $labels ) ), $state ), \SEOsonar\Kses::admin() );
			?>
			<div class="nxp-fold-body">
				<p class="description"><?php esc_html_e( 'A title and a description for every page sorted into this category or into one of its sub-categories. A page that has its own keeps it, and a sub-category that sets its own comes first. Leave a field empty to follow what is shown in grey.', 'seosonar' ); ?></p>
				<div class="nxp-field">
					<div class="nxp-field-head">
						<label class="nxp-label" for="nxp-field-items-title"><?php esc_html_e( 'SEO title of its pages', 'seosonar' ); ?></label>
						<?php self::render_variables( 'nxp-field-items-title' ); ?>
					</div>
					<input type="text" class="large-text" id="nxp-field-items-title" name="seosonar[<?php echo esc_attr( Item_Templates::TITLE ); ?>]" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php echo esc_attr( $inherited['title'] ); ?>" maxlength="300" />
				</div>
				<div class="nxp-field">
					<div class="nxp-field-head">
						<label class="nxp-label" for="nxp-field-items-description"><?php esc_html_e( 'Meta description of its pages', 'seosonar' ); ?></label>
						<?php self::render_variables( 'nxp-field-items-description' ); ?>
					</div>
					<textarea class="large-text" id="nxp-field-items-description" name="seosonar[<?php echo esc_attr( Item_Templates::DESCRIPTION ); ?>]" rows="2" placeholder="<?php echo esc_attr( $inherited['description'] ); ?>" maxlength="500"><?php echo esc_textarea( $description ); ?></textarea>
					<p class="description">
						<?php
						/* translators: 1: the variable %title%, 2: the variable %excerpt%, 3: the variable %category%. They are shown as they are, to be typed in the field. */
						echo esc_html( sprintf( __( 'Write it with variables, so that each page gets its own text: %1$s, %2$s, %3$s… One fixed sentence would give every page the same description.', 'seosonar' ), '%title%', '%excerpt%', '%category%' ) );
						?>
					</p>
				</div>
				<?php
				$sample  = Item_Templates::sample( $term );
				$context = $sample > 0 ? Context::for_object( 'post', $sample ) : null;
				if ( null !== $context ) :
					$now = Resolver::resolve( $context, true );
					?>
					<div class="nxp-items-sample">
						<?php /* translators: %s: title of a page. */ ?>
						<span class="nxp-label"><?php echo esc_html( sprintf( __( 'As saved now, for "%s":', 'seosonar' ), wp_strip_all_tags( get_the_title( $sample ) ) ) ); ?></span>
						<p class="nxp-items-title"><?php echo esc_html( (string) $now['title']['value'] ); ?></p>
						<p class="nxp-items-description"><?php echo esc_html( (string) $now['description']['value'] ); ?></p>
					</div>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'No published page is in this category yet: nothing to show an example on.', 'seosonar' ); ?></p>
				<?php endif; ?>
			</div>
		</details>
		<?php
	}

	/**
	 * The head of a section that folds: an icon, its name, a line saying
	 * what applies now, and an arrow. It is the summary of a details
	 * element, so it opens and closes without any script.
	 *
	 * @param string $id    social, items or advanced.
	 * @param string $name  Name of the section.
	 * @param string $state What applies now, in a few words.
	 * @return string Escaped markup.
	 */
	public static function fold_head( string $id, string $name, string $state ): string {
		$icons = array(
			'links'    => '<path d="M10 14a4 4 0 0 0 5.66 0l3-3a4 4 0 0 0-5.66-5.66l-1 1"></path><path d="M14 10a4 4 0 0 0-5.66 0l-3 3a4 4 0 0 0 5.66 5.66l1-1"></path>',
			'schema'   => '<path d="M8 4H6a2 2 0 0 0-2 2v4a2 2 0 0 1-2 2 2 2 0 0 1 2 2v4a2 2 0 0 0 2 2h2"></path><path d="M16 4h2a2 2 0 0 1 2 2v4a2 2 0 0 0 2 2 2 2 0 0 0-2 2v4a2 2 0 0 1-2 2h-2"></path>',
			'social'   => '<circle cx="18" cy="5" r="3"></circle><circle cx="6" cy="12" r="3"></circle><circle cx="18" cy="19" r="3"></circle><path d="M8.6 13.5l6.8 4M15.4 6.5l-6.8 4"></path>',
			'items'    => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><path d="M8 13h8M8 16h5"></path>',
			'advanced' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12"></path><circle cx="16" cy="6" r="2"></circle><circle cx="10" cy="12" r="2"></circle><circle cx="18" cy="18" r="2"></circle>',
		);
		$icon  = isset( $icons[ $id ] ) ? $icons[ $id ] : '';
		return '<summary class="nxp-fold-head">'
			. '<span class="nxp-fold-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false">' . $icon . '</svg></span>'
			. '<span class="nxp-fold-text"><span class="nxp-fold-name">' . esc_html( $name ) . '</span><span class="nxp-fold-state" data-nxp-state="' . esc_attr( $id ) . '">' . esc_html( $state ) . '</span></span>'
			. '<span class="nxp-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M6 9l6 6 6-6"></path></svg></span>'
			. '</summary>';
	}

	/**
	 * What a shared page shows now, in a few words.
	 *
	 * @param bool  $own_title Whether a social title is written for this page.
	 * @param bool  $own_image Whether an image is chosen for this page.
	 * @param bool  $has_image Whether the page is shared with an image at all.
	 * @param array $text      Words of the panel.
	 */
	private static function social_state( bool $own_title, bool $own_image, bool $has_image, array $text ): string {
		$image = 'social_image_none';
		if ( $own_image ) {
			$image = 'social_image_own';
		} elseif ( $has_image ) {
			$image = 'social_image_auto';
		}
		return $text[ $own_title ? 'social_title_own' : 'social_title_auto' ] . ' · ' . $text[ $image ];
	}

	/**
	 * What search engines are told about this page now, in a few words.
	 *
	 * @param array $stored    Stored values of the item.
	 * @param array $inherited Robots the page inherits: index, follow.
	 * @param array $text      Words of the panel.
	 */
	private static function advanced_state( array $stored, array $inherited, array $text ): string {
		$own    = isset( $stored['robots'] ) && is_array( $stored['robots'] ) ? $stored['robots'] : array();
		$index  = isset( $own['index'] ) ? (bool) $own['index'] : ! empty( $inherited['index'] );
		$follow = isset( $own['follow'] ) ? (bool) $own['follow'] : ! empty( $inherited['follow'] );
		if ( Settings::is_forced_noindex() ) {
			$index  = false;
			$follow = false;
		}
		$canonical = isset( $stored['canonical'] ) && '' !== (string) $stored['canonical'];
		return sprintf( $text['robots'], $index ? 'index' : 'noindex', $follow ? 'follow' : 'nofollow' ) . ' · ' . $text[ $canonical ? 'canonical_own' : 'canonical_auto' ];
	}

	/**
	 * Whether the breadcrumbs of this page are written by the plugin, so a
	 * breadcrumb title would be used.
	 *
	 * @param Context $context The item.
	 */
	private static function has_breadcrumb_title( Context $context ): bool {
		/**
		 * Filters whether an item can have a breadcrumb title. A module that
		 * writes breadcrumbs answers true for the pages it covers, and reads
		 * the title from the item's extra values ("breadcrumb_title").
		 *
		 * @param bool    $supported False: no breadcrumbs are written for it.
		 * @param Context $context   The item.
		 */
		return (bool) apply_filters( 'seosonar_breadcrumb_title_supported', false, $context );
	}

	/**
	 * The result as a search engine shows it.
	 *
	 * @param array  $snapshot Preview data.
	 * @param string $hidden   Words shown when the page is kept out.
	 */
	private static function render_result( array $snapshot, string $hidden ): void {
		$site  = isset( $snapshot['site'] ) && is_array( $snapshot['site'] ) ? $snapshot['site'] : array();
		$name  = isset( $site['name'] ) ? (string) $site['name'] : '';
		$icon  = isset( $site['icon'] ) ? (string) $site['icon'] : '';
		$image = isset( $snapshot['image'] ) ? (string) $snapshot['image'] : '';
		$lines = array();
		foreach ( isset( $snapshot['details'] ) && is_array( $snapshot['details'] ) ? $snapshot['details'] : array() as $detail ) {
			if ( is_array( $detail ) && isset( $detail['label'], $detail['value'] ) && '' !== (string) $detail['value'] ) {
				$lines[] = $detail;
			}
		}
		?>
		<div class="nxp-result<?php echo empty( $snapshot['indexable'] ) ? ' is-hidden' : ''; ?>">
			<div class="nxp-site">
				<span class="nxp-icon" aria-hidden="true">
					<?php if ( '' !== $icon ) : ?>
						<img src="<?php echo esc_url( $icon ); ?>" alt="" width="28" height="28" />
					<?php else : ?>
						<?php echo esc_html( function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $name, 0, 1 ) ) : strtoupper( substr( $name, 0, 1 ) ) ); ?>
					<?php endif; ?>
				</span>
				<span class="nxp-site-text">
					<span class="nxp-site-name" data-nxp="site"><?php echo esc_html( $name ); ?></span>
					<span class="nxp-url" data-nxp="trail"><?php echo esc_html( implode( ' › ', array_map( 'strval', (array) $snapshot['trail'] ) ) ); ?></span>
				</span>
			</div>
			<div class="nxp-main">
				<div class="nxp-text">
					<div class="nxp-title" data-nxp="title"><?php echo esc_html( (string) $snapshot['title']['value'] ); ?></div>
					<div class="nxp-desc" data-nxp="description"><?php echo esc_html( (string) $snapshot['description']['value'] ); ?></div>
				</div>
				<?php if ( '' !== $image ) : ?>
					<img class="nxp-image" src="<?php echo esc_url( $image ); ?>" alt="" width="92" height="92" loading="lazy" />
				<?php endif; ?>
			</div>
			<dl class="nxp-details" data-nxp="details"<?php echo empty( $lines ) ? ' hidden' : ''; ?>>
				<?php foreach ( $lines as $line ) : ?>
					<div><dt><?php echo esc_html( (string) $line['label'] ); ?></dt><dd><?php echo esc_html( (string) $line['value'] ); ?></dd></div>
				<?php endforeach; ?>
			</dl>
			<p class="nxp-flag" data-nxp="flag"<?php echo empty( $snapshot['indexable'] ) ? '' : ' hidden'; ?>><?php echo esc_html( $hidden ); ?></p>
		</div>
		<?php
	}

	/**
	 * Length of a title or description against its limit.
	 *
	 * @param string $what   title or description.
	 * @param array  $data   value, length, limit, state.
	 * @param string $format "%1$s / %2$s".
	 */
	private static function render_bar( string $what, array $data, string $format ): void {
		$length = (int) $data['length'];
		$limit  = max( 1, (int) $data['limit'] );
		$state  = in_array( $data['state'], array( 'good', 'warn', 'bad' ), true ) ? $data['state'] : 'warn';
		?>
		<div class="nxp-meter is-<?php echo esc_attr( $state ); ?>" data-nxp-meter="<?php echo esc_attr( $what ); ?>">
			<span class="nxp-bar" aria-hidden="true"><span style="width:<?php echo (int) min( 100, round( 100 * $length / $limit ) ); ?>%"></span></span>
			<span class="nxp-count"><?php echo esc_html( sprintf( $format, number_format_i18n( $length ), number_format_i18n( $limit ) ) ); ?></span>
		</div>
		<?php
	}

	/**
	 * The list of checks.
	 *
	 * @param array $snapshot Preview data.
	 * @param array $states   State => word read by screen readers.
	 */
	/**
	 * How the page looks when it is shared, and what to change about it.
	 *
	 * @param array $snapshot Preview and checks.
	 * @param array $stored   Stored values of the item.
	 * @param array $text     Words of the panel, as the script gets them.
	 */
	private static function render_social( array $snapshot, array $stored, array $text ): void {
		$social = isset( $snapshot['social'] ) && is_array( $snapshot['social'] ) ? $snapshot['social'] : array();
		if ( empty( $social['enabled'] ) ) {
			return;
		}
		$extra = isset( $stored['extra'] ) && is_array( $stored['extra'] ) ? $stored['extra'] : array();
		$value = static function ( string $key ) use ( $extra ): string {
			return isset( $extra[ $key ] ) && is_scalar( $extra[ $key ] ) ? (string) $extra[ $key ] : '';
		};
		$image = isset( $social['image'] ) ? (string) $social['image'] : '';
		$own   = absint( $value( 'social_image' ) );
		?>
		<details class="nxp-fold nxp-social">
			<?php
			echo wp_kses( self::fold_head( 'social', __( 'Social preview', 'seosonar' ), self::social_state( '' !== $value( 'social_title' ), $own > 0, '' !== $image, $text ) ), \SEOsonar\Kses::admin() );
			?>
			<div class="nxp-fold-body">

			<div class="nxp-share" data-network="facebook">
				<div class="nxp-head">
					<span class="nxp-label"><?php esc_html_e( 'When this page is shared', 'seosonar' ); ?></span>
					<span class="nxp-views" role="group" aria-label="<?php esc_attr_e( 'Network', 'seosonar' ); ?>">
						<button type="button" class="nxp-network is-current" data-network="facebook" aria-pressed="true">Facebook</button>
						<button type="button" class="nxp-network" data-network="x" aria-pressed="false">X</button>
					</span>
				</div>
				<div class="nxp-card">
					<div class="nxp-card-image<?php echo '' === $image ? ' is-empty' : ''; ?>" data-nxp="social-frame">
						<?php if ( '' !== $image ) : ?>
							<img src="<?php echo esc_url( $image ); ?>" alt="" loading="lazy" data-nxp="social-image" />
						<?php else : ?>
							<img alt="" loading="lazy" data-nxp="social-image" hidden />
						<?php endif; ?>
						<span class="nxp-card-none"><?php esc_html_e( 'No image', 'seosonar' ); ?></span>
					</div>
					<div class="nxp-card-text">
						<span class="nxp-card-host" data-nxp="social-host"><?php echo esc_html( isset( $social['host'] ) ? (string) $social['host'] : '' ); ?></span>
						<span class="nxp-card-title" data-nxp="social-title"><?php echo esc_html( isset( $social['title'] ) ? (string) $social['title'] : '' ); ?></span>
						<span class="nxp-card-description" data-nxp="social-description"><?php echo esc_html( isset( $social['description'] ) ? (string) $social['description'] : '' ); ?></span>
					</div>
				</div>
			</div>

			<div class="nxp-field">
				<label class="nxp-label" for="nxp-field-social-title"><?php esc_html_e( 'Social title', 'seosonar' ); ?></label>
				<input type="text" class="large-text" id="nxp-field-social-title" name="seosonar[social_title]" value="<?php echo esc_attr( $value( 'social_title' ) ); ?>" maxlength="300" data-nxp-draft="social_title" />
				<p class="description"><?php esc_html_e( 'Leave empty to share the page with its SEO title.', 'seosonar' ); ?></p>
			</div>

			<div class="nxp-field">
				<label class="nxp-label" for="nxp-field-social-description"><?php esc_html_e( 'Social description', 'seosonar' ); ?></label>
				<textarea class="large-text" rows="2" id="nxp-field-social-description" name="seosonar[social_description]" maxlength="500" data-nxp-draft="social_description"><?php echo esc_textarea( $value( 'social_description' ) ); ?></textarea>
				<p class="description"><?php esc_html_e( 'Leave empty to share the page with its meta description.', 'seosonar' ); ?></p>
			</div>

			<div class="nxp-field">
				<span class="nxp-label" id="nxp-field-social-image-label"><?php esc_html_e( 'Social image', 'seosonar' ); ?></span>
				<div class="nxp-media" data-nxp-media role="group" aria-labelledby="nxp-field-social-image-label">
					<input type="hidden" id="nxp-field-social-image" name="seosonar[social_image]" value="<?php echo esc_attr( $own > 0 ? (string) $own : '' ); ?>" data-nxp-draft="social_image" data-nxp-media-id />
					<button type="button" class="button" data-nxp-media-choose data-title="<?php esc_attr_e( 'Choose the image to share', 'seosonar' ); ?>" data-button="<?php esc_attr_e( 'Use this image', 'seosonar' ); ?>"><?php esc_html_e( 'Choose an image', 'seosonar' ); ?></button>
					<button type="button" class="button-link nxp-media-remove" data-nxp-media-remove<?php echo $own > 0 ? '' : ' hidden'; ?>><?php esc_html_e( 'Remove', 'seosonar' ); ?></button>
				</div>
				<p class="description"><?php esc_html_e( 'Leave empty to use the main image of the page, then the default image of the site. Best at 1200 by 630 pixels.', 'seosonar' ); ?></p>
			</div>
			</div><!-- .nxp-fold-body -->
		</details>
		<?php
	}

	/**
	 * The two lists of checks, SEO and readability, each behind its tab.
	 * Without JavaScript both are shown, one under the other.
	 *
	 * @param array $snapshot Preview and checks.
	 * @param array $states   The three states, in words.
	 */
	private static function render_analysis( array $snapshot, array $states ): void {
		$lists = array(
			'seo'         => (array) $snapshot['checks'],
			'readability' => isset( $snapshot['readability']['checks'] ) ? (array) $snapshot['readability']['checks'] : array(),
		);

		echo '<section class="nxp-analysis" aria-label="' . esc_attr__( 'Checks', 'seosonar' ) . '"><div class="nxp-tabs" role="tablist">';
		foreach ( array_keys( $lists ) as $index => $kind ) {
			$score = self::score_markup( self::score_of( $snapshot, $kind ), $kind, false );
			if ( '' === $score ) {
				// Nothing to score yet: the tab still says what it holds.
				$score = '<span class="nxp-score" data-nxp-score="' . esc_attr( $kind ) . '"><span class="nxp-score-text">' . esc_html( rtrim( self::kinds()[ $kind ], ': ' ) ) . '</span></span>';
			}
			printf(
				'<button type="button" class="nxp-tab%1$s" role="tab" id="nxp-tab-%2$s" aria-controls="nxp-pane-%2$s" aria-selected="%3$s" data-nxp-tab="%2$s">%4$s</button>',
				0 === $index ? ' is-current' : '',
				esc_attr( $kind ),
				0 === $index ? 'true' : 'false',
				wp_kses( $score, \SEOsonar\Kses::admin() )
			);
		}
		echo '</div>';

		foreach ( $lists as $kind => $checks ) {
			printf(
				'<div class="nxp-pane%1$s" role="tabpanel" id="nxp-pane-%2$s" aria-labelledby="nxp-tab-%2$s" data-nxp-pane="%2$s">',
				'seo' === $kind ? ' is-current' : '',
				esc_attr( $kind )
			);
			self::render_checks( $checks, $states, $kind );
			if ( 'seo' === $kind ) {
				self::render_related( isset( $snapshot['related'] ) && is_array( $snapshot['related'] ) ? $snapshot['related'] : array(), $states );
			}
			echo '</div>';
		}
		echo '</section>';
	}

	/**
	 * The related keyphrases: the ones written are shown, the empty ones
	 * wait behind "Add a related keyphrase".
	 *
	 * @param array $stored What is stored for the item.
	 */
	private static function render_related_fields( array $stored ): void {
		$filled  = 0;
		foreach ( Meta_Store::related_keys() as $key ) {
			if ( isset( $stored['extra'][ $key ] ) && '' !== (string) $stored['extra'][ $key ] ) {
				++$filled;
			}
		}
		echo '<div class="nxp-field nxp-related-fields" data-nxp-related-fields><div class="nxp-field-head"><span class="nxp-label" id="nxp-related-label">' . esc_html__( 'Related keyphrases', 'seosonar' ) . '</span></div>';
		echo '<div class="nxp-related-list" role="group" aria-labelledby="nxp-related-label">';
		foreach ( Meta_Store::related_keys() as $index => $key ) {
			$value = isset( $stored['extra'][ $key ] ) ? (string) $stored['extra'][ $key ] : '';
			printf(
				'<input type="text" class="large-text" id="nxp-field-%1$s" name="seosonar[%1$s]" value="%2$s" maxlength="120" data-nxp-draft="%1$s" aria-label="%3$s"%4$s />',
				esc_attr( $key ),
				esc_attr( $value ),
				/* translators: %s: number of the keyphrase, from 2 on. */
				esc_attr( sprintf( __( 'Keyphrase %s', 'seosonar' ), number_format_i18n( $index + 2 ) ) ),
				'' === $value ? ' hidden' : ''
			);
		}
		echo '</div>';
		echo '<div class="nxp-suggest" data-nxp-suggest>';
		echo '<button type="button" class="button button-small nxp-suggest-go" data-nxp-suggest-go>' . esc_html__( 'Suggest from Google', 'seosonar' ) . '</button>';
		echo '<span class="nxp-suggest-status" data-nxp-suggest-status role="status" aria-live="polite"></span>';
		echo '<ul class="nxp-suggest-list" data-nxp-suggest-list></ul>';
		echo '</div>';
		echo '<button type="button" class="button-link nxp-related-add" data-nxp-related-add' . ( $filled >= count( Meta_Store::related_keys() ) ? ' hidden' : '' ) . '>' . esc_html__( '+ Add a related keyphrase', 'seosonar' ) . '</button>';
		/* translators: %s: number of related keyphrases. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Other words this page should also be found for: a synonym, a plural, a longer search. Up to %s, each checked on its own.', 'seosonar' ), number_format_i18n( count( Meta_Store::related_keys() ) ) ) ) . '</p></div>';
	}

	/**
	 * The related keyphrases in the checks: each with its state, and its
	 * checks behind it.
	 *
	 * @param array $related What the snapshot says of them.
	 * @param array $states  The three states, in words.
	 */
	private static function render_related( array $related, array $states ): void {
		echo '<div class="nxp-related" data-nxp-related' . ( empty( $related ) ? ' hidden' : '' ) . '><p class="nxp-related-title">' . esc_html__( 'Related keyphrases', 'seosonar' ) . '</p><div data-nxp-related-items>';
		foreach ( $related as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['phrase'], $item['state'], $states[ $item['state'] ] ) ) {
				continue;
			}
			printf(
				'<details class="nxp-related-item" data-key="%4$s"><summary class="nxp-check is-%1$s"><span class="nxp-pill">%2$s</span><span class="nxp-check-text">%3$s</span><span class="nxp-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg></span></summary><ul class="nxp-checks">',
				esc_attr( $item['state'] ),
				esc_html( $states[ $item['state'] ] ),
				esc_html( (string) $item['phrase'] ),
				esc_attr( (string) ( $item['key'] ?? '' ) )
			);
			foreach ( isset( $item['checks'] ) && is_array( $item['checks'] ) ? $item['checks'] : array() as $check ) {
				if ( is_array( $check ) && isset( $check['state'], $check['text'], $states[ $check['state'] ] ) ) {
					printf( '<li class="nxp-check is-%1$s"><span class="nxp-pill">%2$s</span><span class="nxp-check-text">%3$s</span></li>', esc_attr( $check['state'] ), esc_html( $states[ $check['state'] ] ), esc_html( (string) $check['text'] ) );
				}
			}
			echo '</ul></details>';
		}
		echo '</div></div>';
	}

	/**
	 * One list of checks: a row each, the problems first, then what can
	 * be improved. Each row says its state in words. The checks passed
	 * come last, folded behind one row that counts them: what needs work
	 * is what the eye should meet.
	 *
	 * @param array  $checks Checks.
	 * @param array  $states The three states, in words.
	 * @param string $kind   seo or readability.
	 */
	private static function render_checks( array $checks, array $states, string $kind ): void {
		$sorted = array(
			'bad'  => array(),
			'warn' => array(),
			'good' => array(),
		);
		foreach ( $checks as $check ) {
			if ( is_array( $check ) && isset( $check['state'], $check['text'] ) && isset( $sorted[ $check['state'] ] ) ) {
				$sorted[ $check['state'] ][] = (string) $check['text'];
			}
		}
		$row = static function ( string $state, string $text ) use ( $states ): string {
			// A word of encouragement after a check that passed, like a friendly review.
			$full = 'good' === $state ? $text . ' ' . self::praise( $text ) : $text;
			return sprintf(
				'<li class="nxp-check is-%1$s"><span class="nxp-pill">%2$s</span><span class="nxp-check-text">%3$s</span></li>',
				esc_attr( $state ),
				esc_html( $states[ $state ] ),
				esc_html( $full )
			);
		};

		echo '<div class="nxp-checklist" data-nxp-checks="' . esc_attr( $kind ) . '"><ul class="nxp-checks" data-nxp-list="open">';
		foreach ( array( 'bad', 'warn' ) as $state ) {
			foreach ( $sorted[ $state ] as $text ) {
				echo wp_kses( $row( $state, $text ), \SEOsonar\Kses::admin() );
			}
		}
		echo '</ul>';

		$passed = count( $sorted['good'] );
		printf(
			'<details class="nxp-passed"%1$s><summary class="nxp-check is-good"><span class="nxp-pill">%2$s</span><span class="nxp-check-text" data-nxp-passed>%3$s</span><span class="nxp-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M6 9l6 6 6-6"></path></svg></span></summary><ul class="nxp-checks" data-nxp-list="good">',
			0 === $passed ? ' hidden' : '',
			esc_html( $states['good'] ),
			/* translators: %s: number of checks. */
			esc_html( sprintf( _n( '%s check passed', '%s checks passed', $passed, 'seosonar' ), number_format_i18n( $passed ) ) )
		);
		foreach ( $sorted['good'] as $text ) {
			echo wp_kses( $row( 'good', $text ), \SEOsonar\Kses::admin() );
		}
		echo '</ul></details></div>';
	}

	/**
	 * A short word of encouragement after a check that passed, in the spirit of a
	 * friendly review. Picked from the text so a given check always keeps the same one.
	 *
	 * @param string $seed The check text.
	 * @return string
	 */
	private static function praise( string $seed ): string {
		$words = array(
			__( 'Nice work! 🙂', 'seosonar' ),
			__( 'Well done! 👍', 'seosonar' ),
			__( 'Perfect! ✨', 'seosonar' ),
			__( 'Great job! 🎉', 'seosonar' ),
		);
		return $words[ abs( crc32( $seed ) ) % count( $words ) ];
	}

	/**
	 * The "Insert variable" menu of a field.
	 *
	 * @param string $field ID of the field the variable goes into.
	 */
	private static function render_variables( string $field ): void {
		$tokens = array_diff_key(
			Tokens::available(),
			array(
				'searchphrase' => true,
				'attr_slug'    => true,
			)
		);
		if ( empty( $tokens ) ) {
			return;
		}
		?>
		<details class="nxp-vars" data-nxp-vars="<?php echo esc_attr( $field ); ?>">
			<summary class="button button-small"><?php esc_html_e( 'Insert variable', 'seosonar' ); ?></summary>
			<ul>
				<?php foreach ( $tokens as $token => $label ) : ?>
					<li><button type="button" data-token="<?php echo esc_attr( '%' . $token . '%' ); ?>"><code><?php echo esc_html( '%' . $token . '%' ); ?></code> <span><?php echo esc_html( (string) $label ); ?></span></button></li>
				<?php endforeach; ?>
			</ul>
		</details>
		<?php
	}

	/**
	 * Answers the edit screen: the preview and the checks for the text
	 * being typed. Nothing is saved.
	 */
	public static function preview(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! \SEOsonar\Roles::box() ) {
			wp_send_json_error( null, 403 );
		}

		$object_type = isset( $_POST['object_type'] ) ? sanitize_key( wp_unslash( $_POST['object_type'] ) ) : '';
		$object_id   = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;

		if ( ! in_array( $object_type, array( 'post', 'term' ), true ) || $object_id < 1 ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'seosonar' ) ), 400 );
		}
		$allowed = 'post' === $object_type ? current_user_can( 'edit_post', $object_id ) : current_user_can( 'edit_term', $object_id );
		if ( ! $allowed ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}

		// What is typed on the screen. Each field is cleaned here, as it is read, with the function of its type
		// (1.11.8): the body and the excerpt are HTML and keep the tags a post may hold; every other field is plain
		// text and loses any tag. Unknown fields are not read. Nothing of this is stored: it is only measured.
		$draft = array();
		foreach ( array_merge( self::DRAFT_KEYS, Meta_Store::related_keys() ) as $key ) {
			if ( ! isset( $_POST['draft'][ $key ] ) || ! is_string( $_POST['draft'][ $key ] ) ) {
				continue;
			}
			$draft[ $key ] = in_array( $key, self::DRAFT_HTML, true )
				? wp_kses_post( wp_unslash( $_POST['draft'][ $key ] ) )
				: wp_strip_all_tags( wp_unslash( $_POST['draft'][ $key ] ) );
		}

		$snapshot = self::snapshot( $object_type, $object_id, $draft );
		if ( null === $snapshot ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'seosonar' ) ), 404 );
		}
		wp_send_json_success( $snapshot );
	}

	/**
	 * Related keyphrase ideas from Google's autocomplete, for the button under
	 * the focus keyphrase. Runs only on a click, sends only the keyphrase.
	 */
	public static function suggest(): void {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! \SEOsonar\Roles::box() ) {
			wp_send_json_error( null, 403 );
		}
		// So many a minute for one person (1.3.6): each of these asks an outside service from the address of the site.
		$asked = \SEOsonar\Store::bump_temp( 'seosonar_suggest_' . (int) get_current_user_id(), 1, MINUTE_IN_SECONDS );
		if ( null === $asked || $asked > 20 ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests in one minute. Wait a moment, then try again.', 'seosonar' ) ), 429 );
		}
		$keyphrase = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		if ( '' === $keyphrase ) {
			wp_send_json_error( array( 'message' => __( 'Type a focus keyphrase first.', 'seosonar' ) ), 400 );
		}
		$language = function_exists( 'get_locale' ) ? substr( (string) get_locale(), 0, 2 ) : '';
		wp_send_json_success( array( 'ideas' => \SEOsonar\Keyphrase_Suggest::fetch( $keyphrase, $language ) ) );
	}

	/**
	 * A three-state select as an escaped HTML string.
	 *
	 * @param string $id            Field ID.
	 * @param string $name          Field name.
	 * @param array  $map           Stored robots map.
	 * @param string $flag          Flag name.
	 * @param string $on_label      Label of the "on" choice.
	 * @param string $off_label     Label of the "off" choice.
	 * @param string $default_label Label of the "inherit" choice.
	 */
	private static function select( string $id, string $name, array $map, string $flag, string $on_label, string $off_label, string $default_label ): string {
		$current = '';
		if ( isset( $map[ $flag ] ) ) {
			$current = $map[ $flag ] ? '1' : '0';
		}
		$options = array(
			''  => $default_label,
			'1' => $on_label,
			'0' => $off_label,
		);
		$html = sprintf( '<select id="%s" name="%s">', esc_attr( $id ), esc_attr( $name ) );
		foreach ( $options as $value => $label ) {
			$html .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( (string) $value ), selected( $current, (string) $value, false ), esc_html( $label ) );
		}
		return $html . '</select>';
	}

	/**
	 * Reads the panel fields from the request, after the nonce was verified.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 * @return array|null Null when the request carries no valid panel.
	 */
	private static function read_request( string $object_type, int $object_id ): ?array {
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return null;
		}
		if ( ! isset( $_POST['seosonar'] ) || ! is_array( $_POST['seosonar'] ) ) {
			return null;
		}

		// Every field of the SEO box is plain text (a title, a description, an address, keyphrases, switches): tags
		// are removed from each value as it is read (1.11.8). Meta_Store::sanitize() then gives each field its own
		// rule (length, address, known switch) before anything is written.
		$posted = map_deep( wp_unslash( $_POST['seosonar'] ), 'wp_strip_all_tags' );
		$raw    = array();

		foreach ( array( 'title', 'description', 'canonical' ) as $field ) {
			if ( isset( $posted[ $field ] ) && is_scalar( $posted[ $field ] ) ) {
				$raw[ $field ] = (string) $posted[ $field ];
			}
		}

		// The panel carries every robots choice of the item: an empty select
		// inherits, an unticked restriction is simply not stored.
		$robots = array();
		foreach ( array_merge( array( 'index', 'follow' ), self::RESTRICTIONS ) as $flag ) {
			if ( isset( $posted[ $flag ] ) && is_scalar( $posted[ $flag ] ) && '' !== (string) $posted[ $flag ] ) {
				$robots[ $flag ] = (string) $posted[ $flag ];
			}
		}
		$raw['robots'] = $robots;

		// Extra values the panel shows replace the stored ones; the others,
		// kept by modules, are left as they are.
		$existing = Meta_Store::get( $object_type, $object_id );
		$extra    = $existing['extra'];
		$shown = array_merge( array( 'keyphrase' ), Meta_Store::related_keys(), array( 'breadcrumb_title', 'social_title', 'social_description' ) );
		if ( 'term' === $object_type ) {
			// The templates a category gives to its own pages: on the screens of categories only.
			$term = get_term( $object_id );
			if ( $term instanceof \WP_Term && Item_Templates::supports( $term->taxonomy ) ) {
				$shown[] = Item_Templates::TITLE;
				$shown[] = Item_Templates::DESCRIPTION;
			}
		}
		foreach ( $shown as $key ) {
			if ( isset( $posted[ $key ] ) && is_scalar( $posted[ $key ] ) ) {
				$extra[ $key ] = (string) $posted[ $key ];
			}
		}
		// The switch "without the name of the site": on, or not stored at all.
		if ( isset( $posted['no_site_name'] ) && is_scalar( $posted['no_site_name'] ) ) {
			$extra[ Meta_Store::NO_SITE_NAME ] = '1' === (string) $posted['no_site_name'] ? '1' : '';
		}
		// The switch "key page of the site", for a post: the same way.
		if ( 'post' === $object_type && isset( $posted['cornerstone'] ) && is_scalar( $posted['cornerstone'] ) ) {
			$extra[ Meta_Store::CORNERSTONE ] = '1' === (string) $posted['cornerstone'] ? '1' : '';
		}
		// The image for sharing: the ID of an image of the media library, or nothing.
		if ( isset( $posted['social_image'] ) && is_scalar( $posted['social_image'] ) ) {
			$image = absint( $posted['social_image'] );
			// An image the person may not see (one attached to someone else's private page) is not taken from a number
			// typed into the request (1.3.6): its address and its text would show on the public page. The image already
			// stored stays, whoever saves.
			$kept                  = isset( $extra['social_image'] ) ? absint( $extra['social_image'] ) : 0;
			$may                   = $image > 0 && wp_attachment_is_image( $image ) && ( $image === $kept || current_user_can( 'read_post', $image ) );
			$extra['social_image'] = $may ? (string) $image : '';
		}
		$raw['extra'] = $extra;

		return $raw;
	}

	/**
	 * Saves the panel from the block-editor sidebar, where the box is shown
	 * away from the post form. The same reader and the same store as a normal
	 * save: the nonce and the rights are checked exactly as there.
	 */
	public static function save_item(): void {
		// The nonce first, before anything of the request is read.
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => 'invalid request' ), 400 );
		}
		$object_id   = isset( $_POST['object_id'] ) ? absint( wp_unslash( $_POST['object_id'] ) ) : 0;
		$object_type = isset( $_POST['object_type'] ) && 'term' === $_POST['object_type'] ? 'term' : 'post';
		if ( ! $object_id ) {
			wp_send_json_error( array( 'message' => 'missing object' ), 400 );
		}
		$allowed = 'post' === $object_type ? current_user_can( 'edit_post', $object_id ) : current_user_can( 'edit_term', $object_id );
		if ( ! $allowed || ! \SEOsonar\Roles::box() ) {
			wp_send_json_error( array( 'message' => 'not allowed' ), 403 );
		}
		$raw = self::read_request( $object_type, $object_id ); // Checks the nonce again and reads the fields.
		if ( null === $raw ) {
			wp_send_json_error( array( 'message' => 'invalid request' ), 400 );
		}
		\SEOsonar\Hidden_Count::save( $object_type, $object_id, $raw, array( self::NONCE_ACTION, self::NONCE_NAME ) );
		wp_send_json_success();
	}

	/**
	 * Saves the panel of a post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function save_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || ! \SEOsonar\Roles::box() ) {
			return;
		}
		$raw = self::read_request( 'post', $post_id );
		if ( null !== $raw ) {
			\SEOsonar\Hidden_Count::save( 'post', $post_id, $raw, array( self::NONCE_ACTION, self::NONCE_NAME ) );
		}
	}

	/**
	 * Saves the fields of a term.
	 *
	 * @param int $term_id Term ID.
	 */
	public static function save_term( $term_id ): void {
		$term_id = (int) $term_id;
		if ( ! current_user_can( 'edit_term', $term_id ) || ! \SEOsonar\Roles::box() ) {
			return;
		}
		$raw = self::read_request( 'term', $term_id );
		if ( null !== $raw ) {
			\SEOsonar\Hidden_Count::save( 'term', $term_id, $raw, array( self::NONCE_ACTION, self::NONCE_NAME ) );
		}
	}
}
