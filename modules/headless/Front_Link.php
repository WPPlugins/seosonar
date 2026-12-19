<?php
/**
 * The link with the front: telling it what changed, hearing what it did not find.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Headless;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Resolver;
use SEOsonar\Rest;
use SEOsonar\Roles;
use SEOsonar\Settings;
use SEOsonar\Store;
use SEOsonar\Vault;

defined( 'ABSPATH' ) || exit;

/**
 * A separate front keeps what it read from WordPress for a while, and
 * sees requests WordPress never sees. Two messages close that gap, both
 * signed with one secret the owner copies to the front:
 *
 * 1. WordPress → front, "refresh": after a title, a page, a redirection
 *    or a file changed, one short message names what to read again.
 * 2. Front → WordPress, "not found": an address a visitor asked for and
 *    the front does not have, so the 404 list of SEOsonar is not empty
 *    on a headless site.
 *
 * Nothing is sent until the owner gave the address of the front's
 * refresh route and a secret exists. The message goes to that address
 * only, which must be on the front's own domain, and carries addresses
 * of public pages, nothing else.
 */
final class Front_Link {

	const SECRET    = 'seosonar_front_secret';

	/** Remembered for a day when the list of redirections was asked for without a signature while a front is linked (1.4.0). */
	const UNSIGNED = 'seosonar_redirects_unsigned';

	const PURPOSE   = 'front-link';
	const SHOWN     = 'seosonar_front_secret_shown_';
	const RESULT    = 'seosonar_front_test_';
	const TEST      = 'seosonar_front_test';
	const MAX_PATHS = 40;
	const PER_MINUTE = 120;

	/**
	 * What changed during this request.
	 *
	 * @var array{all:bool,files:bool,redirects:bool,paths:array<string,bool>}
	 */
	private static $queue = array(
		'all'       => false,
		'files'     => false,
		'redirects' => false,
		'paths'     => array(),
	);

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'seosonar_meta_changed', array( __CLASS__, 'on_item' ), 20, 2 );
		add_action( 'seosonar_settings_updated', array( __CLASS__, 'on_all' ), 20, 0 );
		add_action( 'seosonar_front_files_changed', array( __CLASS__, 'on_files' ), 20, 0 );
		add_action( 'seosonar_redirects_changed', array( __CLASS__, 'on_redirects' ), 20, 0 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_post' ), 20, 3 );
		// A page that stops being public: the front is told at the address the page had (1.3.2).
		add_action( 'seosonar_page_hidden', array( __CLASS__, 'on_hidden' ), 20, 1 );
		add_action( 'edited_term', array( __CLASS__, 'on_term' ), 20, 3 );
		add_action( 'shutdown', array( __CLASS__, 'send' ), 5, 0 );
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_' . self::TEST, array( __CLASS__, 'test' ) );
	}

	/*
	 * The secret.
	 */

	/**
	 * The secret, for signing and for nothing else.
	 */
	public static function secret(): string {
		return Vault::open( Store::get( self::SECRET, '' ), self::PURPOSE );
	}

	/**
	 * Makes a new secret and keeps it sealed.
	 *
	 * @return string The secret, to be shown once to the owner. Empty when it could not be kept.
	 */
	public static function new_secret(): string {
		$secret = wp_generate_password( 48, false, false );
		$sealed = Vault::seal( $secret, self::PURPOSE );
		if ( '' === $sealed ) {
			return '';
		}
		// Shown to the owner only once it is the one in force (1.3.2): a secret that was not stored would leave the old one signing.
		if ( ! Store::set( self::SECRET, $sealed, false ) || $sealed !== Store::read_now( self::SECRET ) ) {
			return '';
		}
		return $secret;
	}

	/**
	 * The signature of a message: the time and the body, with the secret.
	 *
	 * @param string $body   Body, as sent.
	 * @param int    $time   Time the message was made.
	 * @param string $secret Secret.
	 */
	public static function signature( string $body, int $time, string $secret ): string {
		return 't=' . $time . ',v1=' . hash_hmac( 'sha256', $time . '.' . $body, $secret );
	}

	/**
	 * Whether a signature is the one this site would have made, less than five minutes ago.
	 *
	 * @param string $header Signature received.
	 * @param string $body   Body received.
	 */
	public static function signed( string $header, string $body ): bool {
		$secret = self::secret();
		if ( '' === $secret || 1 !== preg_match( '/^t=(\d{9,11}),v1=([a-f0-9]{64})$/', $header, $found ) ) {
			return false;
		}
		$time = (int) $found[1];
		if ( abs( time() - $time ) > 300 ) {
			return false;
		}
		return hash_equals( self::signature( $body, $time, $secret ), $header );
	}

	/*
	 * WordPress → front.
	 */

	/**
	 * Reads the address of the front's refresh route: on the domain of
	 * the front, over HTTPS (HTTP for a machine name without a dot, as on
	 * a test bench), nothing else.
	 *
	 * @param mixed  $raw   Address typed.
	 * @param string $front Front Site URL.
	 * @return string Empty when it is not such an address.
	 */
	public static function clean_url( $raw, string $front ): string {
		$url = is_scalar( $raw ) ? esc_url_raw( trim( (string) $raw ), array( 'http', 'https' ) ) : '';
		if ( '' === $url || '' === $front || strlen( $url ) > 300 ) {
			return '';
		}
		$a = wp_parse_url( $url );
		$b = wp_parse_url( $front );
		if ( ! is_array( $a ) || ! is_array( $b ) || empty( $a['host'] ) || empty( $b['host'] ) || strtolower( $a['host'] ) !== strtolower( $b['host'] ) || empty( $a['path'] ) || isset( $a['user'] ) || isset( $a['pass'] ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Where the refresh message goes. Empty while the link is not set up.
	 */
	public static function refresh_url(): string {
		$settings = Setup::settings();
		return self::clean_url( isset( $settings['refresh_url'] ) ? $settings['refresh_url'] : '', (string) $settings['front_url'] );
	}

	/**
	 * Whether a refresh message can be sent.
	 */
	public static function ready(): bool {
		return Setup::enabled() && '' !== self::refresh_url() && '' !== self::secret();
	}

	/**
	 * Notes the public path of an address, to be named in the message.
	 *
	 * @param mixed $url Address of a page, as WordPress gives it.
	 */
	private static function note( $url ): void {
		if ( ! is_string( $url ) || '' === $url ) {
			return;
		}
		$path = wp_parse_url( Resolver::public_url( $url ), PHP_URL_PATH );
		if ( is_string( $path ) && '' !== $path && strlen( $path ) <= 400 ) {
			self::$queue['paths'][ $path ] = true;
		}
	}

	/**
	 * The SEO fields of an item changed.
	 *
	 * @param mixed $object_type post, term or user.
	 * @param mixed $object_id   Object ID.
	 */
	public static function on_item( $object_type, $object_id ): void {
		$id = absint( $object_id );
		if ( 'post' === $object_type ) {
			self::note( get_permalink( $id ) );
		} elseif ( 'term' === $object_type ) {
			$link = get_term_link( $id );
			self::note( is_string( $link ) ? $link : '' );
			// A category can give texts to its own pages: they may all read differently now.
			$term = get_term( $id );
			if ( $term instanceof \WP_Term && \SEOsonar\Item_Templates::supports( (string) $term->taxonomy ) ) {
				self::$queue['all'] = true;
			}
		} else {
			self::$queue['all'] = true;
		}
	}

	/**
	 * The settings changed: any page may read differently.
	 */
	public static function on_all(): void {
		self::$queue['all'] = true;
	}

	/**
	 * A file SEOsonar hands to the front changed.
	 */
	public static function on_files(): void {
		self::$queue['files'] = true;
	}

	/**
	 * The redirections changed.
	 */
	public static function on_redirects(): void {
		self::$queue['redirects'] = true;
	}

	/**
	 * A page was published, changed while published, or taken down.
	 *
	 * @param mixed $new  New status.
	 * @param mixed $old  Old status.
	 * @param mixed $post Post.
	 */
	public static function on_post( $new, $old, $post ): void {
		if ( ! $post instanceof \WP_Post || ( 'publish' !== $new && 'publish' !== $old ) || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		if ( 'publish' !== $new ) {
			// Taken down: named by on_hidden(), at the address it had. WordPress now gives "?p=…" for it, which is not a page of the front (1.3.2).
			return;
		}
		self::note( get_permalink( $post ) );
	}

	/**
	 * A page has just stopped being public (unpublished, deleted, put behind
	 * a password, kept out of search engines): the front is told to make it
	 * again, at the address it had while public. WordPress no longer gives
	 * that address for a page that is not published, and says nothing at all
	 * when a password is added (1.3.2).
	 *
	 * @param mixed $post Page; null when a setting hid many pages at once.
	 */
	public static function on_hidden( $post ): void {
		if ( ! $post instanceof \WP_Post ) {
			self::$queue['all'] = true;
			return;
		}
		if ( ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		foreach ( \SEOsonar\Visibility::addresses( $post ) as $url ) {
			self::note( $url );
		}
	}

	/**
	 * A category or another term was edited.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $tt_id    Term taxonomy ID.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public static function on_term( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		if ( is_string( $taxonomy ) && is_taxonomy_viewable( $taxonomy ) ) {
			$link = get_term_link( absint( $term_id ), $taxonomy );
			self::note( is_string( $link ) ? $link : '' );
		}
	}

	/**
	 * What would be sent now.
	 *
	 * @return array|null Null when nothing changed.
	 */
	public static function message(): ?array {
		$q     = self::$queue;
		$paths = array_keys( $q['paths'] );
		if ( ! $q['all'] && ! $q['files'] && ! $q['redirects'] && empty( $paths ) ) {
			return null;
		}
		// Too many pages at once: the front reads everything again, once.
		$all = $q['all'] || count( $paths ) > self::MAX_PATHS;
		return array(
			'v'         => 1,
			'all'       => $all,
			'files'     => $q['files'],
			'redirects' => $q['redirects'],
			'paths'     => $all ? array() : $paths,
		);
	}

	/**
	 * Posts a message to the front.
	 *
	 * @param array $message  Message.
	 * @param bool  $blocking Whether to wait for the answer.
	 * @return array{ok:bool,code:int,error:string}
	 */
	public static function post( array $message, bool $blocking ): array {
		$url    = self::refresh_url();
		$secret = self::secret();
		if ( '' === $url || '' === $secret ) {
			return array(
				'ok'    => false,
				'code'  => 0,
				'error' => 'not set up',
			);
		}
		$body     = (string) wp_json_encode( $message );
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout'     => $blocking ? 8 : 2,
				'blocking'    => $blocking,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'         => 'application/json',
					'X-SEOsonar-Signature' => self::signature( $body, time(), $secret ),
				),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'    => false,
				'code'  => 0,
				'error' => mb_substr( (string) $response->get_error_message(), 0, 200 ),
			);
		}
		$code = $blocking ? (int) wp_remote_retrieve_response_code( $response ) : 0;
		return array(
			'ok'    => ! $blocking || ( $code >= 200 && $code < 300 ),
			'code'  => $code,
			'error' => '',
		);
	}

	/**
	 * At the end of the request: one message for all that changed. It
	 * does not wait for the front, so saving is never slowed down.
	 */
	public static function send(): void {
		$message     = self::message();
		self::$queue = array(
			'all'       => false,
			'files'     => false,
			'redirects' => false,
			'paths'     => array(),
		);
		if ( null === $message || ! self::ready() ) {
			return;
		}
		self::post( $message, false );
	}

	/*
	 * Front → WordPress.
	 */

	/**
	 * Registers the route the front reports to.
	 */
	public static function register(): void {
		register_rest_route(
			Rest::ROUTE_NAMESPACE,
			'/not-found',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'not_found' ),
				// Open to the front only: every message must carry the signature made with the secret (checked before the callback runs since 1.11.6).
				'permission_callback' => array( __CLASS__, 'can_report' ),
			)
		);
	}

	/**
	 * Who may post to /not-found: the front of this site, known by the signature of its message. No account is
	 * involved, the front is a server; a message that is too long or not signed with the shared secret is refused.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function can_report( \WP_REST_Request $request ) {
		$body = (string) $request->get_body();
		if ( strlen( $body ) > 4000 || ! self::signed( (string) $request->get_header( 'x_seosonar_signature' ), $body ) ) {
			return new \WP_Error( 'seosonar_signature', __( 'This message is not signed by the front of this site.', 'seosonar' ), array( 'status' => 401 ) );
		}
		return true;
	}

	/**
	 * POST /not-found: an address the front did not have.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function not_found( \WP_REST_Request $request ) {
		$body = (string) $request->get_body();
		if ( strlen( $body ) > 4000 || ! self::signed( (string) $request->get_header( 'x_seosonar_signature' ), $body ) ) {
			return new \WP_Error( 'seosonar_signature', __( 'This message is not signed by the front of this site.', 'seosonar' ), array( 'status' => 401 ) );
		}
		$minute = 'seosonar_front_nf_' . (int) floor( time() / 60 );
		// Counted in one move (1.3.2): messages sent at the same instant cannot share a count. Not counted, not kept.
		$count = Store::bump_temp( $minute, 1, 120 );
		if ( null === $count || $count > self::PER_MINUTE ) {
			return new \WP_Error( 'seosonar_busy', __( 'Too many addresses in a minute.', 'seosonar' ), array( 'status' => 429 ) );
		}

		$data = json_decode( $body, true );
		// json_decode() cleans nothing: the one value read is cleaned here, as soon as it is decoded (1.11.8) — no tag, a set
		// length. Rules::normalize() then makes a path of it, or nothing.
		$path = is_array( $data ) && isset( $data['path'] ) && is_string( $data['path'] ) ? substr( wp_strip_all_tags( $data['path'] ), 0, 2000 ) : '';
		$kept = false;
		if ( '' !== $path && '/' === $path[0] && class_exists( '\\SEOsonar\\Modules\\Redirects\\Rules' ) && \SEOsonar\Modules\Redirects\Rules::ready() ) {
			$clean = \SEOsonar\Modules\Redirects\Rules::normalize( $path );
			if ( '' !== $clean ) {
				\SEOsonar\Modules\Redirects\Rules::log_missing( $clean );
				$kept = true;
			}
		}
		return rest_ensure_response(
			array(
				'ok'   => true,
				'kept' => $kept,
			)
		);
	}

	/*
	 * Screen.
	 */

	/**
	 * Reads this card's part of the form.
	 *
	 * @param array $current Settings so far.
	 * @param array $input   Raw input of the module.
	 */
	public static function sanitize( array $current, array $input ): array {
		if ( array_key_exists( 'refresh_url', $input ) ) {
			$current['refresh_url'] = self::clean_url( $input['refresh_url'], (string) $current['front_url'] );
		}
		// A new secret is made on request, shown once to the person who asked, and never again.
		if ( ! empty( $input['new_secret'] ) && wp_validate_boolean( $input['new_secret'] ) && Roles::admin() ) {
			$secret = self::new_secret();
			if ( '' !== $secret ) {
				Store::set_temp( self::SHOWN . (int) get_current_user_id(), Vault::seal( $secret, self::PURPOSE ), 300 );
			}
		}
		return $current;
	}

	/**
	 * Sends a test message and comes back to the screen with its result.
	 */
	public static function test(): void {
		if ( ! Roles::admin() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::TEST );
		$result = self::post(
			array(
				'v'         => 1,
				'test'      => true,
				'all'       => false,
				'files'     => false,
				'redirects' => false,
				'paths'     => array(),
			),
			true
		);
		Store::set_temp( self::RESULT . (int) get_current_user_id(), $result, 120 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::SLUG ) );
		exit;
	}

	/**
	 * Prints the card.
	 *
	 * @param array $settings Module settings.
	 */
	public static function card( array $settings ): void {
		$user  = (int) get_current_user_id();
		$has   = '' !== self::secret();
		$url   = self::refresh_url();
		$shown = Store::get_temp( self::SHOWN . $user );
		$fresh = is_string( $shown ) ? Vault::open( $shown, self::PURPOSE ) : '';
		if ( false !== $shown ) {
			Store::delete_temp( self::SHOWN . $user );
		}
		$result = Store::get_temp( self::RESULT . $user );
		if ( false !== $result ) {
			Store::delete_temp( self::RESULT . $user );
		}

		Settings_Page::card_open( __( 'Link with the front', 'seosonar' ), __( 'Your front keeps what it read for a few minutes, and sees the addresses visitors do not find. With this link, SEOsonar tells the front what to read again right after a change, and the front tells SEOsonar which addresses were not found. Both messages are signed with one secret.', 'seosonar' ), 'headless' );

		if ( '' !== $fresh ) {
			echo '<div class="notice notice-success inline"><p><strong>' . esc_html__( 'Your new secret, shown this once. Copy it now into the settings of your front (SEOSONAR_SECRET), then restart the front.', 'seosonar' ) . '</strong></p>';
			echo '<p><input type="text" class="large-text code" readonly="readonly" value="' . esc_attr( $fresh ) . '" data-nx-select aria-label="' . esc_attr__( 'Secret', 'seosonar' ) . '" /></p></div>';
		}
		if ( is_array( $result ) ) {
			if ( ! empty( $result['ok'] ) ) {
				echo '<div class="notice notice-success inline" data-nx-report="' . esc_attr( Settings_Page::report_json( true, __( 'The front answered: the link works.', 'seosonar' ) ) ) . '"><p>' . esc_html__( 'The front answered: the link works.', 'seosonar' ) . '</p></div>';
			} else {
				$code = isset( $result['code'] ) ? (int) $result['code'] : 0;
				/* translators: 1: HTTP status code or 0, 2: technical reason, may be empty. */
				$said = __( 'The front did not accept the test (%1$s). %2$s Check the address below, and that the front has the same secret.', 'seosonar' );
				$said = trim( sprintf( $said, (string) $code, isset( $result['error'] ) ? (string) $result['error'] : '' ) );
				// A front answers a route asked with or without its last slash by sending to the other form: the message is not carried along.
				$hint = $code >= 300 && $code < 400 ? __( 'The front answered with a redirection: write the address exactly as the front serves it, with or without its last slash.', 'seosonar' ) : '';
				echo '<div class="notice notice-error inline" data-nx-report="' . esc_attr( Settings_Page::report_json( false, __( 'Link with the front', 'seosonar' ), array( $said, $hint ) ) ) . '"><p>' . esc_html( trim( $said . ' ' . $hint ) ) . '</p></div>';
			}
		}

		Settings_Page::field_open( __( 'Refresh Address of the Front', 'seosonar' ), 'nx-hl-refresh' );
		printf( '<input type="url" class="large-text code" id="nx-hl-refresh" name="%1$s" value="%2$s" placeholder="%3$s" spellcheck="false" />', esc_attr( 'seosonar[modules][' . Setup::ID . '][refresh_url]' ), esc_attr( isset( $settings['refresh_url'] ) ? (string) $settings['refresh_url'] : '' ), esc_attr( rtrim( (string) $settings['front_url'], '/' ) . '/api/seosonar-revalidate' ) );
		Settings_Page::field_close( __( 'The route of your front that receives the message. It must be on the domain of the Front Site URL above. Empty: nothing is sent.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Secret', 'seosonar' ), 'nx-hl-secret' );
		echo '<p>' . esc_html( $has ? __( 'A secret is kept, sealed, on this site. It is never shown again.', 'seosonar' ) : __( 'No secret yet.', 'seosonar' ) ) . '</p>';
		printf( '<label><input type="checkbox" id="nx-hl-secret" name="%1$s" value="1" /> %2$s</label>', esc_attr( 'seosonar[modules][' . Setup::ID . '][new_secret]' ), esc_html( $has ? __( 'Make a new secret when I save (the front must then be given the new one)', 'seosonar' ) : __( 'Make a secret when I save', 'seosonar' ) ) );
		Settings_Page::field_close( __( 'Shown once after saving, to copy into your front. It signs every message in both directions.', 'seosonar' ) );

		Settings_Page::field_open( __( 'State', 'seosonar' ) );
		if ( $has && '' !== $url ) {
			echo '<p>' . esc_html__( 'Set up: a message goes to the front after each change.', 'seosonar' ) . '</p>';
			printf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::TEST ), self::TEST ) ), esc_html__( 'Send a test message', 'seosonar' ) );
		} else {
			echo '<p>' . esc_html__( 'Not set up yet: it needs the address and a secret. Until then the front refreshes by itself after a few minutes, as before.', 'seosonar' ) . '</p>';
		}
		echo '<p class="description">' . esc_html( sprintf( /* translators: %s: address of a REST route. */ __( 'Your front reports the addresses it did not find to: %s', 'seosonar' ), rest_url( Rest::ROUTE_NAMESPACE . '/not-found' ) ) ) . '</p>';
		Settings_Page::field_close();
		Settings_Page::card_close();
	}
}
