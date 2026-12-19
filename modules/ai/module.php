<?php
/**
 * AI generator module.
 *
 * Writes a first draft of the SEO title and meta description of a page
 * (and, when asked, of its keyphrase and short description) with the AI
 * service the owner chose, on the owner's own key.
 *
 * A self-contained folder: remove it and the core engine keeps working.
 * It is off until the owner switches it on, and while it is off only its
 * small Setup class is loaded. Nothing is ever sent to an AI service
 * without a click on "Write with AI".
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\AI;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Setup.php';
require_once __DIR__ . '/Service.php';

Setup::init();
