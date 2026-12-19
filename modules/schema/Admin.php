<?php
/**
 * Schema: the default of each content type, under Settings.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Schema;

use SEOsonar\Admin\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * Screen, saving and dashboard line.
 */
final class Admin {

	const SLUG = 'seosonar-schema';

	/**
	 * Adds the screen, under "Settings".
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Schema', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => true,
				'order'    => 30,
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
		$modules['schema'] = array(
			'name'  => __( 'Schema', 'seosonar' ),
			/* translators: %s: number of schema types. */
			'text'  => sprintf( __( '%s types of structured data, chosen page by page', 'seosonar' ), number_format_i18n( count( Types::all() ) ) ),
			'state' => 'active',
		);
		return $modules;
	}

	/**
	 * The content types that can have a default: those with a public
	 * page, apart from WooCommerce products, which get theirs from the
	 * shop module.
	 *
	 * @return array<string,string> Key => name.
	 */
	public static function post_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $object ) {
			if ( 'attachment' === $object->name || ! is_post_type_viewable( $object ) || ( 'product' === $object->name && class_exists( 'WooCommerce' ) ) ) {
				continue;
			}
			$out[ $object->name ] = (string) $object->labels->name;
		}
		return $out;
	}

	/**
	 * The choices of a default: none, then each type and each of its kinds.
	 *
	 * @param string $post_type Content type.
	 * @return array<string,string> Stored value => label.
	 */
	private static function choices( string $post_type ): array {
		$out = array( '' => __( 'None', 'seosonar' ) );
		foreach ( Types::offered( $post_type ) as $key => $label ) {
			$type = Types::get( $key );
			if ( ! empty( $type['subtypes'] ) ) {
				foreach ( $type['subtypes'] as $sub => $sub_label ) {
					$out[ $key . '/' . $sub ] = $sub === $key ? $label : $label . ' — ' . $sub_label;
				}
			} else {
				$out[ $key ] = $label;
			}
		}
		return $out;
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
		if ( ! is_array( $raw ) || ! isset( $raw['schema']['defaults'] ) || ! is_array( $raw['schema']['defaults'] ) ) {
			return $modules;
		}
		$defaults = array();
		foreach ( self::post_types() as $post_type => $name ) {
			$value = $raw['schema']['defaults'][ $post_type ] ?? '';
			$value = is_string( $value ) ? $value : '';
			// "None" is kept as a choice: a content type that had a default keeps none.
			$defaults[ $post_type ] = isset( self::choices( $post_type )[ $value ] ) ? $value : '';
		}
		$modules['schema'] = array( 'defaults' => $defaults );
		return $modules;
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! \SEOsonar\Roles::settings() ) {
			return;
		}
		$stored   = \SEOsonar\Settings::module( 'schema', array( 'defaults' => array( 'post' => 'Article/BlogPosting' ) ) );
		$defaults = is_array( $stored['defaults'] ) ? $stored['defaults'] : array();
		Settings_Page::card_open( __( 'Schema by content type', 'seosonar' ), __( 'The structured data each page of a content type carries when nothing else is chosen for it. It fills itself from the page: its title, its description, its image, its author and its dates. Any page can choose its own schemas, or none, in its SEO box.', 'seosonar' ), 'schema' );
		foreach ( self::post_types() as $post_type => $name ) {
			$id = 'nxs-default-' . $post_type;
			Settings_Page::field_open( $name, $id );
			echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( 'seosonar[modules][schema][defaults][' . $post_type . ']' ) . '">';
			foreach ( self::choices( $post_type ) as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( (string) ( $defaults[ $post_type ] ?? '' ), (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
			Settings_Page::field_close( 'post' === $post_type ? __( 'A blog post is the usual choice for posts.', 'seosonar' ) : '' );
		}
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'What a schema does', 'seosonar' ), __( 'It describes the page to search engines in their own language, and can earn it a richer result: questions shown under the link, the date of an event, a recipe with its picture. Google decides when to show them. A schema that lacks something Google needs is not printed, and the SEO box of the page says what is missing.', 'seosonar' ), 'schema' );
		$types = array_map(
			static function ( $type ) {
				return (string) $type['label'];
			},
			Types::all()
		);
		natcasesort( $types );
		echo '<p class="nxs-types">' . esc_html( implode( ' · ', $types ) ) . '</p>';
		Settings_Page::card_close();
	}
}
