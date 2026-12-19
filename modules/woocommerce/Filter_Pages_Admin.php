<?php
/**
 * Filter pages: the card of the shop screen, and what it saves.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Settings;
use SEOsonar\Store;
use SEOsonar\Tokens;

defined( 'ABSPATH' ) || exit;

/**
 * The owner writes the rules here: which combinations of a category and
 * its filters become pages, and the templates of their texts.
 */
final class Filter_Pages_Admin {

	/**
	 * Empty lines offered under the rules, for new ones.
	 */
	const BLANK = 3;

	/**
	 * Field name of a module setting.
	 *
	 * @param string $key Setting key, with its own brackets when it has some.
	 */
	private static function name( string $key ): string {
		return 'seosonar[modules][' . Setup::ID . ']' . ( false === strpos( $key, '[' ) ? '[' . $key . ']' : $key );
	}

	/**
	 * Reads what was typed for a category or a value: its slug, its name,
	 * or for a category its number.
	 *
	 * @param string $typed    Text typed.
	 * @param string $taxonomy Taxonomy.
	 */
	private static function term( string $typed, string $taxonomy ): ?\WP_Term {
		$typed = trim( $typed );
		if ( '' === $typed ) {
			return null;
		}
		$term = get_term_by( 'slug', sanitize_title( $typed ), $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			$term = get_term_by( 'name', $typed, $taxonomy );
		}
		if ( ! $term instanceof \WP_Term && ctype_digit( $typed ) ) {
			$term = get_term( (int) $typed, $taxonomy );
		}
		return $term instanceof \WP_Term ? $term : null;
	}

	/**
	 * Sanitises the part of the form this card holds.
	 *
	 * @param array $current Settings so far.
	 * @param array $input   Raw input of the module.
	 */
	public static function sanitize( array $current, array $input ): array {
		$templates = array(
			'filters_title'       => array( Filter_Pages::DEFAULT_TITLE, 300 ),
			'filters_description' => array( Filter_Pages::DEFAULT_DESCRIPTION, 500 ),
		);
		foreach ( $templates as $key => $default ) {
			if ( array_key_exists( $key, $input ) ) {
				$text            = Settings::clean_text( is_scalar( $input[ $key ] ) ? $input[ $key ] : '', $default[1] );
				$current[ $key ] = '' !== $text ? $text : $default[0];
			}
		}
		if ( array_key_exists( 'filters_min', $input ) && is_scalar( $input['filters_min'] ) ) {
			$current['filters_min'] = max( 1, min( 1000, absint( $input['filters_min'] ) ) );
		}

		// The rules are only in the form of the shop screen: elsewhere they are left as they are.
		if ( empty( $input['filter_rules_shown'] ) ) {
			return $current;
		}

		$keys  = Filter_Pages::keys();
		$rules = array();
		$rows  = isset( $input['filter_rules'] ) && is_array( $input['filter_rules'] ) ? $input['filter_rules'] : array();
		foreach ( array_slice( $rows, 0, Filter_Pages::MAX_RULES + self::BLANK ) as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['remove'] ) || count( $rules ) >= Filter_Pages::MAX_RULES ) {
				continue;
			}
			$sound   = true;
			$filters = array();
			foreach ( array( 1, 2 ) as $n ) {
				$key = isset( $row[ 'key' . $n ] ) && is_scalar( $row[ 'key' . $n ] ) ? sanitize_title( (string) $row[ 'key' . $n ] ) : '';
				if ( '' === $key || ! isset( $keys[ $key ] ) || isset( $filters[ $keys[ $key ] ] ) ) {
					continue;
				}
				$typed = isset( $row[ 'val' . $n ] ) && is_scalar( $row[ 'val' . $n ] ) ? Settings::clean_text( $row[ 'val' . $n ], 200 ) : '';
				$slug  = '';
				if ( '' !== $typed ) {
					$term  = self::term( $typed, $keys[ $key ] );
					$slug  = null !== $term ? (string) $term->slug : sanitize_title( $typed );
					$sound = $sound && null !== $term;
				}
				$filters[ $keys[ $key ] ] = $slug;
			}
			if ( empty( $filters ) ) {
				continue; // An empty line.
			}
			ksort( $filters );

			$cat   = 0;
			$typed = isset( $row['cat'] ) && is_scalar( $row['cat'] ) ? Settings::clean_text( $row['cat'], 200 ) : '';
			if ( '' !== $typed ) {
				$term  = self::term( $typed, Filter_Pages::CATEGORY );
				$cat   = null !== $term ? (int) $term->term_id : 0;
				$sound = $sound && null !== $term;
			}

			$rule = array(
				// A rule whose category or value was not found is kept as typed, switched off, so nothing typed is lost.
				'on'          => $sound && ! empty( $row['on'] ) && wp_validate_boolean( $row['on'] ),
				'cat'         => $cat,
				'filters'     => $filters,
				'title'       => isset( $row['title'] ) && is_scalar( $row['title'] ) ? Settings::clean_text( $row['title'], 300 ) : '',
				'heading'     => isset( $row['heading'] ) && is_scalar( $row['heading'] ) ? Settings::clean_text( $row['heading'], 200 ) : '',
				'description' => isset( $row['description'] ) && is_scalar( $row['description'] ) ? Settings::clean_text( $row['description'], 500 ) : '',
			);
			if ( ! $sound ) {
				$rule['unknown'] = true;
			}
			$rules[] = $rule;
		}
		// The rules have a row of their own: the settings only hold small trees of plain values.
		if ( $rules !== Filter_Pages::stored_rules() ) {
			Store::set( Filter_Pages::RULES, $rules, true );
			\SEOsonar\Sitemaps::mark( array( \SEOsonar\Sitemaps::EXTRA ) );
		}
		Filter_Pages::reset();
		return $current;
	}

	/**
	 * One line of the table.
	 *
	 * @param int        $index Line number.
	 * @param array|null $rule  Stored rule, null for an empty line.
	 */
	private static function row( int $index, ?array $rule ): void {
		$keys    = Filter_Pages::keys();
		$filters = null !== $rule && isset( $rule['filters'] ) && is_array( $rule['filters'] ) ? $rule['filters'] : array();
		$pairs   = array();
		foreach ( $filters as $taxonomy => $slug ) {
			$pairs[] = array( Filter_Pages::key_of( (string) $taxonomy ), (string) $slug );
		}
		$cat  = null !== $rule && ! empty( $rule['cat'] ) ? get_term( (int) $rule['cat'], Filter_Pages::CATEGORY ) : null;
		$base = '[filter_rules][' . $index . ']';
		$on   = null === $rule || ! empty( $rule['on'] );
		?>
		<tr class="nx-wcf-row<?php echo null === $rule ? ' is-blank' : ''; ?>">
			<td class="nx-wcf-on">
				<input type="hidden" name="<?php echo esc_attr( self::name( $base . '[on]' ) ); ?>" value="0" />
				<input type="checkbox" name="<?php echo esc_attr( self::name( $base . '[on]' ) ); ?>" value="1" <?php checked( $on ); ?> aria-label="<?php esc_attr_e( 'Rule switched on', 'seosonar' ); ?>" />
			</td>
			<td>
				<input type="text" list="nx-wcf-cats" name="<?php echo esc_attr( self::name( $base . '[cat]' ) ); ?>" value="<?php echo esc_attr( $cat instanceof \WP_Term ? (string) $cat->slug : '' ); ?>" placeholder="<?php esc_attr_e( 'Every category', 'seosonar' ); ?>" aria-label="<?php esc_attr_e( 'Category', 'seosonar' ); ?>" />
			</td>
			<?php foreach ( array( 1, 2 ) as $n ) : ?>
				<?php $pair = isset( $pairs[ $n - 1 ] ) ? $pairs[ $n - 1 ] : array( '', '' ); ?>
				<td>
					<?php /* translators: %d: 1 or 2. */ ?>
					<select name="<?php echo esc_attr( self::name( $base . '[key' . $n . ']' ) ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Filter %d', 'seosonar' ), $n ) ); ?>">
						<option value=""><?php echo esc_html( 1 === $n ? __( 'Choose a filter', 'seosonar' ) : __( 'No second filter', 'seosonar' ) ); ?></option>
						<?php foreach ( $keys as $key => $taxonomy ) : ?>
							<?php $object = get_taxonomy( $taxonomy ); ?>
							<option value="<?php echo esc_attr( (string) $key ); ?>" <?php selected( $pair[0], (string) $key ); ?>><?php echo esc_html( $object && isset( $object->labels->singular_name ) ? (string) $object->labels->singular_name : (string) $key ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php /* translators: %d: 1 or 2. */ ?>
					<input type="text" name="<?php echo esc_attr( self::name( $base . '[val' . $n . ']' ) ); ?>" value="<?php echo esc_attr( $pair[1] ); ?>" placeholder="<?php esc_attr_e( 'Every value', 'seosonar' ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Value of filter %d', 'seosonar' ), $n ) ); ?>" />
				</td>
			<?php endforeach; ?>
			<td class="nx-wcf-texts">
				<input type="text" name="<?php echo esc_attr( self::name( $base . '[title]' ) ); ?>" value="<?php echo esc_attr( null !== $rule && isset( $rule['title'] ) ? (string) $rule['title'] : '' ); ?>" maxlength="300" placeholder="<?php esc_attr_e( 'SEO title (the one above when empty)', 'seosonar' ); ?>" aria-label="<?php esc_attr_e( 'SEO title', 'seosonar' ); ?>" />
				<input type="text" name="<?php echo esc_attr( self::name( $base . '[heading]' ) ); ?>" value="<?php echo esc_attr( null !== $rule && isset( $rule['heading'] ) ? (string) $rule['heading'] : '' ); ?>" maxlength="200" placeholder="<?php echo esc_attr( Filter_Pages::DEFAULT_HEADING ); ?>" aria-label="<?php esc_attr_e( 'Heading of the page', 'seosonar' ); ?>" />
				<input type="text" name="<?php echo esc_attr( self::name( $base . '[description]' ) ); ?>" value="<?php echo esc_attr( null !== $rule && isset( $rule['description'] ) ? (string) $rule['description'] : '' ); ?>" maxlength="500" placeholder="<?php esc_attr_e( 'Meta description (the one above when empty)', 'seosonar' ); ?>" aria-label="<?php esc_attr_e( 'Meta description', 'seosonar' ); ?>" />
				<?php if ( null !== $rule && ! empty( $rule['unknown'] ) ) : ?>
					<span class="nx-wcf-unknown"><?php esc_html_e( 'A category or a value of this rule was not found in the shop: the rule is switched off. Correct it, tick it and save.', 'seosonar' ); ?></span>
				<?php endif; ?>
			</td>
			<td class="nx-wcf-remove">
				<?php if ( null !== $rule ) : ?>
					<label><input type="checkbox" name="<?php echo esc_attr( self::name( $base . '[remove]' ) ); ?>" value="1" /> <?php esc_html_e( 'Remove', 'seosonar' ); ?></label>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Prints the card.
	 *
	 * @param array $settings Module settings.
	 */
	public static function card( array $settings ): void {
		$keys  = Filter_Pages::keys();
		$rules = Filter_Pages::stored_rules();

		Settings_Page::card_open(
			__( 'Filter Pages', 'seosonar' ),
			__( 'A category with a filter chosen, "Circuit breakers" by the brand "Schneider", is a page people search for. A rule gives such a page a clean address, its own title, heading and description, and lets search engines index it. Every other filtered listing stays as it is.', 'seosonar' ),
			'woocommerce-listings'
		);
		Settings_Page::switch_row(
			self::name( 'filters_enabled' ),
			! empty( $settings['filters_enabled'] ),
			__( 'Filter Pages', 'seosonar' ),
			__( 'Turns the combinations named by the rules below into pages: /product-category/breakers/brand-schneider/ in place of an address with parameters.', 'seosonar' )
		);

		if ( empty( $keys ) ) {
			echo '<p class="description">' . esc_html__( 'This shop has no attribute and no brand yet: there is nothing to filter on. Create them in Products → Attributes or Products → Brands.', 'seosonar' ) . '</p>';
			Settings_Page::card_close();
			return;
		}

		Settings_Page::field_open( __( 'Fewest Products', 'seosonar' ), 'nx-wcf-min' );
		printf( '<input type="number" class="small-text" id="nx-wcf-min" name="%1$s" value="%2$d" min="1" max="1000" step="1" />', esc_attr( self::name( 'filters_min' ) ), (int) $settings['filters_min'] );
		Settings_Page::field_close( __( 'A combination with fewer products than this is not a page: it stays a filtered listing, kept out of search engines. Thin pages do a site no good.', 'seosonar' ) );

		Settings_Page::field_open( __( 'SEO Title', 'seosonar' ), 'nx-wcf-title' );
		printf( '<input type="text" class="large-text" id="nx-wcf-title" name="%1$s" value="%2$s" maxlength="300" />', esc_attr( self::name( 'filters_title' ) ), esc_attr( (string) $settings['filters_title'] ) );
		/* translators: 1: the variable %filters%, 2: the variable %category%. Both are shown as they are, to be typed in the field. */
		Settings_Page::field_close( sprintf( __( 'For every filter page whose rule has no title of its own. %1$s is the chosen values ("Schneider 16 A"), %2$s the name of the category. The site name is added as on every page.', 'seosonar' ), '%filters%', '%category%' ) );

		Settings_Page::field_open( __( 'Meta Description', 'seosonar' ), 'nx-wcf-description' );
		printf( '<input type="text" class="large-text" id="nx-wcf-description" name="%1$s" value="%2$s" maxlength="500" />', esc_attr( self::name( 'filters_description' ) ), esc_attr( (string) $settings['filters_description'] ) );
		/* translators: %s: the variable %excerpt%, shown as it is, to be typed in the field. */
		Settings_Page::field_close( sprintf( __( 'For every filter page whose rule has no description of its own. %s is the description of the category.', 'seosonar' ), '%excerpt%' ) );

		Settings_Page::field_open( __( 'Rules', 'seosonar' ), '', 'nx-field-wide' );
		echo '<input type="hidden" name="' . esc_attr( self::name( 'filter_rules_shown' ) ) . '" value="1" />';
		echo '<table class="widefat striped nx-wcf"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'On', 'seosonar' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Category', 'seosonar' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Filter', 'seosonar' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Second filter', 'seosonar' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Title, heading, description', 'seosonar' ) . '</th>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Remove', 'seosonar' ) . '</span></th>';
		echo '</tr></thead><tbody>';
		$index = 0;
		foreach ( $rules as $rule ) {
			self::row( $index++, $rule );
		}
		for ( $blank = 0; $blank < self::BLANK && $index < Filter_Pages::MAX_RULES + self::BLANK; $blank++ ) {
			self::row( $index++, null );
		}
		echo '</tbody></table>';

		$cats = get_terms(
			array(
				'taxonomy'   => Filter_Pages::CATEGORY,
				'hide_empty' => false,
				'number'     => 500,
			)
		);
		echo '<datalist id="nx-wcf-cats">';
		foreach ( is_array( $cats ) ? $cats : array() as $cat ) {
			if ( $cat instanceof \WP_Term ) {
				printf( '<option value="%1$s">%2$s</option>', esc_attr( (string) $cat->slug ), esc_html( Tokens::plain( (string) $cat->name ) ) );
			}
		}
		echo '</datalist>';
		Settings_Page::field_close( __( 'One line is one rule. Category: its slug or its name, empty for every category. Value: its slug or its name, empty for every value of the filter (one page per value, with enough products). Fill a line, save, and three more empty lines come. The first rule that fits a page is the one it follows.', 'seosonar' ) );

		if ( ! empty( $settings['filters_enabled'] ) ) {
			$pages = Filter_Pages::pages( 501 );
			$count = count( $pages );
			echo '<div class="nx-wcf-now"><p><strong>';
			if ( $count > 500 ) {
				esc_html_e( 'These rules make more than 500 pages now.', 'seosonar' );
			} else {
				/* translators: %s: number of pages. */
				echo esc_html( sprintf( _n( 'These rules make %s page now.', 'These rules make %s pages now.', $count, 'seosonar' ), number_format_i18n( $count ) ) );
			}
			echo '</strong> ' . esc_html__( 'They are listed in the sitemap. Products are counted every six hours.', 'seosonar' ) . '</p>';
			if ( $count > 0 ) {
				echo '<ul>';
				foreach ( array_slice( $pages, 0, 5 ) as $page ) {
					$term = get_term( $page['cat'], Filter_Pages::CATEGORY );
					$url  = $term instanceof \WP_Term ? Filter_Pages::url( $term, $page['chosen'] ) : '';
					if ( '' !== $url ) {
						printf( '<li><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></li>', esc_url( $url ), esc_html( $url ) );
					}
				}
				echo '</ul>';
			}
			echo '</div>';
		}
		Settings_Page::card_close();
	}
}
