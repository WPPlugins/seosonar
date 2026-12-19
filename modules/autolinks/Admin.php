<?php
/**
 * Auto links: the screen, under Tools.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Autolinks;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Roles;
use SEOsonar\Store;

defined( 'ABSPATH' ) || exit;

/**
 * A switch, a number, and the rules: one line each, a word and the
 * address of its page. No script: a few empty lines always wait at the
 * end for new rules, and a line whose word is emptied is taken away.
 */
final class Admin {

	const SLUG = 'seosonar-autolinks';

	/**
	 * Empty lines offered for new rules.
	 */
	const SPARE = 5;

	/**
	 * Adds the screen.
	 *
	 * @param mixed $pages Screens.
	 * @return mixed
	 */
	public static function pages( $pages ) {
		if ( is_array( $pages ) ) {
			$pages[ self::SLUG ] = array(
				'title'    => __( 'Auto links', 'seosonar' ),
				'callback' => array( __CLASS__, 'render' ),
				'form'     => true,
				'order'    => 61,
				'group'    => 'tools',
			);
		}
		return $pages;
	}

	/**
	 * Lists this part on the dashboard.
	 *
	 * @param mixed $modules Modules listed so far.
	 * @return mixed
	 */
	public static function dashboard_module( $modules ) {
		if ( ! is_array( $modules ) ) {
			$modules = array();
		}
		$modules['autolinks'] = array(
			'name'  => __( 'Auto links', 'seosonar' ),
			'text'  => __( 'Words of your texts linked to the pages you choose', 'seosonar' ),
			'state' => Rules::active() ? 'active' : 'inactive',
			'link'  => Settings_Page::url( self::SLUG ),
			'icon'  => 'admin-links',
		);
		return $modules;
	}

	/**
	 * Prints the screen.
	 */
	public static function render(): void {
		if ( ! Roles::settings() ) {
			return;
		}
		$settings = Rules::settings();
		$name     = 'seosonar[modules][' . Rules::ID . ']';
		$key      = Rules::NOTICE . (int) get_current_user_id();
		$left     = (int) Store::get_temp( $key );
		if ( $left > 0 ) {
			Store::delete_temp( $key );
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: number of lines. */
					_n( '%s line was left out: its address is not one of this site, its word is too short, or the word is already in another line.', '%s lines were left out: their address is not one of this site, their word is too short, or the word is already in another line.', $left, 'seosonar' ),
					number_format_i18n( $left )
				)
			) . '</p></div>';
		}

		// Rules written while the switch is off add no link: said here, where the rules are (0.61.0).
		if ( ! $settings['enabled'] && ! empty( $settings['rules'] ) ) {
			echo '<div class="notice notice-warning inline nx-autolinks-off"><p><strong>' . esc_html__( 'No link is added yet.', 'seosonar' ) . '</strong> ' . esc_html__( 'Your rules are kept, but "Add the links" is switched off. Switch it on below, then save.', 'seosonar' ) . '</p></div>';
		}

		Settings_Page::card_open(
			__( 'Links added for you', 'seosonar' ),
			__( 'Choose a word and the page it should lead to. Wherever that word stands in your texts, SEOsonar turns it into a link when the page is shown. What you wrote in the editor is never changed: switch this off and every one of these links is gone.', 'seosonar' ),
			'auto-links'
		);
		Settings_Page::switch_row( $name . '[enabled]', $settings['enabled'], __( 'Add the links', 'seosonar' ), __( 'In the text of posts, pages and products, in the short description of products and in the description of categories.', 'seosonar' ) );
		Settings_Page::field_open( __( 'Links per text, at most', 'seosonar' ), 'nx-autolinks-max' );
		echo '<input type="number" class="small-text" id="nx-autolinks-max" name="' . esc_attr( $name . '[max]' ) . '" value="' . esc_attr( (string) $settings['max'] ) . '" min="1" max="' . esc_attr( (string) Rules::MAX_LINKS ) . '" />';
		Settings_Page::field_close( __( 'A text with too many links reads badly and looks forced to search engines. Three is a good number.', 'seosonar' ) );
		Settings_Page::card_close();

		Settings_Page::card_open(
			__( 'Your rules', 'seosonar' ),
			__( 'One line per word. The address is a page of this site: paste it whole, or from its first "/". Empty the word of a line to take the line away.', 'seosonar' ),
			'auto-links'
		);
		echo '<div class="nx-table-wrap"><table class="nx-table nx-autolinks"><thead><tr><th scope="col">' . esc_html__( 'Word or words', 'seosonar' ) . '</th><th scope="col">' . esc_html__( 'Leads to', 'seosonar' ) . '</th></tr></thead><tbody>';
		$lines = $settings['rules'];
		$spare = min( self::SPARE, max( 0, Rules::MAX_RULES - count( $lines ) ) );
		for ( $i = 0; $i < $spare; $i++ ) {
			$lines[] = array(
				'phrase' => '',
				'url'    => '',
			);
		}
		foreach ( $lines as $index => $line ) {
			$field = $name . '[rules][' . (int) $index . ']';
			$n     = (int) $index + 1;
			printf(
				'<tr><td><input type="text" class="regular-text" name="%1$s" value="%2$s" maxlength="%3$d" aria-label="%4$s" placeholder="%5$s" /></td><td><input type="text" class="large-text code" name="%6$s" value="%7$s" maxlength="%10$d" aria-label="%8$s" placeholder="%9$s" /></td></tr>',
				esc_attr( $field . '[phrase]' ),
				esc_attr( $line['phrase'] ),
				(int) Rules::MAX_PHRASE,
				/* translators: %d: number of a line. */
				esc_attr( sprintf( __( 'Word or words, line %d', 'seosonar' ), $n ) ),
				'' === $line['phrase'] ? esc_attr__( 'A new word', 'seosonar' ) : '',
				esc_attr( $field . '[url]' ),
				// The address visitors see: on a site shown by a separate front, the front's, not the admin's.
				esc_attr( '' !== $line['url'] ? Rules::shown( $line['url'] ) : '' ),
				/* translators: %d: number of a line. */
				esc_attr( sprintf( __( 'Address, line %d', 'seosonar' ), $n ) ),
				'' === $line['phrase'] ? '/' . esc_attr__( 'address-of-the-page', 'seosonar' ) . '/' : '',
				(int) Rules::MAX_URL
			);
		}
		echo '</tbody></table></div>';
		echo '<p class="description nx-after-table">' . esc_html(
			sprintf(
				/* translators: 1: rules written, 2: most rules. */
				__( 'Rules written: %1$s of %2$s. Save to get more empty lines.', 'seosonar' ),
				number_format_i18n( count( $settings['rules'] ) ),
				number_format_i18n( Rules::MAX_RULES )
			)
		) . '</p>';
		Settings_Page::card_close();

		Settings_Page::card_open( __( 'What keeps it safe', 'seosonar' ), '', 'auto-links' );
		echo '<ul class="nx-list">';
		foreach (
			array(
				__( 'A word is linked once in a text, where it first stands.', 'seosonar' ),
				__( 'Never inside a title, a link that is already there, a button or code.', 'seosonar' ),
				__( 'Never a link from a page to itself, and never a second link to a page the text already links to.', 'seosonar' ),
				__( 'Whole words only: "cable" does not touch "cables". Upper and lower case are the same.', 'seosonar' ),
				__( 'The longest words win: with "cable" and "cable 3G2.5", the second is linked first.', 'seosonar' ),
				__( 'Only addresses of this site are taken.', 'seosonar' ),
			) as $rule
		) {
			echo '<li>' . esc_html( $rule ) . '</li>';
		}
		echo '</ul>';
		Settings_Page::card_close();
	}
}
