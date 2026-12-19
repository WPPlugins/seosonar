<?php
/**
 * "Learn more" links.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Every "Learn more" link of the admin screens comes from the one list
 * below: a topic and the help page that explains it, on nuxwp.com. The
 * addresses are prepared here, in one place, so the pages can be written
 * one after the other and an address changed without looking for it in
 * the screens. A topic without a page shows no link.
 *
 * Nothing is fetched and nothing is sent: these are plain links, followed
 * only when the reader clicks one.
 */
final class Help {

	const BASE = 'https://nuxwp.com/';

	/**
	 * Topic => last part of the address of its help page.
	 *
	 * @return array<string,string>
	 */
	public static function pages(): array {
		return array(
			// Dashboard.
			'health'                   => 'what-is-content-health-and-how-to-raise-it',
			'by-hand'                  => 'when-to-write-a-seo-title-or-description-by-hand',
			'preview'                  => 'how-to-check-the-seo-tags-of-a-page',
			'modules'                  => 'seosonar-modules-explained',
			'scores'                   => 'what-do-the-seo-and-readability-scores-mean',
			// Settings.
			'output'                   => 'what-seosonar-adds-to-your-pages',
			'titles'                   => 'how-to-write-a-good-seo-title',
			'templates'                => 'how-to-use-seo-templates-and-variables',
			'social'                   => 'how-to-control-how-your-pages-look-when-shared',
			'identity'                 => 'what-is-site-identity-and-why-search-engines-need-it',
			'identity-details'         => 'which-organisation-details-to-give-search-engines',
			'structured-data'          => 'what-is-structured-data-and-how-to-read-it',
			'content-templates'        => 'how-to-set-seo-rules-for-each-content-type',
			'canonical'                => 'what-is-a-canonical-url-and-when-to-use-it',
			'technical'                => 'advanced-seo-settings-explained',
			'headless'                 => 'seo-for-a-headless-wordpress-site',
			'next-kit'                 => 'how-to-connect-a-next-js-front-to-seosonar',
			'rest-route'               => 'how-to-read-seo-data-through-the-rest-api',
			'front-addresses'          => 'how-to-set-the-public-addresses-of-a-headless-site',
			'external-links'           => 'how-to-handle-links-to-other-sites',
			'roles'                    => 'who-can-edit-seo-in-wordpress',
			'client-mode'              => 'how-to-give-a-client-read-only-access-to-your-seo-settings',
			'activity-log'             => 'how-to-see-who-changed-what-in-seosonar',
			'setup'                    => 'how-to-set-up-seosonar',
			// Integrations.
			'ai'                       => 'how-to-write-seo-texts-with-ai',
			'ai-usage'                 => 'how-much-does-writing-with-ai-cost',
			'ai-privacy'               => 'what-is-sent-to-the-ai-service',
			'autopilot'                => 'how-to-let-ai-write-missing-seo-titles-on-autopilot',
			// 1.3.0.
			'sitemap-videos'           => 'how-to-get-your-videos-listed-with-a-video-sitemap',
			'sitemap-news'             => 'how-to-set-up-a-google-news-sitemap',
			'identity-local'           => 'how-to-show-your-opening-hours-and-address-in-google',
			'planner'                  => 'how-to-find-article-ideas-with-the-content-planner',
			// 1.6.0.
			'ranks'                    => 'how-to-track-your-google-rankings-in-wordpress',
			'ranks-history'            => 'how-to-read-the-history-of-a-keyword-position',
			'ranks-reach'              => 'how-to-find-keywords-within-reach-of-the-first-page',
			'ranks-competing'          => 'how-to-fix-two-pages-competing-for-one-keyword',
			'ranks-declining'          => 'how-to-find-pages-that-lose-clicks-in-google',
			// 1.7.0.
			'sentinel'                 => 'how-to-watch-your-pages-for-seo-regressions',
			'sentinel-restore'         => 'how-to-roll-back-a-broken-seo-change',
			'reports'                  => 'how-to-get-seo-reports-by-email',
			'reports-alerts'           => 'how-to-get-an-email-when-your-seo-breaks',
			// 1.8.0.
			'outlinks'                 => 'how-to-find-broken-links-to-other-sites',
			// 1.9.0.
			'depth'                    => 'how-to-map-your-internal-links-and-click-depth',
			'pagespeed'                => 'how-to-test-the-speed-of-your-pages',
			'pagespeed-key'            => 'how-to-get-a-pagespeed-insights-api-key',
			'schema'                   => 'how-to-add-schema-to-a-page',
			'images'                   => 'how-to-write-alt-text-for-images',
			'lock'                     => 'how-to-lock-the-seosonar-settings-with-a-password',
			'indexnow'                 => 'how-to-tell-search-engines-about-new-pages-with-indexnow',
			'indexnow-key'             => 'how-the-indexnow-key-file-works',
			'gsc'                      => 'how-to-connect-google-search-console',
			'gsc-figures'              => 'how-to-read-your-search-console-figures',
			'gsc-privacy'              => 'what-is-sent-to-google-search-console',
			// Tools.
			'sitemaps'                 => 'what-is-an-xml-sitemap-and-why-should-you-have-one',
			'sitemap-types'            => 'which-pages-belong-in-your-xml-sitemap',
			'sitemap-options'          => 'xml-sitemap-options-explained',
			'file-robots'              => 'what-is-robots-txt-and-how-to-edit-it',
			'llms'                     => 'what-is-llms-txt-and-how-to-make-one',
			'file-ads'                 => 'what-is-ads-txt-and-who-needs-it',
			'file-humans'              => 'what-is-humans-txt',
			'file-security'            => 'what-is-security-txt-and-how-to-write-it',
			'links'                    => 'how-to-find-and-fix-broken-links',
			'redirects'                => 'how-to-redirect-a-page-and-when',
			'redirects-missing'        => 'how-to-find-and-fix-404-errors',
			'import'                   => 'how-to-move-from-another-seo-plugin',
			'spreadsheet'              => 'how-to-edit-seo-titles-in-a-spreadsheet',
			'bulk-editor'              => 'how-to-edit-seo-titles-and-descriptions-in-bulk',
			'ai-bots'                  => 'how-to-block-ai-crawlers-from-your-site',
			'auto-links'               => 'how-to-link-keywords-to-pages-automatically',
			// 1.10.0.
			'ctr'                      => 'how-to-win-more-clicks-from-google',
			'stale'                    => 'how-to-find-content-that-needs-refreshing',
			'fixer'                    => 'how-to-redirect-missing-pages-automatically',
			'linkup'                   => 'how-to-add-internal-links-with-ai',
			'brief'                    => 'how-to-write-a-content-brief-with-ai',
			'faq'                      => 'how-to-add-faq-structured-data-to-a-page',
			'doctor'                   => 'how-to-review-a-page-for-seo-with-ai',
			// 1.11.0.
			'querygap'                 => 'how-to-find-searches-your-pages-miss',
			'striking'                 => 'how-to-push-pages-just-off-the-first-page',
			'key-pages'                => 'what-is-cornerstone-content-and-how-to-choose-it',
			'orphan-pages'             => 'how-to-find-and-fix-orphan-pages',
			'breadcrumbs'              => 'how-to-add-breadcrumbs-to-your-site',
			// WooCommerce.
			'woocommerce-product-data' => 'how-to-add-product-structured-data-in-woocommerce',
			'woocommerce-price'        => 'how-product-prices-are-shown-to-search-engines',
			'woocommerce-identity'     => 'what-are-gtin-mpn-and-brand-for-a-product',
			'woocommerce-listings'     => 'how-to-do-seo-for-woocommerce-category-pages',
			'woocommerce-variations'   => 'how-to-do-seo-for-woocommerce-product-variations',
			// Licence.
			'licence'                  => 'how-to-activate-your-nuxwp-licence',
			'licence-privacy'          => 'what-is-sent-to-the-licence-server',
			// The SEO box of the edit screens.
			'seo-box'                  => 'how-to-use-the-seo-box-on-a-page-or-a-product',
		);
	}

	/**
	 * Topic => address of its help page.
	 *
	 * @return array<string,string>
	 */
	public static function urls(): array {
		$urls = array();
		foreach ( self::pages() as $topic => $page ) {
			$urls[ $topic ] = self::BASE . $page;
		}

		/**
		 * Filters the help pages behind the "Learn more" links. Take a
		 * topic out to hide its link; add one for a screen of your own.
		 *
		 * @param array<string,string> $urls Topic => address.
		 */
		$urls = apply_filters( 'seosonar_help_urls', $urls );
		return is_array( $urls ) ? $urls : array();
	}

	/**
	 * Address of the help page of a topic, or an empty string.
	 *
	 * @param string $topic Topic.
	 */
	public static function url( string $topic ): string {
		$urls = self::urls();
		if ( '' === $topic || ! isset( $urls[ $topic ] ) || ! is_string( $urls[ $topic ] ) ) {
			return '';
		}
		$url = esc_url_raw( $urls[ $topic ], array( 'https' ) );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * The "Learn more" link of a topic, ready to print, or an empty string.
	 *
	 * @param string $topic Topic.
	 */
	public static function link( string $topic ): string {
		$url = self::url( $topic );
		if ( '' === $url ) {
			return '';
		}
		return sprintf(
			' <a class="nx-more" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a>',
			esc_url( $url ),
			esc_html__( 'Learn more', 'seosonar' ),
			/* translators: accessibility text. */
			esc_html__( '(opens in a new tab)', 'seosonar' )
		);
	}
}
