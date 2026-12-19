<?php
/**
 * SEO fields in "Quick Edit" and "Bulk Edit" of the lists of posts, pages and products.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

use SEOsonar\Meta_Store;
use SEOsonar\Modules\Scores\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Quick Edit of a row: SEO title, meta description, focus keyphrase and
 * whether search engines may index the page. Bulk Edit of many rows: whether
 * search engines may index them. The values are written as the edit screen
 * writes them; what is not shown here (other robots rules, social texts…)
 * stays as it is.
 */
final class Quick_Edit {

	const COLUMN = 'seosonar';
	const NONCE  = 'seosonar_qe_nonce';
	const ACTION = 'seosonar_quick_edit';
	const FIELD  = 'seosonar_qe';

	/**
	 * Whether the fields were printed on this screen.
	 *
	 * @var bool[]
	 */
	private static $printed = array();

	/**
	 * Hooks. The boxes come with the list screens; the saving runs where
	 * WordPress saves a row (admin-ajax for Quick Edit, edit.php for Bulk Edit).
	 */
	public static function init(): void {
		add_action( 'load-edit.php', array( __CLASS__, 'screen' ) );
		add_action( 'wp_ajax_inline-save', array( __CLASS__, 'saved_row' ), 0 );
		add_action( 'save_post', array( __CLASS__, 'save' ), 20, 1 );
	}

	/**
	 * After Quick Edit, WordPress prints the row again: it carries its new
	 * values too, for the next Quick Edit of the same row.
	 */
	public static function saved_row(): void {
		// The nonce of Quick Edit itself, the one WordPress checks just after this: a request without it gets no row.
		if ( false === check_ajax_referer( 'inlineeditnonce', '_inline_edit', false ) ) {
			return;
		}
		$id   = isset( $_POST['post_ID'] ) ? absint( wp_unslash( $_POST['post_ID'] ) ) : 0;
		$type = $id > 0 ? (string) get_post_type( $id ) : '';
		if ( '' !== $type && self::handled( $type ) ) {
			add_action( 'manage_' . $type . '_posts_custom_column', array( __CLASS__, 'row_data' ), 20, 2 );
		}
	}

	/**
	 * The list screen of a post type SEOsonar handles.
	 */
	public static function screen(): void {
		$type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which list is shown; nothing is changed.
		if ( ! self::handled( $type ) ) {
			return;
		}
		add_action( 'quick_edit_custom_box', array( __CLASS__, 'quick_box' ), 10, 2 );
		add_action( 'bulk_edit_custom_box', array( __CLASS__, 'bulk_box' ), 10, 2 );
		add_action( 'manage_' . $type . '_posts_custom_column', array( __CLASS__, 'row_data' ), 20, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Whether SEOsonar writes the SEO of this post type.
	 *
	 * @param string $type Post type.
	 */
	private static function handled( string $type ): bool {
		if ( ! Store::ready() || ! \SEOsonar\Roles::box() ) {
			return false;
		}
		$types = Store::types();
		return isset( $types['post'][ $type ] );
	}

	/**
	 * The values of a row, hidden in its SEO cell, for the Quick Edit box to read.
	 *
	 * @param mixed $column  Column.
	 * @param mixed $post_id Post ID.
	 */
	public static function row_data( $column, $post_id ): void {
		if ( self::COLUMN !== $column || ! current_user_can( 'edit_post', (int) $post_id ) ) {
			return;
		}
		$row   = Meta_Store::get( 'post', (int) $post_id );
		$index = isset( $row['robots']['index'] ) ? ( $row['robots']['index'] ? '1' : '0' ) : '';
		printf(
			'<div class="hidden seosonar-qe-data" data-title="%1$s" data-description="%2$s" data-keyphrase="%3$s" data-index="%4$s"></div>',
			esc_attr( $row['title'] ),
			esc_attr( $row['description'] ),
			esc_attr( isset( $row['extra']['keyphrase'] ) ? (string) $row['extra']['keyphrase'] : '' ),
			esc_attr( $index )
		);
	}

	/**
	 * The fields of Quick Edit, once, beside the SEO column.
	 *
	 * @param mixed $column    Column.
	 * @param mixed $post_type Post type.
	 */
	public static function quick_box( $column, $post_type ): void {
		if ( self::COLUMN !== $column || ! self::handled( (string) $post_type ) || isset( self::$printed['quick'] ) ) {
			return;
		}
		self::$printed['quick'] = true;
		$name                   = self::FIELD;
		?>
		<fieldset class="inline-edit-col-left seosonar-qe">
			<div class="inline-edit-col">
				<span class="title seosonar-qe-head"><?php echo wp_kses( Brand::logo( 28 ), \SEOsonar\Kses::admin() ); ?>SEOsonar</span>
				<?php wp_nonce_field( self::ACTION, self::NONCE, false ); ?>
				<label>
					<span class="title"><?php esc_html_e( 'SEO title', 'seosonar' ); ?></span>
					<span class="input-text-wrap"><input type="text" name="<?php echo esc_attr( $name ); ?>[title]" class="seosonar-qe-title" maxlength="300" placeholder="<?php esc_attr_e( 'Empty: the template of this content type', 'seosonar' ); ?>" /></span>
				</label>
				<label>
					<span class="title"><?php esc_html_e( 'Description', 'seosonar' ); ?></span>
					<span class="input-text-wrap"><textarea name="<?php echo esc_attr( $name ); ?>[description]" class="seosonar-qe-description" rows="2" maxlength="1000" placeholder="<?php esc_attr_e( 'Empty: the template of this content type', 'seosonar' ); ?>"></textarea></span>
				</label>
				<label>
					<span class="title"><?php esc_html_e( 'Keyphrase', 'seosonar' ); ?></span>
					<span class="input-text-wrap"><input type="text" name="<?php echo esc_attr( $name ); ?>[keyphrase]" class="seosonar-qe-keyphrase" maxlength="120" /></span>
				</label>
				<label>
					<span class="title"><?php esc_html_e( 'Indexing', 'seosonar' ); ?></span>
					<select name="<?php echo esc_attr( $name ); ?>[index]" class="seosonar-qe-index">
						<option value=""><?php esc_html_e( 'As the content type', 'seosonar' ); ?></option>
						<option value="1"><?php esc_html_e( 'Index', 'seosonar' ); ?></option>
						<option value="0"><?php esc_html_e( 'Noindex', 'seosonar' ); ?></option>
					</select>
				</label>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>[quick]" value="1" />
			</div>
		</fieldset>
		<?php
	}

	/**
	 * The field of Bulk Edit, once: index or noindex for every row picked.
	 *
	 * @param mixed $column    Column.
	 * @param mixed $post_type Post type.
	 */
	public static function bulk_box( $column, $post_type ): void {
		if ( self::COLUMN !== $column || ! self::handled( (string) $post_type ) || isset( self::$printed['bulk'] ) || ! \SEOsonar\Roles::tools() ) {
			return;
		}
		self::$printed['bulk'] = true;
		$name                  = self::FIELD;
		?>
		<fieldset class="inline-edit-col-right seosonar-qe">
			<div class="inline-edit-col">
				<span class="title seosonar-qe-head"><?php echo wp_kses( Brand::logo( 28 ), \SEOsonar\Kses::admin() ); ?>SEOsonar</span>
				<?php wp_nonce_field( self::ACTION, self::NONCE, false ); ?>
				<label>
					<span class="title"><?php esc_html_e( 'Indexing', 'seosonar' ); ?></span>
					<select name="<?php echo esc_attr( $name ); ?>[bulk_index]">
						<option value="keep"><?php esc_html_e( '— No Change —', 'seosonar' ); ?></option>
						<option value=""><?php esc_html_e( 'As the content type', 'seosonar' ); ?></option>
						<option value="1"><?php esc_html_e( 'Index', 'seosonar' ); ?></option>
						<option value="0"><?php esc_html_e( 'Noindex', 'seosonar' ); ?></option>
					</select>
				</label>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Fills the Quick Edit fields from the row being edited.
	 *
	 * @param string $hook Admin page.
	 */
	public static function assets( $hook ): void {
		if ( 'edit.php' !== $hook ) {
			return;
		}
		// The script is a file of its own since 1.4.1 (it was written here, in the code): it fills the fields of
		// Quick Edit from the row being edited.
		wp_enqueue_script( 'seosonar-quick-edit', SEOSONAR_URL . 'assets/quick-edit.js', array( 'jquery', 'inline-edit-post' ), SEOSONAR_VERSION, true );
		wp_add_inline_style( 'list-tables', '.inline-edit-row fieldset.seosonar-qe{clear:both}.inline-edit-row fieldset.seosonar-qe .seosonar-qe-head{display:flex;align-items:center;gap:6px;float:none;margin:1em 0 1em;font-weight:600;width:auto;font-size:22px}.inline-edit-row fieldset.seosonar-qe .seosonar-qe-head svg{flex:none}.inline-edit-row fieldset.seosonar-qe textarea{height:4em}.inline-edit-row fieldset.seosonar-qe label{clear:both}.inline-edit-row fieldset.seosonar-qe label span.title{width:8em}.inline-edit-row fieldset.seosonar-qe label span.input-text-wrap{margin-left:8em}' );
	}

	/**
	 * Saves what Quick Edit or Bulk Edit sent, for one post.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function save( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id < 1 || ! isset( $_REQUEST[ self::NONCE ], $_REQUEST[ self::FIELD ] ) || ! is_array( $_REQUEST[ self::FIELD ] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST[ self::NONCE ] ) ), self::ACTION ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! \SEOsonar\Roles::box() ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post || ! self::handled( (string) $post->post_type ) ) {
			return;
		}
		// The SEO fields of Quick Edit are plain text and switches: tags are removed from each value as it is read
		// (1.11.8); Meta_Store::sanitize() then gives each field its own rule.
		$sent = map_deep( wp_unslash( $_REQUEST[ self::FIELD ] ), 'wp_strip_all_tags' );

		$row = Meta_Store::get( 'post', $post_id );
		$raw = array();

		if ( ! empty( $sent['quick'] ) ) {
			foreach ( array( 'title', 'description' ) as $field ) {
				if ( isset( $sent[ $field ] ) && is_scalar( $sent[ $field ] ) ) {
					$raw[ $field ] = (string) $sent[ $field ];
				}
			}
			if ( isset( $sent['keyphrase'] ) && is_scalar( $sent['keyphrase'] ) ) {
				$extra              = $row['extra'];
				$extra['keyphrase'] = (string) $sent['keyphrase'];
				$raw['extra']       = $extra;
			}
			$index = isset( $sent['index'] ) && is_scalar( $sent['index'] ) ? (string) $sent['index'] : null;
		} else {
			// The "Bulk Edit" of WordPress changes many pages in one request: it asks for the right the bulk editor asks for (1.3.6).
			$index = \SEOsonar\Roles::tools() && isset( $sent['bulk_index'] ) && is_scalar( $sent['bulk_index'] ) && 'keep' !== (string) $sent['bulk_index'] ? (string) $sent['bulk_index'] : null;
		}

		if ( null !== $index && in_array( $index, array( '', '0', '1' ), true ) ) {
			// Only the index rule changes: the other robots rules of the page stay.
			$robots = $row['robots'];
			unset( $robots['index'] );
			if ( '' !== $index ) {
				$robots['index'] = '1' === $index;
			}
			$raw['robots'] = $robots;
		}

		if ( ! empty( $raw ) ) {
			\SEOsonar\Hidden_Count::save( 'post', $post_id, $raw, array( self::ACTION, self::NONCE ) );
		}
	}
}
