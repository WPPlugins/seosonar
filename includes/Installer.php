<?php
/**
 * Install and upgrade.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the meta table and first-run settings.
 */
final class Installer {

	const DB_VERSION = 2;
	const DB_OPTION  = 'seosonar_db_version';

	/**
	 * Name of the per-item table for the current site.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'seosonar_meta';
	}

	/**
	 * Deactivation: the background tasks are taken off, and so is every
	 * public file this plugin wrote (1.3.6). While it is off nothing keeps
	 * those files right: a page made private would stay listed in a
	 * sitemap, its text in llms-full.txt. They are made again when the
	 * plugin is switched back on.
	 */
	public static function deactivate(): void {
		Sitemaps::unschedule();
		Sitemaps::remove_all();
		/**
		 * Fires when the plugin is switched off, after its own public files were removed.
		 */
		do_action( 'seosonar_deactivated' );
	}

	/**
	 * Activation hook.
	 */
	public static function activate(): void {
		self::install();
	}

	/**
	 * Runs the installer when the stored schema version is behind.
	 * One value, read with the settings: no query of its own.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) \SEOsonar\Store::get( self::DB_OPTION, 0 ) < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates or updates the table, then stores first-run settings.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		// One row per post, term or user. "robots" holds tokens such as
		// "noindex,follow"; "extra" is JSON reserved for modules.
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			object_type varchar(20) NOT NULL DEFAULT 'post',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			title text NULL,
			description text NULL,
			canonical text NULL,
			robots varchar(191) NULL,
			extra longtext NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY object (object_type,object_id)
		) {$charset};";

		dbDelta( $sql );

		// The schema is recorded only once the table is really there (1.11.4): if its creation failed, the
		// version stays behind and the next load tries again, instead of going on without a table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- asked once, when the plugin is installed or updated.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( ! is_string( $found ) || 0 !== strcasecmp( $found, $table ) ) {
			return;
		}

		if ( false === \SEOsonar\Store::get( Settings::OPTION, false ) ) {
			$defaults = Settings::defaults();
			// Never print a second set of tags next to another SEO plugin:
			// output starts switched off until the owner turns it on.
			if ( ! empty( self::detect_conflicts() ) ) {
				$defaults['render_enabled'] = false;
			}
			\SEOsonar\Store::add( Settings::OPTION, $defaults, '', true );
			Settings::flush();
			// A first install: the setup is offered until it is done or put aside.
			\SEOsonar\Store::set( \SEOsonar\Admin\Setup_Page::OPTION, array( 'pending' => true ), false );
			// Show the welcome screen once, on the next admin page load.
			\SEOsonar\Store::set_temp( 'seosonar_welcome', 1, 5 * MINUTE_IN_SECONDS );
		}

		// Schema 2 (1.0.12): the password lock was kept in wp_options by the versions
		// before. It moves once to the plugin's own table, and the old row goes.
		$legacy_lock = get_option( 'seosonar_lock', null );
		if ( null !== $legacy_lock ) {
			// The old row is removed only once the lock is safely in the plugin's
			// own table: a failed move must never leave the site with no lock.
			$safe = ! is_array( $legacy_lock ); // Not a usable lock: nothing to keep.
			if ( is_array( $legacy_lock ) ) {
				$safe = false !== \SEOsonar\Store::get( 'seosonar_lock', false )
					|| \SEOsonar\Store::set( 'seosonar_lock', $legacy_lock, false );
			}
			if ( $safe ) {
				delete_option( 'seosonar_lock' );
			}
		}

		\SEOsonar\Store::set( self::DB_OPTION, self::DB_VERSION, true );
	}

	/**
	 * Names of other active SEO plugins that print the same tags.
	 *
	 * @return string[]
	 */
	public static function detect_conflicts(): array {
		$candidates = array(
			'Yoast SEO'         => defined( 'WPSEO_VERSION' ),
			'Rank Math'         => defined( 'RANK_MATH_VERSION' ),
			'All in One SEO'    => defined( 'AIOSEO_VERSION' ),
			'SEOPress'          => defined( 'SEOPRESS_VERSION' ),
			'The SEO Framework' => defined( 'THE_SEO_FRAMEWORK_VERSION' ),
			'Slim SEO'          => defined( 'SLIM_SEO_VER' ),
			'SmartCrawl'        => defined( 'SMARTCRAWL_VERSION' ),
			'SiteSEO'           => defined( 'SITESEO_VERSION' ),
			'SureRank'          => defined( 'SURERANK_VERSION' ),
			'Squirrly SEO'      => defined( 'SQ_VERSION' ),
		);

		$found = array_keys( array_filter( $candidates ) );

		/**
		 * Filters the list of detected SEO plugins.
		 *
		 * @param string[] $found Plugin names.
		 */
		return (array) apply_filters( 'seosonar_conflicts', $found );
	}
}
