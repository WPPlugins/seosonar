<?php
/**
 * SEOsonar's panel in the front editor of WPBakery Page Builder.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Wpbakery;

use SEOsonar\Admin\Brand;
use SEOsonar\Admin\Item_Panel;
use SEOsonar\Roles;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the button, prints the panel, loads its scripts and saves it.
 */
final class Editor {

	/**
	 * AJAX action that saves the panel.
	 */
	const SAVE = 'seosonar_wpbakery_save';

	/**
	 * The post WPBakery's front editor is open on, or 0 when that editor
	 * is not the screen being drawn.
	 */
	private static function post_id(): int {
		if ( ! function_exists( 'vc_is_frontend_editor' ) || ! function_exists( 'vc_frontend_editor' ) || ! vc_is_frontend_editor() ) {
			return 0;
		}
		$editor = vc_frontend_editor();
		$id     = is_object( $editor ) && isset( $editor->post_id ) && is_numeric( $editor->post_id ) ? (int) $editor->post_id : 0;
		return $id > 0 ? $id : 0;
	}

	/**
	 * Whether the person may have the panel for this post: the rules of
	 * the box on the edit screen of WordPress, and never for the
	 * templates of a page builder, which are not pages of the site.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function may( int $post_id ): bool {
		if ( $post_id < 1 || ! Roles::box() || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || in_array( $post->post_type, Settings::template_post_types(), true ) ) {
			return false;
		}
		$type = get_post_type_object( $post->post_type );
		return null !== $type && is_post_type_viewable( $type );
	}

	/**
	 * Loads the panel's stylesheet and scripts in the editor.
	 */
	public static function assets(): void {
		$post_id = self::post_id();
		if ( ! self::may( $post_id ) ) {
			return;
		}
		Item_Panel::enqueue();
		wp_enqueue_style( 'seosonar-wpbakery', SEOSONAR_URL . 'modules/wpbakery/wpbakery.css', array( 'seosonar-admin' ), SEOSONAR_VERSION );
		wp_enqueue_script( 'seosonar-wpbakery', SEOSONAR_URL . 'modules/wpbakery/wpbakery.js', array( 'seosonar-admin', 'jquery' ), SEOSONAR_VERSION, true );
		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::SAVE,
			'id'     => $post_id,
			'text'   => array(
				'failed' => __( 'SEOsonar could not save its settings for this page. Open SEOsonar and save the page again.', 'seosonar' ),
			),
		);
		wp_add_inline_script( 'seosonar-wpbakery', 'window.seosonarWpbakery = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
	}

	/**
	 * Adds SEOsonar's button to the top bar of the front editor. WPBakery
	 * prints the list twice, in the bar and in its "More" menu of narrow
	 * screens: the button carries no id, and both copies open the panel.
	 *
	 * @param mixed $controls Buttons so far: name and markup of each.
	 * @return mixed
	 */
	public static function button( $controls ) {
		if ( ! is_array( $controls ) || ! self::may( self::post_id() ) ) {
			return $controls;
		}
		// The plugin's own drawing, in the colour of the icons around it, and a place for the dot of the SEO score.
		// It stands in an <i> like WPBakery's own icons, so that the rules of the bar and of the "More" menu place it the same way.
		$icon = '<i class="vc-composer-icon nxw-i" aria-hidden="true"><svg class="nxw-icon" viewBox="0 0 96 96" width="24" height="24" focusable="false"><path d="' . esc_attr( Brand::PATH ) . '" fill="currentColor"/></svg><span class="nxw-dot" data-nxw-dot></span></i>';

		$controls[] = array(
			'seosonar',
			'<li class="vc_pull-right vc_hide-mobile vc_hide-desktop-more"><a href="javascript:;" class="vc_icon-btn nxw-open" data-nxw-open role="button" aria-expanded="false" aria-controls="seosonar-wpbakery" title="SEOsonar">' . $icon . '<p class="vc_hide-desktop">SEOsonar</p></a></li>',
		);
		return $controls;
	}

	/**
	 * Prints the panel, closed, at the end of the editor.
	 */
	public static function footer(): void {
		$post_id = self::post_id();
		if ( ! self::may( $post_id ) ) {
			return;
		}
		?>
		<div id="seosonar-wpbakery" class="nxw" role="dialog" aria-labelledby="nxw-title" hidden>
			<div class="nxw-head">
				<?php echo wp_kses( Brand::logo( 22 ), \SEOsonar\Kses::admin() ); ?>
				<h2 id="nxw-title">SEOsonar</h2>
				<button type="button" class="nxw-close" data-nxw-close aria-label="<?php esc_attr_e( 'Close SEOsonar', 'seosonar' ); ?>"><span aria-hidden="true">&times;</span></button>
			</div>
			<form class="nxw-body" id="seosonar" data-nxw-form novalidate>
				<?php Item_Panel::print_post( $post_id ); ?>
			</form>
			<p class="nxw-foot" data-nxw-foot><?php esc_html_e( 'Saved with the page: use the Update, Publish or Save Draft button of WPBakery.', 'seosonar' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Saves the panel, once WPBakery has saved the page. WPBakery saves
	 * with a request of its own, which does not carry the panel.
	 */
	public static function save(): void {
		if ( false === check_ajax_referer( Item_Panel::NONCE_ACTION, Item_Panel::NONCE_NAME, false ) ) {
			wp_send_json_error( array( 'message' => __( 'This screen has been open for too long. Reload it.', 'seosonar' ) ), 403 );
		}
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! self::may( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}

		// The fields are written only when the person changed one: a panel left as it was opened never overwrites what was saved elsewhere meanwhile.
		$touched = isset( $_POST['touched'] ) && '1' === sanitize_key( wp_unslash( $_POST['touched'] ) );
		if ( $touched ) {
			Item_Panel::save_post( $post_id );

			/** This action is documented in modules/elementor/Editor.php */
			do_action( 'seosonar_box_saved', 'post', $post_id );
		}

		/** This action is documented in modules/elementor/Editor.php */
		do_action( 'seosonar_item_saved', 'post', $post_id );

		wp_send_json_success( array( 'saved' => $touched ) );
	}
}
