<?php
/**
 * SEOsonar's panel in the editor of Elementor.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Elementor;

use SEOsonar\Admin\Item_Panel;
use SEOsonar\Roles;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the panel, loads its scripts and saves it.
 */
final class Editor {

	/**
	 * AJAX action that saves the panel.
	 */
	const SAVE = 'seosonar_elementor_save';

	/**
	 * The post Elementor's editor is open on.
	 */
	private static function post_id(): int {
		$id = 0;
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->editor ) && is_object( \Elementor\Plugin::$instance->editor ) && method_exists( \Elementor\Plugin::$instance->editor, 'get_post_id' ) ) {
			$id = (int) \Elementor\Plugin::$instance->editor->get_post_id();
		}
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
		wp_enqueue_style( 'seosonar-elementor', SEOSONAR_URL . 'modules/elementor/elementor.css', array( 'seosonar-admin' ), SEOSONAR_VERSION );
		wp_enqueue_script( 'seosonar-elementor', SEOSONAR_URL . 'modules/elementor/elementor.js', array( 'seosonar-admin' ), SEOSONAR_VERSION, true );
		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::SAVE,
			'id'     => $post_id,
			// The plugin's own icon, for Elementor's top bar: the drawing of the logo, in one colour like the icons around it.
			'icon'   => \SEOsonar\Admin\Brand::PATH,
			'text'   => array(
				'title'  => 'SEOsonar',
				'failed' => __( 'SEOsonar could not save its settings for this page. Open SEOsonar and save the page again.', 'seosonar' ),
			),
		);
		wp_add_inline_script( 'seosonar-elementor', 'window.seosonarElementor = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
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
		<div id="seosonar-elementor" class="nxe" role="dialog" aria-labelledby="nxe-title" hidden>
			<div class="nxe-head">
				<?php echo wp_kses( \SEOsonar\Admin\Brand::logo( 22 ), \SEOsonar\Kses::admin() ); ?>
				<h2 id="nxe-title">SEOsonar</h2>
				<button type="button" class="nxe-close" data-nxe-close aria-label="<?php esc_attr_e( 'Close SEOsonar', 'seosonar' ); ?>"><span aria-hidden="true">&times;</span></button>
			</div>
			<form class="nxe-body" id="seosonar" data-nxe-form novalidate>
				<?php Item_Panel::print_post( $post_id ); ?>
			</form>
			<p class="nxe-foot" data-nxe-foot><?php esc_html_e( 'Saved with the page: use the Publish or Update button of Elementor.', 'seosonar' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Saves the panel, once Elementor has saved the page. Elementor saves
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

			/**
			 * Fires once the SEO box of an item was saved from the editor
			 * of a page builder. The request carries the fields and the
			 * nonce of the box, as the edit form of WordPress does.
			 *
			 * @param string $object_type post.
			 * @param int    $object_id   Post ID.
			 */
			do_action( 'seosonar_box_saved', 'post', $post_id );
		}

		/**
		 * Fires once an item was saved in the editor of a page builder,
		 * its text and, when it changed, its SEO box.
		 *
		 * @param string $object_type post.
		 * @param int    $object_id   Post ID.
		 */
		do_action( 'seosonar_item_saved', 'post', $post_id );

		wp_send_json_success( array( 'saved' => $touched ) );
	}
}
