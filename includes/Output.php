<?php
/**
 * Answers that are files, not pages (1.11.6): a CSV download, llms.txt, the text files served from the root.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the body of a file.
 */
final class Output {

	/**
	 * Writes the body of a file to the answer.
	 *
	 * These answers are never HTML: the caller sends "Content-Type: text/plain" or "text/csv" with
	 * "X-Content-Type-Options: nosniff" first, so no browser reads them as a page. The escaping functions made
	 * for HTML would change what the file says ("&" would become "&amp;" in a CSV cell or in llms.txt), so the
	 * body is written as it is to the output stream of PHP. What makes each body safe is done where it is built:
	 * CSV cells are quoted and kept from running as formulas, text files are made of cleaned words.
	 *
	 * @param string $body The file, whole.
	 */
	public static function file( string $body ): void {
		file_put_contents( 'php://output', $body );
	}
}
