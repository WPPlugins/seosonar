<?php
/**
 * Text files: robots.txt, ads.txt, humans.txt and security.txt.
 *
 * Each file is off until the owner switches it on. While they are all
 * off, this part costs one comparison of text per request and nothing else.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Files;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Setup.php';

Setup::init();
