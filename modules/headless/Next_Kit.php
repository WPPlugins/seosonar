<?php
/**
 * The Next kit: the front's half of the work, handed over from the plugin.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Headless;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress cannot print tags into a page it does not draw: a Next.js
 * front needs a few files of its own to ask SEOsonar and do its half.
 * They come with the plugin, in modules/headless/next-kit, so the kit a
 * site owner downloads is always the one made for this version.
 *
 * Nothing of the kit runs in WordPress. It is read from the plugin's own
 * folder, by a fixed list of names, packed into a zip and sent to the
 * person who asked. It holds no setting and no secret of the site.
 */
final class Next_Kit {

	const VERSION  = '1.2.0';
	const DOWNLOAD = 'seosonar_next_kit';
	const GUIDE    = 'SEOSONAR-NEXT-KIT.md';

	/**
	 * The files of the kit, as they sit in a Next project. A fixed list:
	 * nothing else of the server can ever be packed.
	 */
	const FILES = array(
		'lib/seosonar.ts',
		'lib/seosonar-proxy.ts',
		'lib/seosonar-not-found.ts',
		'lib/seosonar-filter-pages.ts',
		'app/api/seosonar-revalidate/route.ts',
		'app/api/seosonar-file/route.ts',
		'proxy.example.ts',
		self::GUIDE,
	);

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'admin_post_' . self::DOWNLOAD, array( __CLASS__, 'download' ) );
	}

	/**
	 * Folder of the kit in the plugin.
	 */
	public static function dir(): string {
		return __DIR__ . '/next-kit/';
	}

	/**
	 * Name of the file handed over.
	 */
	public static function filename(): string {
		return 'seosonar-next-kit-' . self::VERSION . '.zip';
	}

	/**
	 * The address of WordPress a front must be given: where its REST
	 * routes answer, without "/wp-json".
	 */
	public static function wp_url(): string {
		$rest = (string) rest_url();
		$base = (string) preg_replace( '#/wp-json/?$#', '', $rest );
		// Plain permalinks have no "/wp-json": the kit needs pretty ones.
		return $base !== $rest ? $base : untrailingslashit( (string) home_url() );
	}

	/**
	 * Packs the kit into a zip, in a temporary file. The files sit at
	 * the root of the zip, so it is extracted straight into a project.
	 *
	 * @param bool $portable True to use the PHP-only way even when the zip extension is there.
	 * @return string Path of the temporary file, empty when it could not be made.
	 */
	public static function build( bool $portable = false ): string {
		$dir = self::dir();
		foreach ( self::FILES as $file ) {
			if ( ! is_readable( $dir . $file ) ) {
				return '';
			}
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$zip = wp_tempnam( self::filename() );
		if ( ! is_string( $zip ) || '' === $zip ) {
			return '';
		}

		if ( class_exists( '\\ZipArchive' ) && ! $portable ) {
			$archive = new \ZipArchive();
			if ( true !== $archive->open( $zip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
				wp_delete_file( $zip );
				return '';
			}
			foreach ( self::FILES as $file ) {
				$archive->addFile( $dir . $file, $file );
			}
			$done = $archive->close();
		} else {
			require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
			$paths = array();
			foreach ( self::FILES as $file ) {
				$paths[] = $dir . $file;
			}
			wp_delete_file( $zip ); // PclZip makes the file itself.
			$archive = new \PclZip( $zip );
			$done    = 0 !== $archive->create( $paths, PCLZIP_OPT_REMOVE_PATH, rtrim( $dir, '/' ) );
		}

		if ( ! $done || ! is_file( $zip ) || filesize( $zip ) < 100 ) {
			wp_delete_file( $zip );
			return '';
		}
		return $zip;
	}

	/**
	 * Sends the kit to the person who asked for it.
	 */
	public static function download(): void {
		if ( ! Roles::settings() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'seosonar' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DOWNLOAD );

		$zip = self::build();
		if ( '' === $zip ) {
			wp_die( esc_html__( 'The kit could not be packed on this server. Its files are in the folder of the plugin: modules/headless/next-kit.', 'seosonar' ), '', array( 'response' => 500 ) );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . self::filename() . '"' );
		header( 'Content-Length: ' . (string) filesize( $zip ) );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- a file this request just made, streamed as it is.
		readfile( $zip );
		wp_delete_file( $zip );
		exit;
	}

	/**
	 * Prints the card.
	 *
	 * @param array $settings Module settings.
	 */
	public static function card( array $settings ): void {
		$front = rtrim( (string) $settings['front_url'], '/' );
		$url   = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DOWNLOAD ), self::DOWNLOAD );

		Settings_Page::card_open( __( 'Next.js kit', 'seosonar' ), __( 'WordPress cannot print tags into a page it does not draw: your front does that half. For a Next.js front, this kit is that half, ready: a few files to copy into your project. It comes with this version of SEOsonar, has no dependency, and holds no setting of your site.', 'seosonar' ), 'next-kit' );

		Settings_Page::field_open( __( 'The Kit', 'seosonar' ) );
		/* translators: %s: version number. */
		printf( '<p><a class="button button-primary" href="%1$s">%2$s</a></p>', esc_url( $url ), esc_html( sprintf( __( 'Download the Next kit %s', 'seosonar' ), self::VERSION ) ) );
		Settings_Page::field_close( __( 'A zip to extract at the root of your Next project. It replaces none of your files. Its guide, SEOSONAR-NEXT-KIT.md, has every step with a check after each.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Settings of Your Front', 'seosonar' ), 'nx-hl-env' );
		printf( '<textarea id="nx-hl-env" class="large-text code" rows="2" readonly="readonly" data-nx-select>%s</textarea>', esc_textarea( 'SEOSONAR_WP_URL=' . self::wp_url() . "\nSEOSONAR_SECRET=" ) );
		Settings_Page::field_close( __( 'The two lines for the .env file of your front. The secret is the one "Link with the front" shows once, above: paste it after the equals sign, on the front only.', 'seosonar' ) );

		Settings_Page::field_open( __( 'How To', 'seosonar' ) );
		echo '<ol class="nx-kit-steps">';
		$steps = array(
			__( 'On this screen: fill "Front Site URL", switch on "Public REST Route", choose the trailing slash your front uses, and save.', 'seosonar' ),
			__( 'Download the kit and extract it at the root of your Next project.', 'seosonar' ),
			__( 'Copy the two lines above into the .env file of your front.', 'seosonar' ),
			__( 'In your pages, ask for the tags with seoMeta() and return toMetadata() from generateMetadata(). The guide has the lines to copy.', 'seosonar' ),
			__( 'Copy proxy.example.ts to proxy.ts, or add its two calls to your own proxy: redirections and files then work on the front.', 'seosonar' ),
			/* translators: %s: address of a route of the front. */
			sprintf( __( 'In "Link with the front": make a secret, fill the refresh address (%s), save, and copy the secret into the .env of the front.', 'seosonar' ), ( '' !== $front ? $front : 'https://your-front' ) . '/api/seosonar-revalidate' ),
			__( 'Rebuild and restart the front, then click "Send a test message".', 'seosonar' ),
		);
		foreach ( $steps as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol>';
		Settings_Page::field_close( __( 'Another kind of front (Nuxt, Astro, an app) uses the same routes of WordPress: the guide lists them at its end.', 'seosonar' ) );
		Settings_Page::card_close();
	}
}
