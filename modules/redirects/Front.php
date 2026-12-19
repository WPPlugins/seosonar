<?php
/**
 * Redirections, on the public side: sends an old address to its new
 * one, and notes the addresses nothing answers.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * The part that runs for visitors.
 */
final class Front {

	/**
	 * The path asked for, once a rule said it is gone for good.
	 *
	 * @var bool
	 */
	private static $gone = false;

	/**
	 * Whether a rule answered this request.
	 *
	 * @var bool
	 */
	private static $answered = false;

	/**
	 * The path of the request, as the rules know it.
	 *
	 * @return string Empty when the request is not one a rule may take.
	 */
	public static function path(): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) || ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}
		// Kept as an address: what is not part of one (markup, spaces, line breaks) goes here, the rest in normalize().
		$uri = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only looked at to leave REST requests alone.
		if ( isset( $_GET['rest_route'] ) ) {
			return '';
		}
		return Rules::normalize( '/' . ltrim( (string) $uri, '/' ) );
	}

	/**
	 * The query of the request, as it came.
	 */
	private static function raw_query(): string {
		if ( ! isset( $_SERVER['QUERY_STRING'] ) || ! is_string( $_SERVER['QUERY_STRING'] ) || '' === $_SERVER['QUERY_STRING'] ) {
			return '';
		}
		// Cleaned as the query of an address: what is not part of one (markup, spaces, line breaks) goes.
		return ltrim( esc_url_raw( '?' . wp_unslash( $_SERVER['QUERY_STRING'] ) ), '?' );
	}

	/**
	 * Whether an address is on this site: its own domain, or the domain of
	 * its separate front.
	 *
	 * @param string $url Whole address.
	 */
	private static function own( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		$own = array( strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) );
		if ( '' !== \SEOsonar\Settings::public_origin() ) {
			$own[] = strtolower( (string) wp_parse_url( \SEOsonar\Settings::public_origin(), PHP_URL_HOST ) );
		}
		return in_array( $host, array_filter( $own ), true );
	}

	/**
	 * What the rules say of an address: nothing, "gone for good", or the
	 * address to go to. One place, so WordPress and a separate front give
	 * the same answer.
	 *
	 * @param string $path Normalized path.
	 * @param string $raw  Query of the request, as it came.
	 * @return array{id:int,code:int,url:string,location:string}|null url: the whole address;
	 *         location: the same, as a path when it is on this site. Both empty for 410.
	 */
	public static function decide( string $path, string $raw ): ?array {
		if ( '' === $path || Rules::index()['count'] < 1 ) {
			return null;
		}
		$query = Rules::query( $raw );
		$rule  = Rules::find( $path, $query );
		if ( null === $rule ) {
			return null;
		}
		if ( 410 === $rule['code'] ) {
			return array(
				'id'       => (int) $rule['id'],
				'code'     => 410,
				'url'      => '',
				'location' => '',
			);
		}
		$target = $rule['target'];
		if ( '' === $target ) {
			return null;
		}
		$local = '/' === $target[0];
		$url   = $local ? home_url( $target ) : $target;
		// Never back to the address asked for.
		if ( $rule['query'] ? Rules::address( $url ) === $path . '?' . $query : Rules::normalize( $url ) === $path ) {
			return null;
		}
		// What followed the question mark follows to the new address. When
		// the rule was written for that query, only the tags of ads follow.
		// And only to an address of this site (1.4.0): until then it followed
		// to any address, so a visitor could add parameters of their choice to
		// the address of another site.
		$carry = self::own( $url ) ? ( $rule['query'] ? Rules::tracking( $raw ) : $raw ) : '';
		// A new address with its own query keeps it as the owner wrote it.
		$tail = '' !== $carry && false === strpos( $url, '?' ) && strlen( $carry ) <= 1500 ? '?' . $carry : '';
		$url  = wp_sanitize_redirect( $url . $tail );
		if ( '' === $url ) {
			return null;
		}
		return array(
			'id'       => (int) $rule['id'],
			'code'     => (int) $rule['code'],
			'url'      => $url,
			'location' => $local ? self::local( wp_sanitize_redirect( $target . $tail ) ) : $url,
		);
	}

	/**
	 * GET /redirect?uri=/old-page/?x=1 — what a separate front must do
	 * with an address: the answer WordPress itself would give.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	/**
	 * An address on this site, as a separate front is handed it: one slash
	 * first, never two (1.3.6). Cleaning an address takes characters out of
	 * it, and "/$/other.example/" then reads "//other.example/", which a
	 * browser or a front takes for another site.
	 *
	 * @param string $location Path, with its query.
	 */
	private static function local( string $location ): string {
		return '/' . ltrim( $location, "/\\ \t" );
	}

	public static function rest_find( \WP_REST_Request $request ) {
		$uri = \SEOsonar\Rest::normalize_uri( $request['uri'] );
		if ( is_wp_error( $uri ) ) {
			return $uri;
		}
		$parts = wp_parse_url( $uri );
		$path  = Rules::normalize( is_array( $parts ) && isset( $parts['path'] ) ? (string) $parts['path'] : '/' );
		$found = self::decide( $path, is_array( $parts ) && isset( $parts['query'] ) ? (string) $parts['query'] : '' );
		if ( null === $found ) {
			return rest_ensure_response( array( 'redirect' => false ) );
		}
		Rules::hit( $found['id'] );
		return rest_ensure_response(
			array(
				'redirect' => true,
				'code'     => $found['code'],
				'location' => $found['location'],
			)
		);
	}

	/**
	 * Looks, before WordPress searches for the page, whether a rule takes
	 * the address. Nothing is read when no rule is switched on.
	 */
	public static function maybe_redirect(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) ) {
			return;
		}
		if ( Rules::index()['count'] < 1 ) {
			return;
		}
		$found = self::decide( self::path(), self::raw_query() );
		if ( null === $found ) {
			return;
		}
		if ( 410 === $found['code'] ) {
			self::$gone     = true;
			self::$answered = true;
			Rules::hit( $found['id'] );
			return;
		}
		$rule = $found;
		$url  = $found['url'];
		self::$answered = true;
		Rules::hit( $rule['id'] );
		// The owner of the site wrote where this goes, another site included: wp_safe_redirect() would refuse those.
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		if ( wp_redirect( $url, $rule['code'], 'SEOsonar' ) ) {
			exit;
		}
	}

	/**
	 * Answers "gone for good" for an address a rule marked so. Runs before
	 * WordPress tries to guess another page for the address.
	 */
	public static function on_gone(): void {
		global $wp_query;
		if ( ! self::$gone ) {
			return;
		}
		remove_action( 'template_redirect', 'redirect_canonical' );
		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}
		status_header( 410 );
		nocache_headers();
	}

	/**
	 * Notes an address nothing answered. Runs after WordPress had its
	 * chance to send the visitor to the page it guessed.
	 */
	public static function on_missing(): void {
		if ( self::$answered || ! is_404() || ! Rules::ready() || ! Rules::settings()['log'] ) {
			return;
		}
		$path = self::path();
		if ( '' !== $path ) {
			Rules::log_missing( $path );
		}
	}

	/** Message a linked front signs to read the list. */
	const LIST_MESSAGE = 'redirects';

	/**
	 * Who may read the list of redirections (1.4.0). Until then it was read
	 * by whoever could read the tags of a page: with "Public REST Route" on,
	 * anyone could list every rule of the site, up to 5,000, with where each
	 * one leads. Now:
	 * - someone logged in who holds the right to the tools of SEOsonar, the
	 *   same right that opens the Redirections screen (1.11.6: until then,
	 *   whoever could write a post read the whole list, where each rule
	 *   leads included). Any other account is treated as a visitor;
	 * - a front that is linked to this site (SEOsonar, Headless, "Link with
	 *   the front"), and signs its request with the secret they share;
	 * - when no front is linked, and only then, anyone if the public route
	 *   is on: such a front has nothing to sign with. It gets the addresses
	 *   concerned, never where they lead.
	 *
	 * @param \WP_REST_Request|null $request Request.
	 */
	public static function can_list( $request = null ): bool {
		if ( ! \SEOsonar\Modules\Headless\Setup::enabled() ) {
			return false;
		}
		if ( \SEOsonar\Roles::tools() ) {
			return true;
		}
		$public = ! empty( \SEOsonar\Modules\Headless\Setup::settings()['rest_public'] );
		if ( '' === \SEOsonar\Modules\Headless\Front_Link::secret() ) {
			return $public;
		}
		$header = $request instanceof \WP_REST_Request ? (string) $request->get_header( 'x_seosonar_signature' ) : '';
		if ( '' !== $header && \SEOsonar\Modules\Headless\Front_Link::signed( $header, self::LIST_MESSAGE ) ) {
			return true;
		}
		if ( $public && '' === $header && false === \SEOsonar\Store::get_temp( \SEOsonar\Modules\Headless\Front_Link::UNSIGNED ) ) {
			// A front set up before 1.4.0 asks without signing: the Headless screen says what to update. Noted
			// once a day at most, whoever asks: a visitor cannot make the site write at each request.
			\SEOsonar\Store::set_temp( \SEOsonar\Modules\Headless\Front_Link::UNSIGNED, time(), DAY_IN_SECONDS );
		}
		return false;
	}

	/**
	 * GET /redirects — the rules that are on, for a front that renders the
	 * pages itself.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest_list() {
		// Where each rule leads, and with which code, is for those who manage the site. The front only needs to
		// know which addresses are worth asking about (1.4.0): it then asks for each one, as it always did.
		// The whole rule (target, code, query) is for those who may open the Redirections screen, nobody else (1.11.6).
		$whole = \SEOsonar\Roles::tools();
		$rules = array();
		foreach ( Rules::listing( '', 1, 5000 )['rows'] as $row ) {
			if ( ! $row['enabled'] ) {
				continue;
			}
			$exact = Rules::EXACT === $row['kind'];
			$mark  = $exact ? strpos( $row['source'], '?' ) : false;
			if ( ! $whole ) {
				$rules[] = array(
					'source' => $row['source'],
					'match'  => Rules::PREFIX === $row['kind'] ? 'prefix' : ( Rules::REGEX === $row['kind'] ? 'regex' : 'exact' ),
					'path'   => false === $mark ? $row['source'] : substr( $row['source'], 0, $mark ),
				);
				continue;
			}
			$rules[] = array(
				'source' => $row['source'],
				'match'  => Rules::PREFIX === $row['kind'] ? 'prefix' : ( Rules::REGEX === $row['kind'] ? 'regex' : 'exact' ),
				// An exact rule may hold a query: its path, and its query as
				// SEOsonar compares it (names and values decoded, in small
				// letters, sorted, tags of ads left out).
				'path'   => false === $mark ? $row['source'] : substr( $row['source'], 0, $mark ),
				'query'  => false === $mark ? '' : substr( $row['source'], $mark + 1 ),
				'target' => $row['target'],
				'code'   => $row['code'],
			);
		}
		return rest_ensure_response( array( 'redirects' => $rules ) );
	}

	/**
	 * Registers the route, when the Headless module is switched on.
	 */
	public static function rest_register(): void {
		if ( ! class_exists( '\\SEOsonar\\Modules\\Headless\\Setup' ) || ! \SEOsonar\Modules\Headless\Setup::enabled() ) {
			return;
		}
		register_rest_route(
			\SEOsonar\Rest::ROUTE_NAMESPACE,
			'/redirect',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_find' ),
				'permission_callback' => array( '\\SEOsonar\\Modules\\Headless\\Meta_Route', 'can_read' ),
				'args'                => array(
					'uri' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
		register_rest_route(
			\SEOsonar\Rest::ROUTE_NAMESPACE,
			'/redirects',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_list' ),
				'permission_callback' => array( __CLASS__, 'can_list' ),
			)
		);
	}
}
