<?php
/**
 * llms.txt: a short Markdown map of the site for AI assistants (ChatGPT,
 * Claude, Perplexity, Gemini…), as described at llmstxt.org. And, when the
 * owner wants it, llms-full.txt: the text of the main pages in one file.
 *
 * The files are made in the background and kept: serving one reads one
 * stored row. They are made again a few minutes after a change.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Llms;

use SEOsonar\Context;
use SEOsonar\Installer;
use SEOsonar\Resolver;
use SEOsonar\Front_Map;
use SEOsonar\Settings;
use SEOsonar\Sitemaps;
use SEOsonar\Store;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * What goes in the files, and making them.
 */
final class Build {

	const ID        = 'llms';
	const TEXT      = 'seosonar_llms_text';
	const FULL      = 'seosonar_llms_full';
	const INTRO     = 'seosonar_llms_intro';
	const STATE     = 'seosonar_llms_state';
	const EVENT     = 'seosonar_llms_build';
	const DELAY     = 300;
	const WRITING   = 'seosonar_llms_writing';
	const MAX_LIMIT = 500;
	const MAX_FULL  = 500;
	const MAX_BYTES = 2000000;
	const MAX_PAGE  = 20000;
	const MAX_HTML  = 300000;

	/** Store key: the page each address of the "main pages" list was tied to when the list was saved (1.3.7). */
	const MAIN_IDS = 'seosonar_llms_main_ids';

	/** Store key: the IDs of the posts the stored files were made from (1.3.6). */
	const IDS = 'seosonar_llms_ids';

	/**
	 * The posts read while the files are made: ID => true.
	 *
	 * @var array<int,bool>
	 */
	private static $used = array();
	const MAX_LIST  = 20;
	const MAX_SKIP  = 100;

	/**
	 * Types listed under "Optional": an assistant short of room may skip them.
	 */
	const SECONDARY = array( 'tax:post_tag', 'tax:product_tag' );

	/**
	 * Settings of this module.
	 *
	 * @return array{enabled:bool,summary:string,types:string[],limit:int,shop:bool,front:bool,main:string[],skip:string[],vouched:string[],full:bool,full_types:string[],full_limit:int}
	 */
	public static function settings(): array {
		$stored = Settings::module(
			self::ID,
			array(
				'enabled'    => false,
				'summary'    => '',
				'types'      => array(),
				'types_set'  => false,
				'limit'      => 100,
				'shop'       => true,
				'front'      => true,
				'main'       => array(),
				'skip'       => array(),
				'vouched'    => array(),
				'full'       => false,
				'full_types' => array( 'post:page', 'post:post' ),
				'full_limit' => 50,
			)
		);
		$known = array_keys( self::types() );
		$types = ! empty( $stored['types_set'] ) && is_array( $stored['types'] )
			? array_values( array_intersect( $known, array_filter( $stored['types'], 'is_string' ) ) )
			: $known;
		$full  = is_array( $stored['full_types'] ) ? array_values( array_intersect( $known, array_filter( $stored['full_types'], 'is_string' ) ) ) : array();
		$main = self::clean_list( $stored['main'], self::MAX_LIST );
		return array(
			'enabled'    => (bool) $stored['enabled'],
			'summary'    => Settings::clean_text( $stored['summary'], 300 ),
			'types'      => $types,
			'limit'      => max( 1, min( self::MAX_LIMIT, (int) $stored['limit'] ) ),
			'shop'       => (bool) $stored['shop'],
			'front'      => (bool) $stored['front'],
			'main'       => $main,
			'skip'       => self::clean_list( $stored['skip'], self::MAX_SKIP ),
			// Addresses of the main pages WordPress knows no page for, that the person said are served by the front
			// or by another tool (1.3.8). Only addresses still in the list count.
			'vouched'    => array_values( array_intersect( self::clean_list( $stored['vouched'], self::MAX_LIST ), $main ) ),
			'full'       => (bool) $stored['full'],
			'full_types' => array_values( array_filter( $full, static function ( $key ) {
				return 0 === strpos( $key, 'post:' );
			} ) ),
			'full_limit' => max( 1, min( self::MAX_FULL, (int) $stored['full_limit'] ) ),
		);
	}

	/**
	 * A stored list of addresses, as strings.
	 *
	 * @param mixed $raw List.
	 * @param int   $max Most kept.
	 * @return string[]
	 */
	private static function clean_list( $raw, int $max ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $line ) {
			if ( is_string( $line ) && '' !== $line ) {
				$out[] = $line;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, $max );
	}

	/**
	 * The owner's own words placed under the summary: several lines,
	 * Markdown without headings.
	 */
	public static function intro(): string {
		$intro = Store::get( self::INTRO, '' );
		return is_string( $intro ) ? $intro : '';
	}

	/**
	 * Cleans the owner's words: plain text in lines, no markup, no heading.
	 *
	 * @param mixed $raw What was typed.
	 */
	public static function clean_intro( $raw ): string {
		$text  = is_string( $raw ) ? wp_strip_all_tags( $raw ) : '';
		$text  = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$lines = array();
		foreach ( explode( "\n", $text ) as $line ) {
			$line = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $line );
			// No heading: the file keeps the shape the format asks for.
			$line    = (string) preg_replace( '/^\s*#+\s*/', '', $line );
			$lines[] = rtrim( $line );
		}
		$text = trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) ) );
		return mb_substr( $text, 0, 3000 );
	}

	/**
	 * Content types that can be listed, with their names.
	 *
	 * @return array<string,string>
	 */
	public static function types(): array {
		return Sitemaps::types();
	}

	/**
	 * Why the files are not served, or an empty string.
	 */
	public static function blocked(): string {
		if ( ! self::settings()['enabled'] ) {
			return __( 'llms.txt is switched off.', 'seosonar' );
		}
		if ( Settings::is_forced_noindex() ) {
			return __( 'Search engines are kept out of this site, so llms.txt is not served either.', 'seosonar' );
		}
		$others = Installer::detect_conflicts();
		if ( ! empty( $others ) ) {
			/* translators: %s: names of other SEO plugins. */
			return sprintf( __( 'Another SEO plugin is active (%s): it may serve its own llms.txt, so SEOsonar does not.', 'seosonar' ), implode( ', ', $others ) );
		}
		return '';
	}

	/*
	 * Writing Markdown safely.
	 */

	/**
	 * Words for one line: no markup, no line break, short.
	 *
	 * @param string $text Text.
	 * @param int    $max  Longest length.
	 */
	public static function line( string $text, int $max = 300 ): string {
		$text = Tokens::plain( $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( mb_strlen( $text ) > $max ) {
			$text = rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…';
		}
		return $text;
	}

	/**
	 * A Markdown link: brackets in the name and parentheses or spaces in
	 * the address cannot break it.
	 *
	 * @param string $name Name.
	 * @param string $url  Address.
	 */
	public static function link( string $name, string $url ): string {
		$name = str_replace( array( '[', ']' ), array( '(', ')' ), self::line( $name, 150 ) );
		$url  = str_replace( array( '(', ')', ' ', '<', '>' ), array( '%28', '%29', '%20', '%3C', '%3E' ), esc_url_raw( $url, array( 'https', 'http' ) ) );
		return '[' . ( '' !== $name ? $name : $url ) . '](' . $url . ')';
	}

	/**
	 * One entry of a list.
	 *
	 * @param string $name Name.
	 * @param string $url  Address.
	 * @param string $note Words after it.
	 */
	private static function entry( string $name, string $url, string $note ): string {
		$note = self::line( $note );
		return '- ' . self::link( $name, $url ) . ( '' !== $note ? ': ' . $note : '' );
	}

	/**
	 * An address compared without its last slash, its case of host or a query.
	 *
	 * @param string $url Address.
	 */
	public static function same( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		return strtolower( (string) $parts['host'] ) . '/' . trim( isset( $parts['path'] ) ? (string) $parts['path'] : '', '/' );
	}

	/*
	 * What goes in.
	 */

	/**
	 * The page's description, title of the list and SEO verdict, as the
	 * head of the page says them.
	 *
	 * @param string $object_type post or term.
	 * @param int    $object_id   ID.
	 * @param string $url         Its public address.
	 * @return string|null Its description, or null when it must stay out.
	 */
	private static function described( string $object_type, int $object_id, string $url ): ?string {
		// A description can be made from the text of the page itself (%excerpt%). Nothing of a page is read here
		// unless it is public at this moment (1.3.5): published, with no password at all. Whoever calls this for a
		// page that is not gets "left out", wherever the call comes from.
		if ( 'post' === $object_type ) {
			$read = get_post( $object_id );
			if ( ! $read instanceof \WP_Post || 'publish' !== $read->post_status || '' !== (string) $read->post_password ) {
				return null;
			}
		}
		$context = Context::for_object( $object_type, $object_id );
		if ( null === $context ) {
			return null;
		}
		if ( 'post' === $object_type ) {
			// Kept with the files: a page that leaves the public side is then known to be in them by its ID, not only by its address (1.3.6).
			self::$used[ $object_id ] = true;
		}
		$resolved = Resolver::resolve( $context );
		$robots   = isset( $resolved['robots']['value'] ) && is_array( $resolved['robots']['value'] ) ? $resolved['robots']['value'] : array();
		if ( isset( $robots['index'] ) && false === $robots['index'] ) {
			return null;
		}
		$canonical = isset( $resolved['canonical']['value'] ) ? (string) $resolved['canonical']['value'] : '';
		if ( '' !== $canonical && self::same( $canonical ) !== self::same( $url ) ) {
			return null; // Points to another address: that one counts, not this.
		}
		return isset( $resolved['description']['value'] ) ? (string) $resolved['description']['value'] : '';
	}

	/**
	 * The price of a product in plain words, from the HTML WooCommerce makes.
	 *
	 * For a product on sale that HTML holds the old price struck out, the new
	 * one, and two sentences for screen readers. With the tags taken away
	 * (until 1.4.0) it all ran together: "25,00 € Original price was:
	 * 25,00 €.20,00 €Current price is: 20,00 €.". The sentences for screen
	 * readers are left out, and a sale reads "20,00 € (was 25,00 €)".
	 *
	 * @param string $html Price, as WooCommerce prints it.
	 */
	public static function price_text( string $html ): string {
		$html = (string) preg_replace( '#<(span|small|p)\b[^>]*\bscreen-reader-text\b[^>]*>.*?</\1>#is', ' ', $html );
		$text = static function ( $part ) {
			return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $part ), ENT_QUOTES, 'UTF-8' ) ) );
		};
		if ( 1 === preg_match( '#<del\b[^>]*>(.*?)</del>(.*?)<ins\b[^>]*>(.*?)</ins>(.*)$#is', $html, $found ) ) {
			$was  = $text( $found[1] );
			$now  = $text( $found[3] );
			$rest = $text( $found[4] );
			if ( '' !== $was && '' !== $now ) {
				/* translators: 1: the price now, 2: the price before the sale. */
				return trim( sprintf( __( '%1$s (was %2$s)', 'seosonar' ), $now, $was ) . ( '' !== $rest ? ' ' . $rest : '' ) );
			}
		}
		return $text( $html );
	}

	/**
	 * Price and availability of a product, in words.
	 *
	 * @param int $product_id Product ID.
	 */
	private static function shop_note( int $product_id ): string {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		$product = wc_get_product( $product_id );
		if ( ! $product || ! is_object( $product ) ) {
			return '';
		}
		$parts = array();
		$price = method_exists( $product, 'get_price_html' ) ? self::line( self::price_text( (string) $product->get_price_html() ), 80 ) : '';
		if ( '' !== $price ) {
			/* translators: %s: a price. */
			$parts[] = sprintf( __( 'Price: %s.', 'seosonar' ), $price );
		}
		$status = method_exists( $product, 'get_stock_status' ) ? (string) $product->get_stock_status() : '';
		if ( 'instock' === $status ) {
			$parts[] = __( 'In stock.', 'seosonar' );
		} elseif ( 'outofstock' === $status ) {
			$parts[] = __( 'Out of stock.', 'seosonar' );
		} elseif ( 'onbackorder' === $status ) {
			$parts[] = __( 'On backorder.', 'seosonar' );
		}
		return implode( ' ', $parts );
	}

	/**
	 * The posts of a type that go in, best first.
	 *
	 * @param string   $post_type Post type.
	 * @param int      $limit     Most kept.
	 * @param string[] $skip      Addresses left out, as same() gives them.
	 * @return array<int,array{id:int,name:string,url:string,note:string}>
	 */
	public static function posts( string $post_type, int $limit, array $skip ): array {
		$settings = self::settings();
		/** This filter is documented in includes/Sitemaps.php */
		$excluded = apply_filters( 'seosonar_sitemap_excluded_posts', array(), $post_type );
		$excluded = is_array( $excluded ) ? array_map( 'intval', $excluded ) : array();
		$pages    = is_post_type_hierarchical( $post_type );
		$out      = array();
		$offset   = 0;
		$front    = (int) get_option( 'page_on_front' );
		// Read by batches: a page left out (noindex…) does not shorten the list.
		while ( count( $out ) < $limit && $offset < 5000 ) {
			$ids = get_posts(
				array(
					'post_type'              => $post_type,
					'post_status'            => 'publish',
					'has_password'           => false,
					'numberposts'            => 100,
					'offset'                 => $offset,
					'orderby'                => $pages ? array( 'menu_order' => 'ASC', 'title' => 'ASC' ) : 'modified',
					'order'                  => $pages ? 'ASC' : 'DESC',
					'fields'                 => 'ids',
					'suppress_filters'       => false,
					'update_post_term_cache' => false,
					'no_found_rows'          => true,
				)
			);
			if ( empty( $ids ) ) {
				break;
			}
			$offset += 100;
			foreach ( $ids as $id ) {
				$id = (int) $id;
				if ( in_array( $id, $excluded, true ) || $id === $front ) {
					continue;
				}
				// Looked at exactly (1.3.3): MySQL takes a password made of spaces for no password at all, so the
				// list WordPress returns for "no password" can hold a page that has one.
				$listed = get_post( $id );
				if ( ! $listed instanceof \WP_Post || 'publish' !== $listed->post_status || '' !== (string) $listed->post_password ) {
					continue;
				}
				$link = get_permalink( $id );
				$url  = is_string( $link ) ? Resolver::public_url( $link ) : '';
				if ( '' === $url || in_array( self::same( $url ), $skip, true ) ) {
					continue;
				}
				$note = self::described( 'post', $id, $url );
				if ( null === $note ) {
					continue;
				}
				if ( 'product' === $post_type && $settings['shop'] ) {
					$note = trim( ( '' !== $note ? rtrim( self::line( $note, 220 ), '.' ) . '. ' : '' ) . self::shop_note( $id ) );
				}
				$out[] = array(
					'id'   => $id,
					'name' => (string) get_the_title( $id ),
					'url'  => $url,
					'note' => $note,
				);
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		// The database has the last word (1.3.4). The list above comes from WordPress, which answers from what
		// this process remembers when it can: in a build that starts again because another request has just
		// hidden a page, that memory still shows the page as public. So the pages kept are asked once more,
		// to the database itself, before anything of them is written.
		$open = array_flip( \SEOsonar\Visibility::public_now( array_column( $out, 'id' ) ) );
		if ( count( $open ) !== count( $out ) ) {
			$out = array_values(
				array_filter(
					$out,
					static function ( $item ) use ( $open ) {
						return isset( $open[ (int) $item['id'] ] );
					}
				)
			);
		}
		return $out;
	}

	/**
	 * The terms of a type that go in, the largest first.
	 *
	 * @param string   $type_key Type key.
	 * @param int      $limit    Most kept.
	 * @param string[] $skip     Addresses left out.
	 * @return array<int,array{id:int,name:string,url:string,note:string}>
	 */
	public static function terms( string $type_key, int $limit, array $skip ): array {
		$taxonomy = substr( $type_key, 4 );
		/** This filter is documented in includes/Sitemaps.php */
		$taxonomies = apply_filters( 'seosonar_sitemap_taxonomies', taxonomy_exists( $taxonomy ) ? array( $taxonomy ) : array(), $type_key );
		$taxonomies = is_array( $taxonomies ) ? array_values( array_filter( $taxonomies, 'taxonomy_exists' ) ) : array();
		if ( empty( $taxonomies ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => min( 5000, $limit * 3 ),
				// What is in the categories below counts too, as on the page of the category itself.
				'pad_counts' => true,
			)
		);
		$out = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$link = get_term_link( $term );
			$url  = is_string( $link ) ? Resolver::public_url( $link ) : '';
			if ( '' === $url || in_array( self::same( $url ), $skip, true ) ) {
				continue;
			}
			$note = self::described( 'term', (int) $term->term_id, $url );
			if ( null === $note ) {
				continue;
			}
			$items = self::items_in( $term );
			$count = sprintf(
				/* translators: %s: number of items. */
				_n( '%s item', '%s items', $items, 'seosonar' ),
				number_format_i18n( $items )
			);
			$out[] = array(
				'count' => $items,
				'order' => count( $out ),
				'id'    => (int) $term->term_id,
				'name'  => (string) $term->name,
				'url'   => $url,
				'note'  => trim( ( '' !== $note ? rtrim( self::line( $note, 220 ), '.' ) . '. ' : '' ) . '(' . $count . ')' ),
			);
		}
		// The fullest first, by the number that is shown (1.4.0): the database sorts by what is filed in the
		// category itself, so a category whose products are all in the categories below came last.
		usort(
			$out,
			static function ( $a, $b ) {
				return array( $b['count'], $a['order'] ) <=> array( $a['count'], $b['order'] );
			}
		);
		$out = array_slice( $out, 0, max( 0, $limit ) );
		foreach ( $out as $at => $item ) {
			unset( $out[ $at ]['count'], $out[ $at ]['order'] );
		}
		return $out;
	}

	/**
	 * How many items a category, a tag or any term holds, as its own page
	 * shows them: what is filed in the terms below it counts too.
	 *
	 * Until 1.4.0 the number depended on where the file was made. WooCommerce
	 * keeps its own count for the categories and tags of products (what a
	 * visitor can see, the categories below included) and puts it in place of
	 * the count of WordPress on the front only: the same category read
	 * "9 items" when the file was made after a page was saved, and "0 items"
	 * when it was made from a settings screen. That count is read here
	 * directly, so the number is the same wherever the file is made.
	 *
	 * @param \WP_Term $term Term, as given by get_terms() with "pad_counts".
	 */
	private static function items_in( \WP_Term $term ): int {
		$count = (int) $term->count;
		if ( in_array( $term->taxonomy, array( 'product_cat', 'product_tag' ), true ) ) {
			$own = get_term_meta( (int) $term->term_id, 'product_count_' . $term->taxonomy, true );
			if ( is_numeric( $own ) ) {
				$count = (int) $own;
			}
		}
		return max( 0, $count );
	}

	/**
	 * The pages the owner put first, with their names and descriptions
	 * when they are pages of this site.
	 *
	 * @param string[] $lines Addresses.
	 * @return array<int,array{id:int,name:string,url:string,note:string}>
	 */
	private static function main( array $lines ): array {
		$out          = array();
		$vouched      = array_flip( array_filter( array_map( array( __CLASS__, 'address' ), self::settings()['vouched'] ) ) );
		$typed_of     = array();
		$written      = array();
		self::$placed = array();
		foreach ( $lines as $line ) {
			$url = self::address( $line );
			if ( '' === $url ) {
				continue;
			}
			$typed = $url;
			$known = null;
			// The page that lives at the address now.
			$id   = self::owner_of( $url );
			$post = $id > 0 ? get_post( $id ) : null;
			if ( $post instanceof \WP_Post ) {
				if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
					// A page of this site that is not public now (1.3.5): it is left out whole, its address too.
					// Unless the separate front declares a page of its own at that very address: that one is public.
					if ( null === self::front_page( $url ) ) {
						self::$placed[ $typed ] = 'hidden';
						continue;
					}
					$post = null;
				}
			} else {
				// No page lives there now. The page the address belonged to when the list was saved (1.3.7) is
				// followed while it is public: renamed, it keeps its line, with its new address.
				$tied = max( 0, self::bound( $url ) );
				$post = $tied > 0 ? get_post( $tied ) : null;
				if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
					$post = null;
					// Nothing of this site that is public is known at the address. Until 1.3.8 the line was written all
					// the same, as the address of a page made elsewhere: a page withdrawn before its address was tied
					// to it, or one WordPress could not match, kept its line that way. Nothing is taken for granted any
					// more. The line is written only when something public is known to answer there: the separate front
					// declares the address, WordPress makes it itself (an archive, a category, an author), or the
					// person said, on the screen, address by address, that the front or another tool serves it.
					$known = self::known_at( $url );
					if ( '' === $known ) {
						if ( ! isset( $vouched[ $typed ] ) ) {
							self::$placed[ $typed ] = 'unknown';
							continue;
						}
						self::$placed[ $typed ] = 'vouched';
					}
				}
			}
			if ( ! isset( self::$placed[ $typed ] ) ) {
				self::$placed[ $typed ] = 'listed';
			}
			if ( $post instanceof \WP_Post ) {
				$link = get_permalink( $post );
				$url  = is_string( $link ) ? Resolver::public_url( $link ) : $url;
				$note = self::described( 'post', (int) $post->ID, $url );
				if ( null === $note ) {
					self::$placed[ $typed ] = 'hidden';
					continue;
				}
				$typed_of[ (int) $post->ID ] = $typed;
				$out[] = array(
					'id'   => (int) $post->ID,
					'name' => (string) get_the_title( $post ),
					'url'  => $url,
					'note' => $note,
				);
			} else {
				// What is written is the address that was checked (1.3.9): the one the front declares, the one
				// WordPress gives. Until 1.3.9 the address was written as typed: the check reads the path only, so an
				// address typed with parameters after a "?" was listed with them, on the strength of a check that had
				// never read them. The address as typed is written only when the person ticked that very address.
				$known = null === $known ? self::known_at( $url ) : $known;
				if ( '' !== $known && $known !== $typed ) {
					if ( isset( $vouched[ $typed ] ) ) {
						self::$placed[ $typed ] = 'exact';
					} else {
						self::$placed[ $typed ] = self::extra( $typed ) ? 'trimmed' : 'listed';
						$url                    = $known;
					}
				}
				if ( isset( $written[ $url ] ) ) {
					continue;
				}
				$written[ $url ] = true;
				$page  = self::front_page( $url );
				$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
				$out[] = array(
					'id'   => 0,
					'name' => null !== $page && '' !== $page['title'] ? $page['title'] : ( '' !== trim( $path, '/' ) ? trim( $path, '/' ) : $url ),
					'url'  => $url,
					'note' => null !== $page ? $page['description'] : '',
				);
			}
		}
		// The database has the last word here too (1.3.5), as for the lists by type (1.3.4): the pages of this
		// site kept above are asked once more, to the database itself, before anything of them is written.
		$ids = array_values( array_filter( array_map( 'intval', array_column( $out, 'id' ) ) ) );
		if ( array() !== $ids ) {
			$open = array_flip( \SEOsonar\Visibility::public_now( $ids ) );
			foreach ( $ids as $id ) {
				if ( ! isset( $open[ $id ] ) && isset( $typed_of[ $id ] ) ) {
					self::$placed[ $typed_of[ $id ] ] = 'hidden';
				}
			}
			$out = array_values(
				array_filter(
					$out,
					static function ( $item ) use ( $open ) {
						return 0 === (int) $item['id'] || isset( $open[ (int) $item['id'] ] );
					}
				)
			);
		}
		return $out;
	}

	/**
	 * Where each address of the main pages was put by the last main():
	 * typed address => listed, hidden, unknown or vouched.
	 *
	 * @var array<string,string>
	 */
	private static $placed = array();

	/**
	 * What becomes of each address of the main pages, for the screen:
	 * "listed", "hidden" (the page there is not public), "unknown" (no
	 * public page is known there: left out) or "vouched" (no public page is
	 * known there, and the person said the front or another tool serves it).
	 * Since 1.3.9, for an address typed with parameters where something
	 * public is known: "trimmed" (listed without them) or "exact" (the
	 * person ticked it: listed as typed).
	 * Read as a visitor, as the files are made.
	 *
	 * @return array<string,string> Address => state, in the order of the list.
	 */
	public static function main_report(): array {
		$lines = self::settings()['main'];
		self::as_visitor(
			static function () use ( $lines ) {
				return self::main( $lines );
			}
		);
		$out = array();
		foreach ( $lines as $line ) {
			$url = self::address( $line );
			if ( '' !== $url && isset( self::$placed[ $url ] ) ) {
				$out[ $url ] = self::$placed[ $url ];
			}
		}
		return $out;
	}

	/**
	 * The address of what is known to be public at an address that is no
	 * public page of this site: the page the separate front declares there,
	 * else what WordPress makes there itself. Empty when nothing is known.
	 *
	 * @param string $url Address.
	 */
	private static function known_at( string $url ): string {
		$page = self::front_page( $url );
		return null !== $page ? (string) $page['url'] : self::answers( $url );
	}

	/**
	 * Whether an address carries more than its path: parameters after a
	 * "?", or a "#" part.
	 *
	 * @param string $url Address.
	 */
	private static function extra( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && ( ( isset( $parts['query'] ) && '' !== $parts['query'] ) || ( isset( $parts['fragment'] ) && '' !== $parts['fragment'] ) );
	}

	/**
	 * The address of what WordPress itself makes at an address that is no
	 * page: the home page, the archive of a content type, a category or any
	 * term of a public taxonomy, the page of an author who has published.
	 * Empty when it makes nothing there. Compared with the address WordPress
	 * gives to each, never guessed from the shape of the path; and it is
	 * that address which is given back (1.3.9), not the one typed.
	 *
	 * @param string $url Address.
	 */
	private static function answers( string $url ): string {
		$key = self::same( $url );
		if ( '' === $key ) {
			return '';
		}
		$as = static function ( $link ) use ( $key ) {
			$link = is_string( $link ) && '' !== $link ? Resolver::public_url( $link ) : '';
			return '' !== $link && self::same( $link ) === $key ? $link : '';
		};
		$found = $as( home_url( '/' ) );
		if ( '' !== $found ) {
			return $found;
		}
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			$found = ! empty( $type->has_archive ) ? $as( get_post_type_archive_link( $type->name ) ) : '';
			if ( '' !== $found ) {
				return $found;
			}
		}
		$name = sanitize_title( basename( trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) ) );
		if ( '' === $name ) {
			return '';
		}
		foreach ( get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
			$term  = get_term_by( 'slug', $name, $taxonomy );
			$found = $term instanceof \WP_Term ? $as( get_term_link( $term ) ) : '';
			if ( '' !== $found ) {
				return $found;
			}
		}
		$user = get_user_by( 'slug', $name );
		if ( $user instanceof \WP_User && (int) count_user_posts( (int) $user->ID, 'post', true ) > 0 ) {
			return $as( get_author_posts_url( (int) $user->ID ) );
		}
		return '';
	}

	/**
	 * Remembers, for each address of the "main pages" list, the page of this
	 * site it belongs to at this moment (1.3.7).
	 *
	 * Finding the page from the address again each time the file is made
	 * fails as soon as the address no longer leads to it: the page was
	 * renamed, deleted, or its type has addresses of its own shape. The
	 * address was then taken for one that is no page of this site, and
	 * stayed in the file after the page was withdrawn. The list is saved by
	 * someone who sees every page, so that is the moment to tie each address
	 * to its page; from then on the page itself is asked whether it is public.
	 *
	 * @param array $lines Lines of the list.
	 * @return array<string,int> Address => post ID (0: no page of this site).
	 */
	public static function bind_main( array $lines ): array {
		$old = Store::get( self::MAIN_IDS, null );
		$map = array();
		foreach ( $lines as $line ) {
			$url = self::address( $line );
			if ( '' === $url ) {
				continue;
			}
			$id = self::owner_of( $url );
			if ( $id < 1 && is_array( $old ) && isset( $old[ $url ] ) && (int) $old[ $url ] > 0 ) {
				// No page answers to the address now, and one did: the tie is kept for as long as the line stays in
				// the list, or saving any setting would bring back the address of a page that was withdrawn.
				$id = (int) $old[ $url ];
			}
			$map[ $url ] = $id;
		}
		Store::set( self::MAIN_IDS, $map, false );
		return $map;
	}

	/**
	 * The page an address of the list was tied to: its ID, 0 when it was
	 * tied to no page of this site, -1 when it was never tied (a list saved
	 * before 1.3.7 is tied the first time the file is made).
	 *
	 * @param string $url Whole address.
	 */
	private static function bound( string $url ): int {
		$map = Store::get( self::MAIN_IDS, null );
		if ( ! is_array( $map ) ) {
			$map = self::bind_main( self::settings()['main'] );
		}
		return isset( $map[ $url ] ) ? max( 0, (int) $map[ $url ] ) : -1;
	}

	/**
	 * The post an address of this site belongs to, whoever is asking (1.3.6).
	 *
	 * url_to_postid() answers for the person of the request: for a visitor,
	 * a page that is private, a draft or in the bin is "not found", and so
	 * is every page when the public address is the one of a separate front.
	 * A file made in the background is made as a visitor: the address of a
	 * page that stopped being public would then be taken for an address
	 * that is not a page of this site, and listed. So the path is looked up
	 * again, in the database, whatever the status.
	 *
	 * @param string $url Whole address.
	 * @return int Post ID, 0 when the address is no post of this site.
	 */
	private static function owner_of( string $url ): int {
		global $wpdb;
		$id = (int) url_to_postid( $url );
		if ( $id > 0 ) {
			return $id;
		}
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $home && 0 === strpos( $path . '/', $home . '/' ) ) {
			$path = trim( (string) substr( $path, strlen( $home ) ), '/' );
		}
		if ( '' === $path ) {
			return 0;
		}
		$types = array_values( get_post_types( array( 'public' => true ) ) );
		if ( empty( $types ) ) {
			return 0;
		}
		// The whole path first (a page under its parents), then as the bin renames it.
		foreach ( array( $path, $path . '__trashed' ) as $try ) {
			$found = get_page_by_path( $try, OBJECT, $types );
			if ( $found instanceof \WP_Post ) {
				return (int) $found->ID;
			}
		}
		// A post whose address only ends with its name (/2026/11/name/, /blog/name/).
		$name  = sanitize_title( basename( $path ) );
		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- read uncached on purpose; $marks is a list of %s, one per post type.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_status, post_password FROM %i WHERE post_name IN ( %s, %s ) AND post_type IN ( {$marks} ) ORDER BY ID ASC LIMIT 20", array_merge( array( $wpdb->posts, $name, $name . '__trashed' ), $types ) ) );
		$first = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			// One that is not public wins: the address is left out rather than listed by mistake.
			if ( 'publish' !== $row->post_status || '' !== (string) $row->post_password ) {
				return (int) $row->ID;
			}
			$first = 0 === $first ? (int) $row->ID : $first;
		}
		return $first;
	}

	/**
	 * A typed address as a whole public address of this site, or empty.
	 *
	 * @param string $line Path or whole address.
	 */
	public static function address( string $line ): string {
		$line = trim( $line );
		if ( '' === $line || strlen( $line ) > 300 || preg_match( '/[\s<>"]/', $line ) ) {
			return '';
		}
		$origin = Settings::public_origin();
		$home   = '' !== $origin ? untrailingslashit( $origin ) : untrailingslashit( home_url() );
		if ( '/' === $line[0] && ( ! isset( $line[1] ) || '/' !== $line[1] ) ) {
			$line = $home . $line;
		}
		$url = esc_url_raw( $line, array( 'https', 'http' ) );
		if ( '' === $url ) {
			return '';
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$own  = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		if ( $host !== $own && ! in_array( $host, Resolver::own_hosts(), true ) ) {
			return '';
		}
		return Resolver::public_url( $url, true );
	}

	/**
	 * The home page, as the list starts.
	 */
	private static function home(): array {
		$url     = Resolver::public_url( home_url( '/' ) );
		$context = Context::for_front_path( '/' );
		$note    = '';
		$front   = (int) get_option( 'page_on_front' );
		if ( 'page' === get_option( 'show_on_front' ) && $front > 0 ) {
			// The page shown as home page is read only while it is public (1.3.5). Made private, a draft, or given a
			// password, nothing of it is read: its description can be made from its own text, and that text is no
			// longer for everyone. The line of the home page then says the tagline of the site, and nothing else.
			if ( in_array( $front, array_map( 'intval', \SEOsonar\Visibility::public_now( array( $front ) ) ), true ) ) {
				$described = self::described( 'post', $front, $url );
				$note      = null === $described ? '' : $described;
			}
		} else {
			$resolved = Resolver::resolve( $context );
			$note     = isset( $resolved['description']['value'] ) ? (string) $resolved['description']['value'] : '';
		}
		if ( '' === trim( $note ) ) {
			$note = (string) get_bloginfo( 'description' );
		}
		return array(
			'id'   => $front,
			'name' => __( 'Home page', 'seosonar' ),
			'url'  => $url,
			'note' => $note,
		);
	}

	/**
	 * The page of the front at an address, as its plugin declared it.
	 *
	 * @param string $url Address.
	 * @return array{url:string,title:string,description:string,lang:string,modified:string}|null
	 */
	private static function front_page( string $url ): ?array {
		$key = self::same( $url );
		foreach ( Front_Map::pages() as $page ) {
			if ( self::same( $page['url'] ) === $key ) {
				return $page;
			}
		}
		return null;
	}

	/**
	 * The pages of the front by language, the language of the home page
	 * first, then in the order the plugin gave them.
	 *
	 * @return array<string,array> Language code (or empty) => pages.
	 */
	private static function front_groups(): array {
		$groups = array();
		$first  = null;
		foreach ( Front_Map::pages() as $page ) {
			$groups[ $page['lang'] ][] = $page;
			if ( null === $first && '' === trim( (string) wp_parse_url( $page['url'], PHP_URL_PATH ), '/' ) ) {
				$first = $page['lang'];
			}
		}
		if ( null !== $first && isset( $groups[ $first ] ) ) {
			$groups = array( $first => $groups[ $first ] ) + $groups;
		}
		return $groups;
	}

	/**
	 * Types in the order a reader wants them: pages, products, other
	 * contents, then categories and the like.
	 *
	 * @param string[] $keys Type keys.
	 * @return string[]
	 */
	private static function ordered( array $keys ): array {
		$rank = static function ( $key ) {
			if ( 'post:page' === $key ) {
				return 0;
			}
			if ( 'post:product' === $key ) {
				return 1;
			}
			return 0 === strpos( $key, 'post:' ) ? 2 : 3;
		};
		$position = array_flip( $keys );
		usort(
			$keys,
			static function ( $a, $b ) use ( $rank, $position ) {
				return array( $rank( $a ), $position[ $a ] ) <=> array( $rank( $b ), $position[ $b ] );
			}
		);
		return $keys;
	}

	/*
	 * Making the files.
	 */

	/**
	 * llms.txt.
	 */
	public static function text(): string {
		return (string) self::as_visitor( array( __CLASS__, 'make_text' ) );
	}

	/**
	 * llms-full.txt (see make_full()), made as an anonymous visitor.
	 */
	public static function full(): string {
		return (string) self::as_visitor( array( __CLASS__, 'make_full' ) );
	}

	/**
	 * Runs the making of a file as an anonymous visitor on the public side
	 * of the site, whoever asked for it (1.3.6).
	 *
	 * These files are stored and served to everyone. A build is often
	 * started by someone signed in: a save of the settings, the "make it
	 * again" button, or the request that has just hidden a page. Without
	 * this, a block of a listed page that makes its own list of posts
	 * (a Query Loop) would list what that person may see (drafts, private
	 * and scheduled posts), a price would be that person's price, and so on.
	 *
	 * Two things are done for the time of the work: nobody is signed in and
	 * the request reads as a public one (Visitor), and every list of posts
	 * WordPress hands out is passed through only_public(), whatever the
	 * code that asked for it said about statuses.
	 *
	 * @param callable $work The making.
	 * @return mixed
	 */
	private static function as_visitor( callable $work ) {
		return \SEOsonar\Visitor::run(
			static function () use ( $work ) {
				return \SEOsonar\Visitor::front(
					static function () use ( $work ) {
						$outer = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
						add_filter( 'posts_results', array( __CLASS__, 'only_public' ), PHP_INT_MAX );
						try {
							return $work();
						} finally {
							remove_filter( 'posts_results', array( __CLASS__, 'only_public' ), PHP_INT_MAX );
							// The page of the request, as it was: a build made at the end of a save must not leave another one in its place.
							$GLOBALS['post'] = $outer; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back as found.
							if ( $outer instanceof \WP_Post ) {
								setup_postdata( $outer );
							}
						}
					}
				);
			}
		);
	}

	/**
	 * While a file is made: of any list of posts, only those that are
	 * public stay (published, with no password at all). Files of the media
	 * library keep the status "inherit" and stay.
	 *
	 * @param mixed $posts Posts found by a query.
	 * @return mixed
	 */
	public static function only_public( $posts ) {
		if ( ! is_array( $posts ) ) {
			return $posts;
		}
		return array_values(
			array_filter(
				$posts,
				static function ( $post ) {
					return ! $post instanceof \WP_Post || ( in_array( $post->post_status, array( 'publish', 'inherit' ), true ) && '' === (string) $post->post_password );
				}
			)
		);
	}

	/**
	 * The making of llms.txt.
	 */
	private static function make_text(): string {
		$settings = self::settings();
		$types    = self::types();
		$skip     = array_values( array_filter( array_map( array( __CLASS__, 'same' ), array_map( array( __CLASS__, 'address' ), $settings['skip'] ) ) ) );
		$summary  = '' !== $settings['summary'] ? $settings['summary'] : (string) get_bloginfo( 'description' );

		$out   = array();
		$out[] = '# ' . self::line( Settings::site_name(), 150 );
		$out[] = '';
		if ( '' !== self::line( $summary ) ) {
			$out[] = '> ' . self::line( $summary );
			$out[] = '';
		}
		$intro = self::intro();
		if ( '' !== $intro ) {
			$out[] = $intro;
			$out[] = '';
		}

		// The pages the owner chose, after the home page.
		$listed = array();
		$main   = array_merge( array( self::home() ), self::main( $settings['main'] ) );
		$out[]  = '## ' . __( 'Main pages', 'seosonar' );
		$out[]  = '';
		foreach ( $main as $item ) {
			$key = self::same( $item['url'] );
			if ( isset( $listed[ $key ] ) ) {
				continue;
			}
			$listed[ $key ] = true;
			$out[]          = self::entry( $item['name'], $item['url'], $item['note'] );
		}
		$out[] = '';

		// The pages of a separate front, as the plugin that builds them
		// declared them: one list per language.
		if ( $settings['front'] ) {
			$groups = self::front_groups();
			$many   = count( $groups ) > 1;
			foreach ( $groups as $lang => $pages ) {
				$lines = array();
				foreach ( $pages as $page ) {
					$key = self::same( $page['url'] );
					if ( isset( $listed[ $key ] ) || in_array( $key, $skip, true ) ) {
						continue;
					}
					if ( count( $lines ) >= $settings['limit'] ) {
						break;
					}
					$listed[ $key ] = true;
					$path           = trim( (string) wp_parse_url( $page['url'], PHP_URL_PATH ), '/' );
					$lines[]        = self::entry( '' !== $page['title'] ? $page['title'] : $path, $page['url'], $page['description'] );
				}
				if ( empty( $lines ) ) {
					continue;
				}
				/* translators: %s: language code, such as "EN". */
				$out[] = '## ' . ( $many && '' !== $lang ? sprintf( __( 'Pages (%s)', 'seosonar' ), strtoupper( $lang ) ) : __( 'Pages', 'seosonar' ) );
				$out[] = '';
				$out   = array_merge( $out, $lines );
				$out[] = '';
			}
		}

		$optional = array();
		foreach ( self::ordered( $settings['types'] ) as $type_key ) {
			if ( ! isset( $types[ $type_key ] ) || ! Sitemaps::type_indexable( $type_key ) ) {
				continue;
			}
			// What is already listed does not count against the limit.
			$also  = array_merge( $skip, array_keys( $listed ) );
			$items = 0 === strpos( $type_key, 'post:' )
				? self::posts( substr( $type_key, 5 ), $settings['limit'], $also )
				: self::terms( $type_key, $settings['limit'], $also );
			$lines = array();
			foreach ( $items as $item ) {
				$key = self::same( $item['url'] );
				if ( isset( $listed[ $key ] ) ) {
					continue;
				}
				$listed[ $key ] = true;
				$lines[]        = self::entry( $item['name'], $item['url'], $item['note'] );
			}
			if ( empty( $lines ) ) {
				continue;
			}
			if ( in_array( $type_key, self::SECONDARY, true ) ) {
				$optional = array_merge( $optional, $lines );
				continue;
			}
			$out[] = '## ' . self::line( $types[ $type_key ], 80 );
			$out[] = '';
			$out   = array_merge( $out, $lines );
			$out[] = '';
		}

		// What an assistant short of room may skip: the full text, the
		// sitemap with every address, and the secondary lists.
		$extra = array();
		if ( $settings['full'] ) {
			$extra[] = self::entry( 'llms-full.txt', self::url( 'llms-full.txt' ), __( 'the text of the main pages, in one file.', 'seosonar' ) );
		}
		if ( Sitemaps::active() ) {
			$extra[] = self::entry( __( 'XML sitemap', 'seosonar' ), Resolver::public_url( Sitemaps::index_url() ), __( 'every public address of the site.', 'seosonar' ) );
		}
		$optional = array_merge( $extra, $optional );
		if ( ! empty( $optional ) ) {
			$out[] = '## Optional';
			$out[] = '';
			$out   = array_merge( $out, $optional );
			$out[] = '';
		}

		/**
		 * Filters the text of llms.txt, as it is stored and served.
		 *
		 * @param string $text Markdown.
		 */
		$text = apply_filters( 'seosonar_llms_txt', rtrim( implode( "\n", $out ) ) . "\n" );
		return is_string( $text ) ? $text : '';
	}

	/**
	 * HTML of a page as plain Markdown: headings, paragraphs, lists,
	 * links and emphasis kept; scripts, styles, forms and media dropped.
	 *
	 * @param string $html HTML.
	 */
	public static function markdown( string $html ): string {
		// The patterns below read to the end of the text for each tag left open: the text is cut before they run (1.3.6), far above what MAX_PAGE keeps.
		if ( strlen( $html ) > self::MAX_HTML ) {
			$html = (string) mb_strcut( $html, 0, self::MAX_HTML );
		}
		$html = (string) preg_replace( '#<(script|style|noscript|iframe|form|svg|template|button|select|textarea)\b[^>]*>.*?</\1>#is', ' ', $html );
		$html = (string) preg_replace( '#<!--.*?-->#s', ' ', $html );
		$html = (string) preg_replace_callback(
			'#<h([1-6])\b[^>]*>(.*?)</h\1>#is',
			static function ( $m ) {
				$level = max( 3, min( 6, (int) $m[1] + 1 ) );
				return "\n\n" . str_repeat( '#', $level ) . ' ' . self::line( (string) $m[2], 200 ) . "\n\n";
			},
			$html
		);
		$html = (string) preg_replace_callback(
			'#<a\b[^>]*\bhref=(["\'])(https?://[^"\']+)\1[^>]*>(.*?)</a>#is',
			static function ( $m ) {
				$name = self::line( (string) $m[3], 150 );
				return '' !== $name ? self::link( $name, html_entity_decode( (string) $m[2], ENT_QUOTES, 'UTF-8' ) ) : '';
			},
			$html
		);
		$html = (string) preg_replace( '#<li\b[^>]*>#i', "\n- ", $html );
		$html = (string) preg_replace( '#<(strong|b)\b[^>]*>(.*?)</\1>#is', '**$2**', $html );
		$html = (string) preg_replace( '#<br\s*/?>#i', "\n", $html );
		$html = (string) preg_replace( '#</(p|div|section|article|ul|ol|table|tr|blockquote|figure|h[1-6])>#i', "\n\n", $html );
		$html = (string) preg_replace( '#</t[dh]>#i', ' | ', $html );
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
		$text = (string) preg_replace( '/[ \t\x{00A0}]+/u', ' ', $text );
		$text = (string) preg_replace( "/ *\n */", "\n", $text );
		$text = trim( (string) preg_replace( "/\n{3,}/", "\n\n", $text ) );
		if ( mb_strlen( $text ) > self::MAX_PAGE ) {
			$text = rtrim( mb_substr( $text, 0, self::MAX_PAGE ) ) . '…';
		}
		return $text;
	}

	/**
	 * llms-full.txt: the summary, then the text of each main page.
	 */
	private static function make_full(): string {
		$settings = self::settings();
		if ( ! $settings['full'] ) {
			return '';
		}
		$skip    = array_values( array_filter( array_map( array( __CLASS__, 'same' ), array_map( array( __CLASS__, 'address' ), $settings['skip'] ) ) ) );
		$summary = '' !== $settings['summary'] ? $settings['summary'] : (string) get_bloginfo( 'description' );
		$out     = '# ' . self::line( Settings::site_name(), 150 ) . "\n\n" . ( '' !== self::line( $summary ) ? '> ' . self::line( $summary ) . "\n\n" : '' );
		$left    = $settings['full_limit'];
		$seen    = array();
		foreach ( $settings['full_types'] as $type_key ) {
			if ( $left < 1 || ! Sitemaps::type_indexable( $type_key ) ) {
				continue;
			}
			foreach ( self::posts( substr( $type_key, 5 ), $left, $skip ) as $item ) {
				if ( isset( $seen[ $item['id'] ] ) ) {
					continue;
				}
				$seen[ $item['id'] ] = true;
				$post                = get_post( $item['id'] );
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}
				// The text as written, its blocks made: no filter of the
				// theme or of other plugins runs on it.
				// A block that reads "the current page" (a table of contents) must read this one, not the page the request is about (1.3.6).
				$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- put back in as_visitor().
				setup_postdata( $post );
				$body  = self::markdown( do_blocks( strip_shortcodes( \SEOsonar\Content::html( $post ) ) ) );
				$note  = self::line( $item['note'] );
				// A description that only repeats the start of the text is left out.
				$note  = '' !== $note && 0 !== strpos( $body, rtrim( $note, '…' ) ) ? '> ' . $note . "\n\n" : '';
				$piece = '## ' . self::line( $item['name'], 200 ) . "\n\n" . $item['url'] . "\n\n" . $note . ( '' !== $body ? $body . "\n\n" : '' );
				if ( strlen( $out ) + strlen( $piece ) > self::MAX_BYTES ) {
					$left = 0;
					break;
				}
				$out .= $piece;
				--$left;
				if ( $left < 1 ) {
					break;
				}
			}
		}
		/**
		 * Filters the text of llms-full.txt, as it is stored and served.
		 *
		 * @param string $text Markdown.
		 */
		$out = apply_filters( 'seosonar_llms_full_txt', rtrim( $out ) . "\n" );
		return is_string( $out ) ? $out : '';
	}

	/**
	 * Makes both files now and keeps them.
	 *
	 * The texts are written under a short turn, after a look at the number
	 * Visibility raises when a page is hidden (1.3.2): a text made from what
	 * was read before a page was hidden is never kept; it is made again.
	 *
	 * @return array{at:int,lines:int,bytes:int,full_bytes:int,seconds:float} With "stale" set when nothing was written because pages kept changing.
	 */
	public static function rebuild(): array {
		$started = microtime( true );
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			// Each try reads the site again, not what this process remembers of it (1.3.4).
			\SEOsonar\Visibility::forget();
			$epoch      = \SEOsonar\Visibility::epoch();
			self::$used = array();
			$text       = self::text();
			$full       = self::full();
			$ids        = array_map( 'intval', array_keys( self::$used ) );
			$turn  = Store::acquire( self::WRITING, 5000, 60 );
			if ( '' === $turn ) {
				continue;
			}
			try {
				if ( \SEOsonar\Visibility::epoch() !== $epoch ) {
					continue;
				}
				Store::set( self::TEXT, $text, false );
				Store::set( self::IDS, $ids, false );
				if ( '' !== $full ) {
					Store::set( self::FULL, $full, false );
				} else {
					Store::delete( self::FULL );
				}
				$state = array(
					'at'         => time(),
					'lines'      => substr_count( $text, "\n- " ) + ( 0 === strpos( $text, '- ' ) ? 1 : 0 ),
					'bytes'      => strlen( $text ),
					'full_bytes' => strlen( $full ),
					'seconds'    => round( microtime( true ) - $started, 2 ),
				);
				Store::set( self::STATE, $state, false );
				/**
				 * Fires when the text of llms.txt changed: made again, or emptied.
				 */
				do_action( 'seosonar_llms_changed' );
			} finally {
				Store::let_go( self::WRITING, $turn );
			}
			do_action( 'seosonar_front_files_changed' );
			return $state;
		}
		// Pages were hidden again and again meanwhile: nothing was written from a list that may be out of date.
		self::soon();
		$state = self::state();
		$state = null === $state ? array(
			'at'         => 0,
			'lines'      => 0,
			'bytes'      => 0,
			'full_bytes' => 0,
			'seconds'    => 0.0,
		) : $state;
		return $state + array( 'stale' => true );
	}

	/**
	 * The last build.
	 *
	 * @return array{at:int,lines:int,bytes:int,full_bytes:int,seconds:float}|null
	 */
	public static function state(): ?array {
		$state = Store::get( self::STATE, null );
		if ( ! is_array( $state ) || ! isset( $state['at'] ) ) {
			return null;
		}
		return array(
			'at'         => (int) $state['at'],
			'lines'      => (int) ( $state['lines'] ?? 0 ),
			'bytes'      => (int) ( $state['bytes'] ?? 0 ),
			'full_bytes' => (int) ( $state['full_bytes'] ?? 0 ),
			'seconds'    => (float) ( $state['seconds'] ?? 0 ),
		);
	}

	/**
	 * A stored file, made first when it never was.
	 *
	 * @param string $name llms.txt or llms-full.txt.
	 */
	public static function stored( string $name ): string {
		if ( null === self::state() ) {
			self::rebuild();
		}
		$text = Store::get( 'llms-full.txt' === $name ? self::FULL : self::TEXT, '' );
		return is_string( $text ) ? $text : '';
	}

	/**
	 * Something changed: the files are made again a few minutes later,
	 * once for all the changes of those minutes.
	 */
	public static function soon(): void {
		if ( ! self::settings()['enabled'] || ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::EVENT ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::EVENT );
		}
	}

	/**
	 * A post changed: only one that can be listed, or was.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post.
	 */
	public static function on_post( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || 'auto-draft' === $post->post_status || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		self::soon();
	}

	/**
	 * A page has just stopped being public: when the file names it (its
	 * address stands in it), the file, which carries its name and its
	 * description (and, in its long version, its text), is written again at
	 * the end of this request rather than in a few minutes. If it cannot be
	 * written again then, it is emptied: no file is better than one that
	 * still names the page (1.3.2).
	 *
	 * @param mixed $post Page; null when a setting hid many pages at once.
	 */
	public static function hidden( $post = null ): void {
		if ( ! self::settings()['enabled'] || self::$planned ) {
			return;
		}
		// Until 1.3.7 the files were made again at once only when they were known to hold the page: by its ID, or by
		// its address found in their text. Neither says it all. A page whose blocks show another post (its excerpt in a
		// Query Loop, with no link) carries the text of that post, and neither its ID nor its address. So nothing is
		// guessed any more: whenever a page leaves the public side, the files are made again at the end of that request.
		self::$planned = true;
		add_action( 'shutdown', array( __CLASS__, 'rebuild_hidden' ), 5, 0 );
	}

	/**
	 * Whether rebuild_hidden() is planned for the end of this request.
	 *
	 * @var bool
	 */
	private static $planned = false;

	/**
	 * End of a request that hid pages the file names.
	 */
	public static function rebuild_hidden(): void {
		self::$planned = false;
		if ( ! self::settings()['enabled'] ) {
			return;
		}
		$state = self::rebuild();
		if ( ! empty( $state['stale'] ) ) {
			$turn = Store::acquire( self::WRITING, 5000, 60 );
			Store::set( self::TEXT, '', false );
			Store::delete( self::FULL );
			Store::delete( self::IDS );
			/** This action is documented just above, in rebuild(). */
			do_action( 'seosonar_llms_changed' );
			Store::let_go( self::WRITING, $turn );
			do_action( 'seosonar_front_files_changed' );
		}
	}

	/**
	 * Background event: makes the files.
	 */
	public static function cron_build(): void {
		if ( self::settings()['enabled'] ) {
			self::rebuild();
		}
	}

	/**
	 * Clears the event.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::EVENT );
	}

	/*
	 * Serving.
	 */

	/**
	 * Path of WordPress's home on its host, with its last slash.
	 */
	private static function base(): string {
		$path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$path = '' !== $path ? $path : '/';
		return '/' === substr( $path, -1 ) ? $path : $path . '/';
	}

	/**
	 * Public address of a file.
	 *
	 * @param string $name llms.txt or llms-full.txt.
	 */
	public static function url( string $name ): string {
		$origin = Settings::public_origin();
		return '' !== $origin ? untrailingslashit( $origin ) . '/' . $name : home_url( '/' . $name );
	}

	/**
	 * Hands out a file when it is asked for.
	 */
	public static function serve(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		// The cheap test first: every other request stops here.
		if ( '' === $uri || false === strpos( $uri, 'llms' ) || strlen( $uri ) > 300 ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		$path   = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$name   = '';
		foreach ( array( 'llms.txt', 'llms-full.txt' ) as $file ) {
			if ( self::base() . $file === $path ) {
				$name = $file;
			}
		}
		if ( '' === $name || ! in_array( $method, array( 'GET', 'HEAD' ), true ) || '' !== self::blocked() ) {
			return;
		}
		if ( 'llms-full.txt' === $name && ! self::settings()['full'] ) {
			return;
		}
		$text = self::stored( $name );
		if ( '' === $text || headers_sent() ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex', true );
		header( 'Cache-Control: public, max-age=300' );
		if ( 'HEAD' !== $method ) {
			\SEOsonar\Output::file( $text );
		}
		exit;
	}

	/**
	 * For a separate front: the files it serves, through the route it
	 * already reads for robots.txt and the others.
	 *
	 * @param mixed $files Files.
	 * @return mixed
	 */
	public static function front_files( $files ) {
		if ( ! is_array( $files ) || '' !== self::blocked() ) {
			return $files;
		}
		$files[] = array(
			'name'    => 'llms',
			'paths'   => array( '/llms.txt' ),
			'content' => self::stored( 'llms.txt' ),
		);
		if ( self::settings()['full'] ) {
			$files[] = array(
				'name'    => 'llms_full',
				'paths'   => array( '/llms-full.txt' ),
				'content' => self::stored( 'llms-full.txt' ),
			);
		}
		return $files;
	}
}
