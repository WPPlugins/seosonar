<?php
/**
 * REST routes.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Namespace seosonar/v1. Every route here needs a logged-in user with
 * the right to change what it touches.
 *
 * GET  /settings               settings (administrators)
 * POST /settings               update settings (administrators)
 * GET  /item/{post|term}/{id}  stored and resolved values of one item (its editors)
 * POST /item/{post|term}/{id}  update one item (its editors)
 */
final class Rest {

	const ROUTE_NAMESPACE = 'seosonar/v1';
	const MAX_URI_LENGTH  = 2048;

	/**
	 * Registers the hook.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_settings' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'update_settings' ),
					'permission_callback' => array( __CLASS__, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/item/(?P<object_type>post|term)/(?P<id>[1-9][0-9]{0,18})',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_item' ),
					'permission_callback' => array( __CLASS__, 'can_edit_item' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'update_item' ),
					'permission_callback' => array( __CLASS__, 'can_edit_item' ),
					'args'                => array(
						'title'       => array( 'type' => 'string' ),
						'description' => array( 'type' => 'string' ),
						'canonical'   => array( 'type' => 'string' ),
						'robots'      => array( 'type' => 'object' ),
					),
				),
			)
		);
	}

	/**
	 * A value sent to a route, cleaned as it is read: tags are removed from every text, at any depth; numbers,
	 * switches and null stay as they are; anything else is dropped. Every setting and every SEO field of an item
	 * is plain text, a number, a switch or a list of them, so nothing that must stay is lost.
	 *
	 * @param mixed $value Value sent.
	 * @param int   $depth How deep in the value this call is.
	 * @return mixed
	 */
	public static function clean_arg( $value, int $depth = 0 ) {
		if ( is_string( $value ) ) {
			return wp_strip_all_tags( $value );
		}
		if ( is_array( $value ) ) {
			$out = array();
			if ( $depth > 6 ) {
				return $out;
			}
			foreach ( $value as $key => $item ) {
				$out[ $key ] = self::clean_arg( $item, $depth + 1 );
			}
			return $out;
		}
		return is_scalar( $value ) ? $value : null;
	}

	/**
	 * Settings belong to administrators.
	 */
	public static function can_manage(): bool {
		// The password lock closes this route too: it reads and writes the very
		// settings the locked screens hold (1.0.15).
		return current_user_can( 'manage_options' ) && ! apply_filters( 'seosonar_settings_locked', false );
	}

	/**
	 * An item can be read and changed by whoever may edit it.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function can_edit_item( \WP_REST_Request $request ): bool {
		if ( ! Roles::box() ) {
			return false;
		}
		$id = (int) $request['id'];
		if ( 'term' === $request['object_type'] ) {
			return current_user_can( 'edit_term', $id );
		}
		return current_user_can( 'edit_post', $id );
	}

	/**
	 * GET /settings.
	 */
	public static function get_settings() {
		return rest_ensure_response(
			array(
				'settings'       => Settings::all(),
				'types'          => Settings::type_keys(),
				'tokens'         => Tokens::available(),
				'forced_noindex' => Settings::is_forced_noindex(),
				'conflicts'      => Installer::detect_conflicts(),
			)
		);
	}

	/**
	 * POST /settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public static function update_settings( \WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_body_params();
		}
		// Cleaned as it is read (1.11.8), then each field gets its own rule in Settings::sanitize(). The few fields
		// that are the text of a file kept as typed are validated instead (a string of valid UTF-8, a set length).
		$clean = is_array( $params ) ? self::clean_arg( $params ) : array();
		foreach ( Settings::typed_texts() as $field ) {
			$text = is_array( $params ) ? $params : null;
			foreach ( $field['path'] as $key ) {
				$text = is_array( $text ) && array_key_exists( $key, $text ) ? $text[ $key ] : null;
			}
			// A text that is not valid at that place (too long, not a text) is not saved in another form: the file stays as it was.
			$clean = is_string( $text ) && strlen( $text ) <= $field['max'] ? Settings::put( $clean, $field['path'], (string) wp_check_invalid_utf8( $text ) ) : Settings::drop( $clean, $field['path'] );
		}
		Settings::update( $clean );
		return self::get_settings();
	}

	/**
	 * GET /item/{type}/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_item( \WP_REST_Request $request ) {
		$object_type = (string) $request['object_type'];
		$object_id   = (int) $request['id'];

		$context = Context::for_object( $object_type, $object_id );
		if ( null === $context ) {
			return new \WP_Error( 'seosonar_not_found', __( 'Item not found.', 'seosonar' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response(
			array(
				'stored'    => array_diff_key( Meta_Store::get( $object_type, $object_id ), array( 'extra' => true ) ),
				'resolved'  => Resolver::resolve( $context ),
				'inherited' => Resolver::resolve( $context, true ),
			)
		);
	}

	/**
	 * POST /item/{type}/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function update_item( \WP_REST_Request $request ) {
		$object_type = (string) $request['object_type'];
		$object_id   = (int) $request['id'];

		if ( null === Context::for_object( $object_type, $object_id ) ) {
			return new \WP_Error( 'seosonar_not_found', __( 'Item not found.', 'seosonar' ), array( 'status' => 404 ) );
		}

		$raw = array();
		foreach ( array( 'title', 'description', 'canonical', 'robots' ) as $field ) {
			if ( $request->has_param( $field ) ) {
				// Cleaned as it is read (1.11.8), then each field gets its own rule in Meta_Store::sanitize().
				$raw[ $field ] = self::clean_arg( $request->get_param( $field ) );
			}
		}
		// Through the count of pages kept out of search engines (1.3.6), as every save a person makes of one item.
		Hidden_Count::save( $object_type, $object_id, $raw, array( 'wp_rest', '_wpnonce' ) );

		return self::get_item( $request );
	}

	/**
	 * Validates a URI and reduces it to "/path/?query".
	 * A full URL is accepted only when it points to this site, or to its
	 * public address when a module gives one.
	 *
	 * @param mixed $raw Raw value.
	 * @return string|\WP_Error
	 */
	public static function normalize_uri( $raw ) {
		$invalid = new \WP_Error( 'seosonar_invalid_uri', __( 'Invalid URI.', 'seosonar' ), array( 'status' => 400 ) );

		if ( ! is_string( $raw ) ) {
			return $invalid;
		}
		$raw = trim( $raw );
		if ( '' === $raw || strlen( $raw ) > self::MAX_URI_LENGTH || preg_match( '/[\x00-\x20\x7F<>"\\\\]/', $raw ) ) {
			return $invalid;
		}

		if ( preg_match( '#^https?://#i', $raw ) ) {
			$parts = wp_parse_url( $raw );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return $invalid;
			}
			$allowed = Resolver::own_hosts();
			$front   = wp_parse_url( Settings::public_origin(), PHP_URL_HOST );
			if ( is_string( $front ) && '' !== $front ) {
				$allowed[] = strtolower( $front );
			}
			if ( ! in_array( strtolower( $parts['host'] ), $allowed, true ) ) {
				return $invalid;
			}
			$raw = ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		}

		// Must be a path on this site: one leading slash, never "//host".
		if ( '/' !== $raw[0] || ( isset( $raw[1] ) && '/' === $raw[1] ) ) {
			return $invalid;
		}

		$hash = strpos( $raw, '#' );
		if ( false !== $hash ) {
			$raw = substr( $raw, 0, $hash );
		}

		return $raw;
	}
}
