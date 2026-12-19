<?php
/**
 * Headless module.
 *
 * For sites whose public pages are rendered by another application
 * (Next.js, Nuxt and others) while WordPress stays behind as the back office.
 *
 * A self-contained folder: remove it and the core engine keeps working.
 * It is off until the owner switches it on, and while it is off only its
 * small Setup class is loaded.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Headless;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Setup.php';

Setup::init();
