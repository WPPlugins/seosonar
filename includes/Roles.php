<?php
/**
 * Who may use what: the SEO box and the SEOsonar screens, role by role.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two rights, given by role:
 *
 * - SEO box: the SEOsonar box of the edit screens, its Quick Edit fields and
 *   the score columns of the lists. Still only on items the person may edit.
 *   Every role has it unless it is switched off.
 * - SEOsonar screens: the settings and tools of SEOsonar. Only administrators
 *   have it unless it is given to another role.
 *
 * Administrators (whoever may manage the site's options) always keep both,
 * so nobody can lock the site out. Some screens stay theirs alone whatever is
 * set here: licence, integrations and their keys, import, headless, advanced,
 * this screen, and switching modules on or off.
 *
 * Nothing is written into the roles of WordPress: the rights are worked out
 * when asked, so removing the plugin leaves the roles as they were.
 */
final class Roles {

	const OPTION   = 'seosonar_roles';
	const BOX      = 'seosonar_seo_box';
	const SETTINGS = 'seosonar_settings';
	const TOOLS    = 'seosonar_tools';
	const ACTION   = 'seosonar_save_roles';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_filter( 'user_has_cap', array( __CLASS__, 'grant' ), 10, 4 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
	}

	/**
	 * What is stored, cleaned.
	 *
	 * @return array{box_off:string[],settings_on:string[],tools_on:string[]}
	 */
	public static function stored(): array {
		$raw = Store::get( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();
		foreach ( array( 'box_off', 'settings_on', 'tools_on' ) as $key ) {
			$list        = isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) ? $raw[ $key ] : array();
			$out[ $key ] = array_values( array_filter( $list, static function ( $role ) {
				return is_string( $role ) && 1 === preg_match( '/^[a-z0-9_\-]{1,60}$/', $role ) && 'administrator' !== $role;
			} ) );
		}
		return $out;
	}

	/**
	 * Gives the two rights when asked for.
	 *
	 * @param array    $allcaps Rights the person has.
	 * @param array    $caps    Rights asked for.
	 * @param array    $args    Request.
	 * @param \WP_User $user    Person.
	 * @return array
	 */
	public static function grant( $allcaps, $caps, $args, $user ) {
		if ( ! is_array( $allcaps ) || ! is_array( $caps ) || ! array_intersect( $caps, array( self::BOX, self::SETTINGS, self::TOOLS ) ) ) {
			return $allcaps;
		}
		$admin        = ! empty( $allcaps['manage_options'] );
		$roles        = $user instanceof \WP_User ? array_values( array_filter( (array) $user->roles, 'is_string' ) ) : array();
		$stored       = self::stored();
		$has_settings = $admin || array() !== array_intersect( $roles, $stored['settings_on'] );
		if ( in_array( self::SETTINGS, $caps, true ) ) {
			$allcaps[ self::SETTINGS ] = $has_settings;
		}
		if ( in_array( self::TOOLS, $caps, true ) ) {
			// The risky tools need the settings right first: a tools grant alone is never enough.
			$allcaps[ self::TOOLS ] = $admin || ( $has_settings && array() !== array_intersect( $roles, $stored['tools_on'] ) );
		}
		if ( in_array( self::BOX, $caps, true ) ) {
			$allcaps[ self::BOX ] = $admin || array() !== array_diff( $roles, $stored['box_off'] );
		}
		return $allcaps;
	}

	/**
	 * Whether the person at the screen may use the SEO box.
	 */
	public static function box(): bool {
		return current_user_can( self::BOX );
	}

	/**
	 * Whether the person at the screen may use the SEOsonar screens.
	 */
	public static function settings(): bool {
		return current_user_can( self::SETTINGS );
	}

	/**
	 * Whether the person at the screen may use the risky tools (redirects, the
	 * file editor, sitemaps and the bulk editor).
	 */
	public static function tools(): bool {
		return current_user_can( self::TOOLS );
	}

	/**
	 * Whether the person at the screen is an administrator.
	 */
	public static function admin(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * The roles of the site, name => label, administrator first.
	 *
	 * @return array<string,string>
	 */
	public static function roles(): array {
		$out = array();
		if ( function_exists( 'wp_roles' ) ) {
			foreach ( wp_roles()->roles as $name => $role ) {
				if ( is_string( $name ) && 1 === preg_match( '/^[a-z0-9_\-]{1,60}$/', $name ) ) {
					$out[ $name ] = isset( $role['name'] ) && is_string( $role['name'] ) ? translate_user_role( $role['name'] ) : $name;
				}
			}
		}
		if ( isset( $out['administrator'] ) ) {
			$out = array( 'administrator' => $out['administrator'] ) + $out;
		}
		return $out;
	}

	/**
	 * Whether a role can edit anything at all: the SEO box only matters for those.
	 *
	 * @param string $name Role.
	 */
	public static function can_edit( string $name ): bool {
		$role = get_role( $name );
		if ( ! $role ) {
			return false;
		}
		foreach ( array( 'edit_posts', 'edit_pages', 'edit_products', 'manage_categories', 'manage_product_terms' ) as $cap ) {
			if ( $role->has_cap( $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Cleans what the form sent, against the roles that exist.
	 *
	 * @param mixed $box      Role => "1" for roles that keep the box.
	 * @param mixed $settings Role => "1" for roles given the screens.
	 * @return array{box_off:string[],settings_on:string[]}
	 */
	public static function from_form( $box, $settings, $tools ): array {
		$box      = is_array( $box ) ? $box : array();
		$settings = is_array( $settings ) ? $settings : array();
		$tools    = is_array( $tools ) ? $tools : array();
		$out      = array(
			'box_off'     => array(),
			'settings_on' => array(),
			'tools_on'    => array(),
		);
		foreach ( array_keys( self::roles() ) as $name ) {
			if ( 'administrator' === $name ) {
				continue;
			}
			if ( empty( $box[ $name ] ) || '1' !== (string) $box[ $name ] ) {
				$out['box_off'][] = $name;
			}
			if ( isset( $settings[ $name ] ) && '1' === (string) $settings[ $name ] ) {
				$out['settings_on'][] = $name;
			}
			if ( isset( $tools[ $name ] ) && '1' === (string) $tools[ $name ] ) {
				$out['tools_on'][] = $name;
			}
		}
		return $out;
	}

	/**
	 * Saves the form. Administrators only.
	 */
	public static function save(): void {
		if ( ! self::admin() ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'seosonar' ), 403 );
		}
		check_admin_referer( self::ACTION );
		// Ticked boxes, by role: each value is read as a key (1.11.8). Only role names that exist and the value "1" are then kept, in from_form().
		$box      = isset( $_POST['seosonar_roles_box'] ) && is_array( $_POST['seosonar_roles_box'] ) ? map_deep( wp_unslash( $_POST['seosonar_roles_box'] ), 'sanitize_key' ) : array();
		$settings = isset( $_POST['seosonar_roles_settings'] ) && is_array( $_POST['seosonar_roles_settings'] ) ? map_deep( wp_unslash( $_POST['seosonar_roles_settings'] ), 'sanitize_key' ) : array();
		$tools    = isset( $_POST['seosonar_roles_tools'] ) && is_array( $_POST['seosonar_roles_tools'] ) ? map_deep( wp_unslash( $_POST['seosonar_roles_tools'] ), 'sanitize_key' ) : array();
		Settings::failed();
		// Written only over the roles this request read (1.3.3): see Store::swap().
		$read = Store::get( self::OPTION, null );
		if ( ! Store::swap( self::OPTION, $read, self::from_form( $box, $settings, $tools ), true ) ) {
			// Who may do what is not something to believe saved when it is not (1.3.2).
			Settings::mark_failed();
		}

		/**
		 * Fires once the screen of the roles is saved: the person is an
		 * administrator and the nonce of the screen was checked. What other
		 * parts printed on "seosonar_roles_after" is saved here.
		 */
		do_action( 'seosonar_roles_saved' );

		$said = Settings::failed() ? 'failed' : 'updated';
		wp_safe_redirect( add_query_arg( array( 'page' => 'seosonar-roles', $said => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
