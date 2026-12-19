<?php
/**
 * Breadcrumbs: the two functions a theme calls.
 *
 * @package SEOsonar
 */

defined( 'ABSPATH' ) || exit;

/**
 * The trail of the page being shown: a list of [ name, url ], the
 * home page first, the page itself last. Empty on the home page.
 *
 * @return array<int,array{name:string,url:string}>
 */
function seosonar_get_breadcrumbs(): array {
	return \SEOsonar\Modules\Breadcrumbs\Output::current();
}

/**
 * Prints the trail of the page being shown. For the template of a
 * theme: <?php if ( function_exists( 'seosonar_breadcrumbs' ) ) { seosonar_breadcrumbs(); } ?>
 */
function seosonar_breadcrumbs(): void {
	\SEOsonar\Modules\Breadcrumbs\Output::output();
}
