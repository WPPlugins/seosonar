<?php
/**
 * The videos of the site: a sitemap of their own, and their structured data.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds the videos shown in the published pages (YouTube, Vimeo, and the
 * files of the site itself), lists them in a video sitemap, and describes
 * them to search engines on their page (VideoObject).
 *
 * A search engine only lists a video that has a title, a description and a
 * thumbnail. The title and the description are those of the page. The
 * thumbnail of a YouTube video has a fixed address; that of a file is its
 * poster image, or the main image of the page; that of a Vimeo video is
 * asked to Vimeo once, in the background, and kept (it can be switched off:
 * the main image of the page is then used). A video without a thumbnail is
 * left out rather than announced half described.
 */
final class Video_Sitemap {

	/**
	 * What Vimeo answered, kept in the plugin's own table.
	 */
	const CACHE = 'seosonar_video_vimeo';

	/**
	 * Most videos listed for one page, most Vimeo videos asked about in one
	 * build, most answers kept, and how long an answer is trusted.
	 */
	const PER_PAGE = 10;
	const LOOKUPS  = 20;
	const KEPT     = 1000;
	const LIFE     = 30 * DAY_IN_SECONDS;
	const RETRY    = 7 * DAY_IN_SECONDS;

	/**
	 * Vimeo videos asked about during this request.
	 *
	 * @var int
	 */
	private static $asked = 0;

	/**
	 * While true, Vimeo is not asked: a rebuild made within the save of a page must not wait for it.
	 *
	 * @var bool
	 */
	private static $quiet = false;

	/**
	 * Makes the next builds ask Vimeo nothing, or lets them ask again.
	 *
	 * @param bool $quiet Whether to keep quiet.
	 */
	public static function quiet( bool $quiet ): void {
		self::$quiet = $quiet;
	}

	/**
	 * Registers the hook that describes the videos of a page.
	 */
	public static function init(): void {
		add_filter( 'seosonar_containers', array( __CLASS__, 'containers' ), 32, 3 );
	}

	/**
	 * Whether videos are listed and described.
	 */
	public static function on(): bool {
		return Sitemaps::active() && Sitemaps::special_on( Sitemaps::VIDEO );
	}

	/**
	 * Whether a text may hold a video at all. Cheap, before any pattern.
	 *
	 * @param string $content Content of a page.
	 */
	private static function may_hold( string $content ): bool {
		return false !== stripos( $content, 'youtu' ) || false !== stripos( $content, 'vimeo.com' ) || false !== stripos( $content, '<video' ) || false !== stripos( $content, '[video' );
	}

	/**
	 * An address of the site or of the web, absolute, or an empty string.
	 *
	 * @param string $url Address as written in the page.
	 */
	private static function address( string $url ): string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ) );
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( 0 === strpos( $url, '/' ) ) {
			$url = home_url( $url );
		}
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		return 1 === preg_match( '#^https?://[^/\s]+/#i', $url ) ? $url : '';
	}

	/**
	 * The videos a content shows, in the order they appear.
	 *
	 * @param string $content Content of a page, as stored.
	 * @return array<int,array{provider:string,id:string,src:string,poster:string}>
	 */
	public static function find( string $content ): array {
		if ( ! self::may_hold( $content ) ) {
			return array();
		}
		$found = array();

		if ( preg_match_all( '#(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:[^"\'\s<>\]]*?&(?:amp;)?)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])#i', $content, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $hit ) {
				$found[] = array( (int) $hit[1], 'youtube', (string) $hit[0], '', '' );
			}
		}
		if ( preg_match_all( '#(?:player\.)?vimeo\.com/(?:video/)?([0-9]{6,12})(?![0-9])#i', $content, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $hit ) {
				$found[] = array( (int) $hit[1], 'vimeo', (string) $hit[0], '', '' );
			}
		}
		// A file of the site: the <video> tag (the Video block writes one)…
		if ( preg_match_all( '#<video\b([^>]*)>(.*?)</video>#is', $content, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $index => $hit ) {
				$attrs = (string) $hit[0];
				$src   = 1 === preg_match( '#\bsrc\s*=\s*["\']([^"\']+)["\']#i', $attrs, $a ) ? $a[1] : '';
				if ( '' === $src && 1 === preg_match( '#<source\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']#i', (string) $m[2][ $index ][0], $a ) ) {
					$src = $a[1];
				}
				$poster  = 1 === preg_match( '#\bposter\s*=\s*["\']([^"\']+)["\']#i', $attrs, $a ) ? $a[1] : '';
				$found[] = array( (int) $hit[1], 'file', '', $src, $poster );
			}
		}
		// …and the [video] shortcode of the classic editor.
		if ( preg_match_all( '#\[video\b([^\]]*)\]#i', $content, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $hit ) {
				$atts = shortcode_parse_atts( (string) $hit[0] );
				$atts = is_array( $atts ) ? $atts : array();
				$src  = '';
				foreach ( array( 'src', 'mp4', 'm4v', 'webm', 'ogv' ) as $key ) {
					if ( isset( $atts[ $key ] ) && is_string( $atts[ $key ] ) && '' !== $atts[ $key ] ) {
						$src = $atts[ $key ];
						break;
					}
				}
				$found[] = array( (int) $hit[1], 'file', '', $src, isset( $atts['poster'] ) && is_string( $atts['poster'] ) ? $atts['poster'] : '' );
			}
		}

		usort(
			$found,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);

		$out  = array();
		$seen = array();
		foreach ( $found as $video ) {
			$src = 'file' === $video[1] ? self::address( $video[3] ) : '';
			$key = $video[1] . ':' . ( 'file' === $video[1] ? $src : $video[2] );
			if ( isset( $seen[ $key ] ) || ( 'file' === $video[1] && '' === $src ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'provider' => $video[1],
				'id'       => $video[2],
				'src'      => $src,
				'poster'   => 'file' === $video[1] ? self::address( $video[4] ) : '',
			);
			if ( count( $out ) >= self::PER_PAGE ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * What is known of a Vimeo video: its thumbnail and its title.
	 *
	 * @param string $id  Video ID.
	 * @param bool   $ask Whether Vimeo may be asked when nothing is kept.
	 * @return array{thumb:string,title:string}
	 */
	private static function vimeo( string $id, bool $ask ): array {
		$none = array(
			'thumb' => '',
			'title' => '',
		);
		$kept = Store::get( self::CACHE, array() );
		$kept = is_array( $kept ) ? $kept : array();
		if ( isset( $kept[ $id ] ) && is_array( $kept[ $id ] ) ) {
			$known = $kept[ $id ];
			$thumb = isset( $known['thumb'] ) && is_string( $known['thumb'] ) ? $known['thumb'] : '';
			$age   = time() - ( isset( $known['at'] ) ? (int) $known['at'] : 0 );
			if ( $age < ( '' === $thumb ? self::RETRY : self::LIFE ) || ! $ask ) {
				return array(
					'thumb' => $thumb,
					'title' => isset( $known['title'] ) && is_string( $known['title'] ) ? $known['title'] : '',
				);
			}
		}
		if ( ! $ask || self::$quiet || self::$asked >= self::LOOKUPS || empty( Settings::all()['sitemaps']['video_remote'] ) || ! function_exists( '_wp_oembed_get_object' ) ) {
			return $none;
		}
		++self::$asked;

		// The same question WordPress asks Vimeo when a video is embedded in a page.
		$data  = _wp_oembed_get_object()->get_data( 'https://vimeo.com/' . $id, array( 'discover' => false ) );
		$thumb = is_object( $data ) && isset( $data->thumbnail_url ) && is_string( $data->thumbnail_url ) ? esc_url_raw( $data->thumbnail_url, array( 'https' ) ) : '';
		$title = is_object( $data ) && isset( $data->title ) && is_scalar( $data->title ) ? Settings::clean_text( Tokens::plain( (string) $data->title ), 100 ) : '';

		$kept[ $id ] = array(
			'thumb' => $thumb,
			'title' => $title,
			'at'    => time(),
		);
		if ( count( $kept ) > self::KEPT ) {
			$kept = array_slice( $kept, -self::KEPT, null, true );
		}
		Store::set( self::CACHE, $kept, false );
		return array(
			'thumb' => $thumb,
			'title' => $title,
		);
	}

	/**
	 * The description of the videos of a page: its meta description, or the
	 * start of its text.
	 *
	 * @param \WP_Post $post Page.
	 */
	private static function description( \WP_Post $post ): string {
		$stored = Meta_Store::get( 'post', (int) $post->ID );
		$text   = isset( $stored['description'] ) && is_string( $stored['description'] ) && false === strpos( $stored['description'], '%' ) ? $stored['description'] : '';
		if ( '' === trim( $text ) ) {
			$text = (string) $post->post_excerpt;
		}
		if ( '' === trim( $text ) ) {
			// The address of the video itself, written alone on its line, says nothing of the video.
			$text = (string) preg_replace( '#https?://\S+#i', ' ', strip_shortcodes( Content::html( $post ) ) );
			$text = wp_trim_words( wp_strip_all_tags( $text, true ), 45, '…' );
		}
		$text = Settings::clean_text( Tokens::plain( $text ), 2000 );
		return '' !== $text ? $text : Settings::clean_text( Tokens::plain( (string) $post->post_title ), 2000 );
	}

	/**
	 * The videos of a page, each with what a search engine asks for.
	 *
	 * @param \WP_Post $post Page.
	 * @param bool     $ask  Whether Vimeo may be asked for a thumbnail (background builds only).
	 * @return array<int,array{title:string,description:string,thumb:string,player:string,content:string,date:string}>
	 */
	public static function of_post( \WP_Post $post, bool $ask = false ): array {
		$videos = self::find( Content::html( $post ) );
		if ( empty( $videos ) ) {
			return array();
		}
		$name = Settings::clean_text( Tokens::plain( (string) $post->post_title ), 90 );
		if ( '' === $name ) {
			return array();
		}
		$description = self::description( $post );
		$image       = '';
		$thumb_id    = (int) get_post_thumbnail_id( $post );
		if ( $thumb_id > 0 ) {
			$url   = wp_get_attachment_image_url( $thumb_id, 'full' );
			$image = is_string( $url ) ? esc_url_raw( $url, array( 'http', 'https' ) ) : '';
		}
		$date = self::date( $post );

		$out = array();
		foreach ( $videos as $video ) {
			$title   = $name;
			$player  = '';
			$content = '';
			if ( 'youtube' === $video['provider'] ) {
				$thumb  = 'https://i.ytimg.com/vi/' . $video['id'] . '/hqdefault.jpg';
				$player = 'https://www.youtube.com/embed/' . $video['id'];
			} elseif ( 'vimeo' === $video['provider'] ) {
				$known  = self::vimeo( $video['id'], $ask );
				$thumb  = '' !== $known['thumb'] ? $known['thumb'] : $image;
				$title  = '' !== $known['title'] ? $known['title'] : $name;
				$player = 'https://player.vimeo.com/video/' . $video['id'];
			} else {
				$thumb   = '' !== $video['poster'] ? $video['poster'] : $image;
				$content = $video['src'];
			}
			if ( '' === $thumb ) {
				continue;
			}
			// Two videos of one page carry the name of the page: the second says it is the second.
			$number = count( $out ) + 1;
			if ( $number > 1 && $title === $name ) {
				$title = $name . ' (' . $number . ')';
			}
			$out[] = array(
				'title'       => $title,
				'description' => $description,
				'thumb'       => $thumb,
				'player'      => $player,
				'content'     => $content,
				'date'        => $date,
			);
		}
		return $out;
	}

	/**
	 * The day a page was published, with its time zone (ISO 8601).
	 *
	 * @param \WP_Post $post Page.
	 */
	private static function date( \WP_Post $post ): string {
		$gmt = (string) $post->post_date_gmt;
		if ( '' === $gmt || '0000-00-00 00:00:00' === $gmt ) {
			return '';
		}
		$time = strtotime( $gmt . ' UTC' );
		return false === $time ? '' : gmdate( 'Y-m-d\TH:i:s+00:00', $time );
	}

	/**
	 * Pages named by the files documents() last made.
	 *
	 * @var int[]
	 */
	private static $listed = array();

	/**
	 * The pages the files documents() last made name: kept beside the files,
	 * so that a page that stops being public is known to be in them (1.3.2).
	 *
	 * @return int[]
	 */
	public static function listed_ids(): array {
		return self::$listed;
	}

	/**
	 * The files of the video sitemap.
	 *
	 * @param int $size Pages per file.
	 * @return array<int,array{xml:string,lastmod:string,urls:int}>
	 */
	public static function documents( int $size ): array {
		global $wpdb;
		$entries      = array();
		self::$listed = array();

		foreach ( array_keys( Sitemaps::types() ) as $key ) {
			if ( 0 !== strpos( $key, 'post:' ) ) {
				continue;
			}
			$post_type = substr( $key, 5 );
			$listed    = Sitemaps::listed( $post_type );
			if ( empty( $listed ) ) {
				continue;
			}
			// The database sorts out the pages that may hold a video: the others are never read.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one column of one type, read during a background build.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM %i WHERE post_type = %s AND post_status = 'publish' AND LENGTH(post_password) = 0 AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID ASC",
					$wpdb->posts,
					$post_type,
					'%youtu%',
					'%vimeo.com%',
					'%<video%',
					'%[video%'
				)
			);
			foreach ( array_map( 'intval', is_array( $ids ) ? $ids : array() ) as $id ) {
				if ( ! isset( $listed[ $id ] ) ) {
					continue;
				}
				$post = get_post( $id );
				// The page is looked at itself, exactly, before anything of it is written (1.3.3): never on the word of the query alone.
				if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
					continue;
				}
				$videos = self::of_post( $post, true );
				$loc    = get_permalink( $post );
				if ( empty( $videos ) || ! is_string( $loc ) || '' === $loc ) {
					continue;
				}
				self::$listed[] = $id;
				$entries[]      = array(
					'loc'     => Resolver::public_url( $loc ),
					'lastmod' => Sitemaps::w3c( (string) $listed[ $id ] ),
					'videos'  => $videos,
				);
			}
		}

		// The database has the last word (1.3.4), asked once more now that the videos were looked up (which takes
		// a while when Vimeo is asked): a page hidden meanwhile is not written.
		$open = array_flip( Visibility::public_now( self::$listed ) );
		if ( count( $open ) !== count( self::$listed ) ) {
			foreach ( self::$listed as $i => $id ) {
				if ( ! isset( $open[ $id ] ) ) {
					unset( self::$listed[ $i ], $entries[ $i ] );
				}
			}
			self::$listed = array_values( self::$listed );
			$entries      = array_values( $entries );
		}

		$docs = array();
		foreach ( array_chunk( $entries, max( 1, min( 1000, $size ) ) ) as $chunk ) {
			$xml    = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
			$xml   .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">' . "\n";
			$latest = '';
			foreach ( $chunk as $entry ) {
				$xml .= "\t<url>\n\t\t<loc>" . Sitemaps::x( (string) $entry['loc'] ) . "</loc>\n";
				if ( '' !== $entry['lastmod'] ) {
					$xml   .= "\t\t<lastmod>" . Sitemaps::x( $entry['lastmod'] ) . "</lastmod>\n";
					$latest = $entry['lastmod'] > $latest ? $entry['lastmod'] : $latest;
				}
				foreach ( $entry['videos'] as $video ) {
					$xml .= "\t\t<video:video>\n";
					$xml .= "\t\t\t<video:thumbnail_loc>" . Sitemaps::x( $video['thumb'] ) . "</video:thumbnail_loc>\n";
					$xml .= "\t\t\t<video:title>" . Sitemaps::x( $video['title'] ) . "</video:title>\n";
					$xml .= "\t\t\t<video:description>" . Sitemaps::x( $video['description'] ) . "</video:description>\n";
					if ( '' !== $video['content'] ) {
						$xml .= "\t\t\t<video:content_loc>" . Sitemaps::x( $video['content'] ) . "</video:content_loc>\n";
					} else {
						$xml .= "\t\t\t<video:player_loc>" . Sitemaps::x( $video['player'] ) . "</video:player_loc>\n";
					}
					if ( '' !== $video['date'] ) {
						$xml .= "\t\t\t<video:publication_date>" . Sitemaps::x( $video['date'] ) . "</video:publication_date>\n";
					}
					$xml .= "\t\t</video:video>\n";
				}
				$xml .= "\t</url>\n";
			}
			$docs[] = array(
				'xml'     => $xml . '</urlset>' . "\n",
				'lastmod' => $latest,
				'urls'    => count( $chunk ),
			);
		}
		return $docs;
	}

	/**
	 * Describes the videos of a page to search engines, unless the page
	 * already describes a video of its own (a Video schema set by hand).
	 *
	 * @param mixed $containers Containers of the page.
	 * @param mixed $context    The page.
	 * @param mixed $resolved   Resolved values.
	 * @return mixed
	 */
	public static function containers( $containers, $context, $resolved = array() ) {
		if ( ! is_array( $containers ) || ! $context instanceof Context || 'singular' !== $context->kind || ! $context->object instanceof \WP_Post || ! self::on() ) {
			return $containers;
		}
		$post = $context->object;
		if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password || (int) $context->paged > 1 || ! self::may_hold( Content::html( $post ) ) ) {
			return $containers;
		}
		// A page kept out of search engines describes nothing to them.
		if ( isset( $resolved['robots']['value']['index'] ) && false === $resolved['robots']['value']['index'] ) {
			return $containers;
		}
		$nodes = isset( $containers['jsonld'] ) && is_array( $containers['jsonld'] ) ? $containers['jsonld'] : array();
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) && isset( $node['@type'] ) && 'VideoObject' === $node['@type'] ) {
				return $containers;
			}
		}
		$url = isset( $resolved['canonical']['value'] ) && is_string( $resolved['canonical']['value'] ) && '' !== $resolved['canonical']['value'] ? $resolved['canonical']['value'] : (string) Resolver::public_url( (string) get_permalink( $post ) );
		foreach ( self::of_post( $post, false ) as $index => $video ) {
			if ( '' === $video['date'] ) {
				continue;
			}
			$node = array(
				'@context'     => 'https://schema.org',
				'@type'        => 'VideoObject',
				'@id'          => $url . '#video-' . ( $index + 1 ),
				'name'         => $video['title'],
				'description'  => $video['description'],
				'thumbnailUrl' => $video['thumb'],
				'uploadDate'   => $video['date'],
			);
			if ( '' !== $video['content'] ) {
				$node['contentUrl'] = $video['content'];
			} else {
				$node['embedUrl'] = $video['player'];
			}
			$nodes[] = $node;
		}
		if ( ! empty( $nodes ) ) {
			$containers['jsonld'] = $nodes;
		}
		return $containers;
	}
}
