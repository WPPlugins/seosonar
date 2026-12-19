<?php
/**
 * IndexNow: tells search engines which pages were published, changed or
 * removed, a minute after it happens.
 *
 * One message to IndexNow reaches every search engine of the protocol
 * (Bing, Yandex, Seznam, Naver and others). Google does not take part:
 * it learns of changes through the sitemap and Search Console.
 *
 * Nothing is sent while a page is saved: the addresses wait in a short
 * list, and a background event sends them together a minute later.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Indexnow;

use SEOsonar\Meta_Store;
use SEOsonar\Resolver;
use SEOsonar\Settings;
use SEOsonar\Sitemaps;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which addresses to send, keeps them, sends them, and keeps a
 * short record of what search engines answered.
 */
final class Ping {

	const ID       = 'indexnow';
	const ENDPOINT = 'https://api.indexnow.org/indexnow';
	const EVENT    = 'seosonar_indexnow_send';
	const QUEUE    = 'seosonar_indexnow_queue';
	const RECENT   = 'seosonar_indexnow_recent';
	const LOG      = 'seosonar_indexnow_log';
	const TRIES    = 'seosonar_indexnow_tries';
	const DELAY    = 60;
	const RETRY    = HOUR_IN_SECONDS;
	const MAX_TRY  = 3;
	const MAX_SEND = 10000;
	const MAX_LOG  = 100;
	const MAX_HAND = 100;
	const QUIET    = 600;

	/**
	 * Addresses noted during this request, saved once at its end.
	 *
	 * @var array<string,true>
	 */
	private static $noted = array();

	/**
	 * What a page was worth before it was saved: its address, if search
	 * engines could have it then.
	 *
	 * @var array<string,string>
	 */
	private static $before = array();

	/**
	 * Settings of this module.
	 *
	 * @return array{enabled:bool,skip:string[]}
	 */
	public static function settings(): array {
		$stored = Settings::module(
			self::ID,
			array(
				'enabled' => false,
				'skip'    => array(),
			)
		);
		$skip = array();
		foreach ( is_array( $stored['skip'] ) ? $stored['skip'] : array() as $key ) {
			if ( is_string( $key ) && 1 === preg_match( '/^(post|tax):[a-z0-9_\-]{1,32}$/', $key ) ) {
				$skip[] = $key;
			}
		}
		return array(
			'enabled' => (bool) $stored['enabled'],
			'skip'    => array_values( array_unique( $skip ) ),
		);
	}

	/**
	 * True when switched on.
	 */
	public static function enabled(): bool {
		return self::settings()['enabled'];
	}

	/**
	 * Why nothing can be sent now, or an empty string.
	 */
	public static function blocked(): string {
		if ( ! self::enabled() ) {
			return __( 'Instant indexing is switched off.', 'seosonar' );
		}
		if ( Settings::is_forced_noindex() ) {
			return __( 'Search engines are kept out of this site, so nothing is sent to them.', 'seosonar' );
		}
		if ( ! Key::is_public() ) {
			return __( 'This site is on a private address: search engines cannot open its pages, so nothing is sent.', 'seosonar' );
		}
		return '';
	}

	/**
	 * Content types that can be sent, with their names.
	 *
	 * @return array<string,string>
	 */
	public static function types(): array {
		$out = array();
		foreach ( Sitemaps::types() as $key => $label ) {
			$out[ $key ] = $label;
		}
		return $out;
	}

	/**
	 * True when the pages of a type are sent.
	 *
	 * @param string $type_key Type key.
	 */
	private static function type_on( string $type_key ): bool {
		return ! in_array( $type_key, self::settings()['skip'], true ) && Sitemaps::type_indexable( $type_key );
	}

	/**
	 * True when the SEO box of an item lets search engines index it.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 */
	private static function item_indexable( string $object_type, int $object_id ): bool {
		$row = Meta_Store::get( $object_type, $object_id );
		return ! ( isset( $row['robots']['index'] ) && false === $row['robots']['index'] );
	}

	/**
	 * True when the item points search engines to another address.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   Object ID.
	 * @param string $url         Its own address.
	 */
	private static function points_elsewhere( string $object_type, int $object_id, string $url ): bool {
		$row       = Meta_Store::get( $object_type, $object_id );
		$canonical = isset( $row['canonical'] ) ? (string) $row['canonical'] : '';
		return '' !== $canonical && untrailingslashit( Resolver::public_url( $canonical, true ) ) !== untrailingslashit( $url );
	}

	/**
	 * Public address of a post search engines may have, or empty.
	 *
	 * @param \WP_Post $post       Post, as it is or as it was.
	 * @param bool     $read_box   Whether to read its SEO box too.
	 */
	public static function post_url( \WP_Post $post, bool $read_box = true ): string {
		if ( 'publish' !== $post->post_status || '' !== $post->post_password || 'attachment' === $post->post_type || ! is_post_type_viewable( $post->post_type ) ) {
			return '';
		}
		if ( ! self::type_on( 'post:' . $post->post_type ) ) {
			return '';
		}
		/** This filter is documented in includes/Sitemaps.php */
		$excluded = apply_filters( 'seosonar_sitemap_excluded_posts', array(), $post->post_type );
		if ( is_array( $excluded ) && in_array( (int) $post->ID, array_map( 'intval', $excluded ), true ) ) {
			return '';
		}
		$link = get_permalink( $post );
		$url  = is_string( $link ) ? Resolver::public_url( $link ) : '';
		if ( '' === $url || ! Key::on_host( $url ) ) {
			return '';
		}
		if ( $read_box && ( ! self::item_indexable( 'post', (int) $post->ID ) || self::points_elsewhere( 'post', (int) $post->ID, $url ) ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Public address of a term search engines may have, or empty.
	 *
	 * @param \WP_Term $term     Term.
	 * @param bool     $read_box Whether to read its SEO box too.
	 */
	public static function term_url( \WP_Term $term, bool $read_box = true ): string {
		if ( ! is_taxonomy_viewable( $term->taxonomy ) ) {
			return '';
		}
		/** This filter is documented in includes/Sitemaps.php */
		$type_key = apply_filters( 'seosonar_sitemap_term_type_key', 'tax:' . $term->taxonomy, $term->taxonomy );
		if ( ! is_string( $type_key ) || ! self::type_on( $type_key ) ) {
			return '';
		}
		$link = get_term_link( $term );
		$url  = is_string( $link ) ? Resolver::public_url( $link ) : '';
		if ( '' === $url || ! Key::on_host( $url ) ) {
			return '';
		}
		if ( $read_box && ( ! self::item_indexable( 'term', (int) $term->term_id ) || self::points_elsewhere( 'term', (int) $term->term_id, $url ) ) ) {
			return '';
		}
		return $url;
	}

	/*
	 * What happens on the site.
	 */

	/**
	 * True when changes made now must not be sent on their own.
	 */
	private static function quiet(): bool {
		return '' !== self::blocked() || ( defined( 'WP_IMPORTING' ) && WP_IMPORTING );
	}

	/**
	 * Before a post is updated: its address and state as they were.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public static function before_post( $post_id ): void {
		if ( self::quiet() ) {
			return;
		}
		$post = get_post( (int) $post_id );
		// Kept from the first look: putting a post in the trash renames it
		// before WordPress says it is about to update it.
		if ( $post instanceof \WP_Post && ! isset( self::$before[ 'post:' . $post->ID ] ) ) {
			self::$before[ 'post:' . $post->ID ] = self::post_url( $post );
		}
	}

	/**
	 * After a post is saved, with its terms and SEO fields.
	 *
	 * @param mixed $post_id     Post ID.
	 * @param mixed $post        Post.
	 * @param mixed $update      Whether it existed.
	 * @param mixed $post_before Post as it was.
	 */
	public static function after_post( $post_id, $post = null, $update = false, $post_before = null ): void {
		if ( self::quiet() || ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		$now = self::post_url( $post );
		if ( isset( self::$before[ 'post:' . $post->ID ] ) ) {
			$was = self::$before[ 'post:' . $post->ID ];
		} else {
			$was = $post_before instanceof \WP_Post ? self::post_url( $post_before ) : '';
		}
		unset( self::$before[ 'post:' . $post->ID ] );
		// Published or changed: its address. Moved, removed or hidden: the
		// old one too, so search engines see that it went.
		if ( '' !== $now ) {
			self::note( $now );
		}
		if ( '' !== $was && $was !== $now ) {
			self::note( $was );
		}
	}

	/**
	 * A post is deleted at once, without the trash.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post.
	 */
	public static function deleting_post( $post_id, $post = null ): void {
		if ( self::quiet() ) {
			return;
		}
		$post = $post instanceof \WP_Post ? $post : get_post( (int) $post_id );
		if ( $post instanceof \WP_Post ) {
			$url = self::post_url( $post );
			if ( '' !== $url ) {
				self::note( $url );
			}
		}
	}

	/**
	 * Before a term is updated: its address as it was.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public static function before_term( $term_id, $taxonomy = '' ): void {
		if ( self::quiet() ) {
			return;
		}
		$term = get_term( (int) $term_id, is_string( $taxonomy ) ? $taxonomy : '' );
		if ( $term instanceof \WP_Term ) {
			self::$before[ 'term:' . $term->term_id ] = self::term_url( $term );
		}
	}

	/**
	 * After a term is created or saved, with its SEO fields.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $tt_id    Term taxonomy ID.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public static function after_term( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		if ( self::quiet() ) {
			return;
		}
		clean_term_cache( (int) $term_id, is_string( $taxonomy ) ? $taxonomy : '' );
		$term = get_term( (int) $term_id, is_string( $taxonomy ) ? $taxonomy : '' );
		if ( ! $term instanceof \WP_Term ) {
			return;
		}
		$now = self::term_url( $term );
		$was = self::$before[ 'term:' . $term->term_id ] ?? '';
		unset( self::$before[ 'term:' . $term->term_id ] );
		if ( '' !== $now ) {
			self::note( $now );
		}
		if ( '' !== $was && $was !== $now ) {
			self::note( $was );
		}
	}

	/**
	 * A term is about to be deleted.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public static function deleting_term( $term_id, $taxonomy = '' ): void {
		if ( self::quiet() ) {
			return;
		}
		$term = get_term( (int) $term_id, is_string( $taxonomy ) ? $taxonomy : '' );
		if ( $term instanceof \WP_Term ) {
			$url = self::term_url( $term );
			if ( '' !== $url ) {
				self::note( $url );
			}
		}
	}

	/**
	 * Notes an address, to be sent with the others of this request.
	 *
	 * @param string $url Address.
	 */
	private static function note( string $url ): void {
		if ( empty( self::$noted ) ) {
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
		}
		self::$noted[ $url ] = true;
	}

	/**
	 * End of the request: the noted addresses join the list, once, and the
	 * background event that sends them is set for a minute later.
	 */
	public static function flush(): void {
		$urls        = array_keys( self::$noted );
		self::$noted = array();
		if ( empty( $urls ) ) {
			return;
		}
		// An address sent a few minutes ago is not sent again for a second save.
		$recent = self::recent();
		$fresh  = array();
		foreach ( $urls as $url ) {
			$at = $recent[ md5( $url ) ] ?? 0;
			if ( time() - $at >= self::QUIET ) {
				$fresh[] = $url;
			}
		}
		if ( ! empty( $fresh ) ) {
			self::queue_add( $fresh );
		}
	}

	/**
	 * Another plugin tells of pages it changed, such as the pages of a
	 * separate front: they are sent like any page of WordPress, a minute
	 * later, with the others of this request.
	 *
	 * @param mixed $urls Paths or whole addresses of the public site.
	 */
	public static function notify( $urls ): void {
		if ( '' !== self::blocked() || ! is_array( $urls ) ) {
			return;
		}
		foreach ( array_slice( $urls, 0, self::MAX_HAND * 10 ) as $line ) {
			$url = is_string( $line ) ? Key::typed( $line ) : '';
			if ( '' !== $url ) {
				self::note( $url );
			}
		}
	}

	/**
	 * Adds addresses to the waiting list and sets the event.
	 *
	 * @param string[] $urls Addresses.
	 */
	public static function queue_add( array $urls ): void {
		$queue = self::queue();
		foreach ( $urls as $url ) {
			if ( is_string( $url ) && ! in_array( $url, $queue, true ) ) {
				$queue[] = $url;
			}
		}
		// The list never grows without end: the most recent changes are kept.
		$queue = array_slice( $queue, -self::MAX_SEND );
		Store::set( self::QUEUE, $queue, false );
		if ( ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::EVENT );
		}
	}

	/**
	 * The addresses waiting to be sent.
	 *
	 * @return string[]
	 */
	public static function queue(): array {
		$queue = Store::get( self::QUEUE, array() );
		return is_array( $queue ) ? array_values( array_filter( $queue, 'is_string' ) ) : array();
	}

	/**
	 * When each address was last sent: md5 of the address => time.
	 *
	 * @return array<string,int>
	 */
	private static function recent(): array {
		$recent = Store::get( self::RECENT, array() );
		return is_array( $recent ) ? array_map( 'intval', $recent ) : array();
	}

	/**
	 * Remembers that addresses were just sent; forgets what is old.
	 *
	 * @param string[] $urls Addresses.
	 */
	private static function remember( array $urls ): void {
		$recent = array_filter(
			self::recent(),
			static function ( $at ) {
				return time() - (int) $at < self::QUIET;
			}
		);
		foreach ( $urls as $url ) {
			$recent[ md5( $url ) ] = time();
		}
		Store::set( self::RECENT, array_slice( $recent, -2000, null, true ), false );
	}

	/*
	 * Sending.
	 */

	/**
	 * Where IndexNow is asked.
	 */
	public static function endpoint(): string {
		/**
		 * Filters the address IndexNow is reached at (for tests).
		 *
		 * @param string $endpoint Address.
		 */
		$filtered = apply_filters( 'seosonar_indexnow_endpoint', self::ENDPOINT );
		$filtered = is_string( $filtered ) ? esc_url_raw( $filtered, array( 'https', 'http' ) ) : '';
		return '' !== $filtered ? $filtered : self::ENDPOINT;
	}

	/**
	 * Background event: sends the waiting list.
	 */
	public static function cron_send(): void {
		$queue = self::queue();
		if ( empty( $queue ) ) {
			return;
		}
		if ( '' !== self::blocked() ) {
			// Switched off or kept out meanwhile: the list is dropped.
			Store::delete( self::QUEUE );
			Store::delete( self::TRIES );
			return;
		}
		Store::delete( self::QUEUE );
		$result = self::send( $queue, 'auto' );
		if ( $result['again'] ) {
			$tries = (int) Store::get( self::TRIES, 0 ) + 1;
			if ( $tries < self::MAX_TRY ) {
				Store::set( self::TRIES, $tries, false );
				// Back in the list, ahead of what changed since; sent again later.
				Store::set( self::QUEUE, array_slice( array_values( array_unique( array_merge( $queue, self::queue() ) ) ), -self::MAX_SEND ), false );
				wp_clear_scheduled_hook( self::EVENT );
				wp_schedule_single_event( time() + self::RETRY, self::EVENT );
				return;
			}
		}
		Store::delete( self::TRIES );
		// What was saved while this list was being sent goes a minute later.
		if ( ! empty( self::queue() ) && ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::EVENT );
		}
	}

	/**
	 * Sends addresses now, and writes the answer in the record.
	 *
	 * @param string[] $urls Addresses, all of this site's public host.
	 * @param string   $via  auto, hand or list.
	 * @return array{code:int,ok:bool,again:bool,count:int,note:string}
	 */
	public static function send( array $urls, string $via ): array {
		$urls = array_values(
			array_unique(
				array_filter(
					$urls,
					static function ( $url ) {
						return is_string( $url ) && strlen( $url ) <= 2048 && Key::on_host( $url );
					}
				)
			)
		);
		$urls = array_slice( $urls, 0, self::MAX_SEND );
		if ( empty( $urls ) ) {
			return array(
				'code'  => 0,
				'ok'    => false,
				'again' => false,
				'count' => 0,
				'note'  => __( 'No address of this site to send.', 'seosonar' ),
			);
		}
		$answer = wp_remote_post(
			self::endpoint(),
			array(
				'timeout'    => 15,
				'user-agent' => 'SEOsonar/' . SEOSONAR_VERSION . '; ' . home_url( '/' ),
				'headers'    => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'       => (string) wp_json_encode(
					array(
						'host'        => Key::host(),
						'key'         => Key::get(),
						'keyLocation' => Key::location(),
						'urlList'     => $urls,
					),
					JSON_UNESCAPED_SLASHES
				),
			)
		);
		$code  = is_wp_error( $answer ) ? 0 : (int) wp_remote_retrieve_response_code( $answer );
		$ok    = in_array( $code, array( 200, 202 ), true );
		$again = 0 === $code || 429 === $code || $code >= 500;
		$note  = is_wp_error( $answer ) ? Settings::clean_text( $answer->get_error_message(), 200 ) : '';
		if ( $ok ) {
			self::remember( $urls );
		}
		self::log(
			array(
				'at'    => time(),
				'via'   => in_array( $via, array( 'auto', 'hand', 'list' ), true ) ? $via : 'auto',
				'code'  => $code,
				'count' => count( $urls ),
				'urls'  => array_slice( $urls, 0, 20 ),
				'note'  => $note,
			)
		);
		return array(
			'code'  => $code,
			'ok'    => $ok,
			'again' => $again,
			'count' => count( $urls ),
			'note'  => $note,
		);
	}

	/**
	 * Adds one line to the record; the oldest go past a hundred.
	 *
	 * @param array $entry Line.
	 */
	private static function log( array $entry ): void {
		$log   = self::history();
		$log[] = $entry;
		Store::set( self::LOG, array_slice( $log, -self::MAX_LOG ), false );
	}

	/**
	 * The record of what was sent, the oldest first.
	 *
	 * @return array<int,array{at:int,via:string,code:int,count:int,urls:string[],note:string}>
	 */
	public static function history(): array {
		$log = Store::get( self::LOG, array() );
		$out = array();
		foreach ( is_array( $log ) ? $log : array() as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['at'], $entry['code'] ) ) {
				continue;
			}
			$out[] = array(
				'at'    => (int) $entry['at'],
				'via'   => isset( $entry['via'] ) && is_string( $entry['via'] ) ? $entry['via'] : 'auto',
				'code'  => (int) $entry['code'],
				'count' => isset( $entry['count'] ) ? (int) $entry['count'] : 0,
				'urls'  => isset( $entry['urls'] ) && is_array( $entry['urls'] ) ? array_values( array_filter( $entry['urls'], 'is_string' ) ) : array(),
				'note'  => isset( $entry['note'] ) && is_string( $entry['note'] ) ? $entry['note'] : '',
			);
		}
		return $out;
	}

	/**
	 * Empties the record.
	 */
	public static function clear_history(): void {
		Store::delete( self::LOG );
	}

	/**
	 * What an answer of IndexNow means, in words.
	 *
	 * @param int $code HTTP status code; 0 when nothing answered.
	 */
	public static function words( int $code ): string {
		switch ( $code ) {
			case 200:
				return __( 'Accepted: search engines were told.', 'seosonar' );
			case 202:
				return __( 'Received: the key is being checked. The pages are handled once it is confirmed.', 'seosonar' );
			case 400:
				return __( 'Refused: the message was not understood.', 'seosonar' );
			case 403:
				return __( 'Refused: the key file was not found on the site, or it holds another key. Check the key file.', 'seosonar' );
			case 422:
				return __( 'Refused: some addresses are not of this site, or the key does not match it.', 'seosonar' );
			case 429:
				return __( 'Too many messages: sent again later.', 'seosonar' );
			case 0:
				return __( 'IndexNow could not be reached.', 'seosonar' );
		}
		return $code >= 500
			/* translators: %s: an HTTP status code, such as 503. */
			? sprintf( __( 'IndexNow had a problem on its side (code %s).', 'seosonar' ), number_format_i18n( $code ) )
			/* translators: %s: an HTTP status code. */
			: sprintf( __( 'Unexpected answer (code %s).', 'seosonar' ), number_format_i18n( $code ) );
	}

	/**
	 * Sets nothing; clears the event when the plugin is switched off.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::EVENT );
	}
}
