<?php
/**
 * Image SEO: its screen under Settings.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Images;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Screen, saving, the fill of the library and its undo.
 */
final class Admin {

	const SLUG   = 'seosonar-images';
	const ACTION = 'seosonar_images';
	const UNDO   = 'seosonar_images_undo';
	const NOTICE = 'seosonar_images_notice_';

	/**
	 * Adds the screen, under "Settings".
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Images', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => true,
				'order'    => 35,
				'group'    => 'settings',
			);
		}
		return $pages;
	}

	/**
	 * Lists this part on the dashboard.
	 *
	 * @param mixed $modules Modules listed so far.
	 * @return mixed
	 */
	public static function dashboard_module( $modules ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		$settings          = Alt::settings();
		$modules['images'] = array(
			'name'  => __( 'Image SEO', 'seosonar' ),
			'text'  => __( 'Alternative text for every image, written for you', 'seosonar' ),
			'state' => $settings['alt'] || $settings['upload_alt'] ? 'active' : 'inactive',
		);
		return $modules;
	}

	/**
	 * Loads the progress script on this screen only.
	 *
	 * @param mixed $hook Current admin page.
	 */
	public static function assets( $hook ): void {
		if ( is_string( $hook ) && '_page_' . self::SLUG === substr( $hook, -strlen( '_page_' . self::SLUG ) ) ) {
			wp_enqueue_script( 'seosonar-scan', SEOSONAR_URL . 'modules/scores/scores.js', array(), SEOSONAR_VERSION, true );
		}
	}

	/**
	 * Cleans what the screen posts.
	 *
	 * @param mixed $modules Module settings, cleaned so far.
	 * @param mixed $raw     What was posted.
	 * @return mixed
	 */
	public static function sanitize( $modules, $raw ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		if ( ! is_array( $raw ) || ! isset( $raw[ Alt::ID ] ) || ! is_array( $raw[ Alt::ID ] ) ) {
			return $modules;
		}
		$input   = $raw[ Alt::ID ];
		$current = Alt::settings();
		foreach ( array( 'alt', 'title', 'upload_alt', 'upload_title' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$current[ $key ] = wp_validate_boolean( $input[ $key ] );
			}
		}
		foreach ( array( 'alt_format', 'title_format' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$current[ $key ] = Alt::clean_format( $input[ $key ], '%image_title%' );
			}
		}
		$modules[ Alt::ID ] = $current;
		return $modules;
	}

	/**
	 * Answers the screen: one step of the fill per request.
	 */
	public static function ajax(): void {
		if ( ! \SEOsonar\Roles::settings() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'seosonar' ) ), 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' );
		$state = Library::turn( ! empty( $_POST['start'] ) );
		wp_send_json_success(
			array(
				'done'     => $state['done'],
				'total'    => max( $state['total'], $state['done'] ),
				'finished' => 'done' === $state['phase'],
			)
		);
	}

	/**
	 * Undoes the last fill.
	 */
	public static function undo(): void {
		if ( ! \SEOsonar\Roles::settings() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::UNDO );
		$count = Library::undo();
		/* translators: %s: number of images. */
		Store::set_temp( self::NOTICE . (int) get_current_user_id(), sprintf( _n( 'Undone: %s text emptied again.', 'Undone: %s texts emptied again.', $count, 'seosonar' ), number_format_i18n( $count ) ), 120 );
		wp_safe_redirect( Settings_Page::url( self::SLUG ) );
		exit;
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! \SEOsonar\Roles::settings() ) {
			return;
		}
		$settings = Alt::settings();
		$name     = 'seosonar[modules][' . Alt::ID . ']';
		$said     = Store::get_temp( self::NOTICE . (int) get_current_user_id() );
		if ( is_string( $said ) && '' !== $said ) {
			Store::delete_temp( self::NOTICE . (int) get_current_user_id() );
			echo '<div class="notice notice-success inline" data-nx-report="' . esc_attr( Settings_Page::report_json( true, $said ) ) . '"><p>' . esc_html( $said ) . '</p></div>';
		}
		$variables = array();
		foreach ( Alt::variables() as $variable => $meaning ) {
			$variables[] = $variable . ' ' . $meaning;
		}
		$vars = implode( ' · ', $variables );

		Settings_Page::card_open( __( 'Alternative text', 'seosonar' ), __( 'Search engines read the alternative text of an image to know what it shows, and screen readers read it out to people who cannot see it. An image without one gets one here, when the page is served. An image that has its own keeps it.', 'seosonar' ), 'images' );
		Settings_Page::switch_row( $name . '[alt]', $settings['alt'], __( 'Add the missing alternative texts', 'seosonar' ), __( 'In the text of pages and products, their main image and their gallery.', 'seosonar' ) );
		Settings_Page::field_open( __( 'Alternative text', 'seosonar' ), 'nx-img-alt' );
		echo '<input type="text" class="regular-text" id="nx-img-alt" name="' . esc_attr( $name . '[alt_format]' ) . '" value="' . esc_attr( $settings['alt_format'] ) . '" maxlength="120" />';
		/* translators: %s: list of variables and what they say. */
		Settings_Page::field_close( sprintf( __( 'Variables: %s.', 'seosonar' ), $vars ) );
		Settings_Page::switch_row( $name . '[title]', $settings['title'], __( 'Add the missing titles too', 'seosonar' ), __( 'The title shows as a small tip when the mouse rests on an image. It does little for search engines: off unless you want it.', 'seosonar' ) );
		Settings_Page::field_open( __( 'Title', 'seosonar' ), 'nx-img-title' );
		echo '<input type="text" class="regular-text" id="nx-img-title" name="' . esc_attr( $name . '[title_format]' ) . '" value="' . esc_attr( $settings['title_format'] ) . '" maxlength="120" />';
		Settings_Page::field_close( __( 'Same variables.', 'seosonar' ) );
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'When an image is uploaded', 'seosonar' ), __( 'Done once, as the image arrives in the media library. A text typed by a person is never replaced.', 'seosonar' ), 'images' );
		Settings_Page::switch_row( $name . '[upload_title]', $settings['upload_title'], __( 'A readable title', 'seosonar' ), __( '"disjoncteur-16a_schneider.jpg" is titled "Disjoncteur 16a schneider" instead of its file name.', 'seosonar' ) );
		Settings_Page::switch_row( $name . '[upload_alt]', $settings['upload_alt'], __( 'Its alternative text', 'seosonar' ), __( 'Written into the media library from the format above, so that every theme and every front reads it.', 'seosonar' ) );
		Settings_Page::card_close();

		// The library.
		$counts = Library::counts();
		$state  = Library::state();
		Settings_Page::card_open( __( 'Your media library', 'seosonar' ), __( 'Fill in one go the alternative text of the images that have none, from the format above, where WordPress keeps it. An image whose name says nothing (IMG_1234) is left as it is. The last fill can be undone.', 'seosonar' ), 'images' );
		echo '<div class="nx-links-figures nx-img-figures"><div class="nx-links-figure"><span class="nx-links-number">' . esc_html( number_format_i18n( $counts['total'] ) ) . '</span><span class="nx-links-label">' . esc_html__( 'Images', 'seosonar' ) . '</span></div>';
		echo '<div class="nx-links-figure' . ( $counts['missing'] > 0 ? ' is-warn' : '' ) . '"><span class="nx-links-number">' . esc_html( number_format_i18n( $counts['missing'] ) ) . '</span><span class="nx-links-label">' . esc_html__( 'Without alternative text', 'seosonar' ) . '</span></div></div>';
		if ( 'done' === $state['phase'] && $state['finished_at'] > 0 ) {
			/* translators: 1: number of images filled, 2: number of images left as they were. */
			echo '<p class="nx-scores-intro">' . esc_html( sprintf( __( 'Last fill: %1$s filled, %2$s left as they were.', 'seosonar' ), number_format_i18n( $state['filled'] ), number_format_i18n( $state['skipped'] ) ) ) . ( $state['undone'] ? ' ' . esc_html__( 'Undone since.', 'seosonar' ) : '' ) . '</p>';
		}
		// What the last fill could not name is left: say so rather than offer a button that would do nothing.
		$stuck = 'done' === $state['phase'] && $state['finished_at'] > 0 && ! $state['undone'] && $counts['missing'] > 0 && $counts['missing'] <= $state['skipped'];
		if ( $stuck ) {
			/* translators: %s: number of images. */
			echo '<p class="nx-scores-intro">' . esc_html( sprintf( _n( 'The %s image left has a name that says nothing about it: write its text yourself, in the media library.', 'The %s images left have names that say nothing about them: write their texts yourself, in the media library.', $counts['missing'], 'seosonar' ), number_format_i18n( $counts['missing'] ) ) ) . ' <a href="' . esc_url( admin_url( 'upload.php?mode=list' ) ) . '">' . esc_html__( 'Open the media library', 'seosonar' ) . '</a></p>';
		}
		if ( $counts['missing'] > 0 && ! $stuck ) {
			$config = array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'action' => self::ACTION,
				'nonce'  => wp_create_nonce( self::ACTION ),
				'text'   => array(
					/* translators: 1: number of images done so far, 2: number of images. */
					'progress' => __( '%1$s of %2$s', 'seosonar' ),
					'done'     => __( 'Done. Showing the results…', 'seosonar' ),
					'failed'   => __( 'The fill stopped. Click the button to go on.', 'seosonar' ),
				),
			);
			/* translators: %s: number of images. */
			echo '<div class="nx-scores-actions" data-nx-scan="' . esc_attr( (string) wp_json_encode( $config ) ) . '"><button type="button" class="button button-primary" data-nx-scan-mode="all">' . esc_html( sprintf( _n( 'Fill %s missing text', 'Fill the %s missing texts', $counts['missing'], 'seosonar' ), number_format_i18n( $counts['missing'] ) ) ) . '</button></div>';
			echo '<div class="nx-progress" data-nx-scan-progress hidden><div class="nx-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="' . esc_attr__( 'Filling', 'seosonar' ) . '"><span class="nx-progress-fill"></span></div><p class="nx-progress-text" aria-live="polite"></p></div>';
		}
		if ( ! empty( $state['ids'] ) && ! $state['undone'] ) {
			/* translators: %s: number of images. */
			echo '<p class="nx-img-undo"><a class="button-link" href="' . esc_url( wp_nonce_url( add_query_arg( 'action', self::UNDO, admin_url( 'admin-post.php' ) ), self::UNDO ) ) . '">' . esc_html( sprintf( _n( 'Undo the last fill (%s image)', 'Undo the last fill (%s images)', count( $state['ids'] ), 'seosonar' ), number_format_i18n( count( $state['ids'] ) ) ) ) . '</a></p>';
		}
		Settings_Page::card_close();
	}
}
