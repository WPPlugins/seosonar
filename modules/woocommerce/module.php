<?php
/**
 * WooCommerce module.
 *
 * A self-contained folder: remove it and the core engine keeps working.
 * It loads only when WooCommerce is active.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WooCommerce', false ) ) {
	return;
}

require_once __DIR__ . '/Setup.php';
require_once __DIR__ . '/Product_Data.php';
require_once __DIR__ . '/Pages.php';
require_once __DIR__ . '/Product_Codes.php';
require_once __DIR__ . '/Edit_Panel.php';
require_once __DIR__ . '/Breadcrumbs.php';
require_once __DIR__ . '/Product_Schema.php';
require_once __DIR__ . '/Variants.php';
require_once __DIR__ . '/Variants_Admin.php';
require_once __DIR__ . '/Filter_Pages.php';
require_once __DIR__ . '/Filter_Pages_Admin.php';
require_once __DIR__ . '/Catalog_Health.php';
require_once __DIR__ . '/Admin.php';

Setup::init();
