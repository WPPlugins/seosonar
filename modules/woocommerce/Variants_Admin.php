<?php
/**
 * Real Variation SEO: its settings and the list in the product editor.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\WooCommerce;

use SEOsonar\Admin\Settings_Page;
use SEOsonar\Context;
use SEOsonar\Resolver;
use SEOsonar\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Two screens: the card of the WooCommerce screen where the owner names
 * the attributes that count, and, in the "Variation SEO" tab of a variable
 * product, the list of its choices with the title and the description
 * each one gets.
 */
final class Variants_Admin {

	const FIELD = 'seosonar_variant';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'seosonar_wc_variation_tab', array( __CLASS__, 'product_tab' ), 10, 1 );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ), 20, 1 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * The product editor needs the plugin's stylesheet for the list.
	 *
	 * @param mixed $hook Screen hook.
	 */
	public static function assets( $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && 'product' === $screen->post_type ) {
			wp_enqueue_style( 'seosonar-admin', SEOSONAR_URL . 'assets/admin.css', array(), SEOSONAR_VERSION );
		}
	}

	/**
	 * Field name of a module setting.
	 *
	 * @param string $key Setting key, with its brackets when nested.
	 */
	private static function name( string $key ): string {
		return 'seosonar[modules][' . Setup::ID . ']' . $key;
	}

	/**
	 * The words shown for each kind of variation.
	 *
	 * @return array<string,string>
	 */
	private static function type_labels(): array {
		return array(
			''         => __( 'None of these', 'seosonar' ),
			'color'    => __( 'Color', 'seosonar' ),
			'size'     => __( 'Size', 'seosonar' ),
			'material' => __( 'Material', 'seosonar' ),
			'pattern'  => __( 'Pattern', 'seosonar' ),
		);
	}

	/**
	 * Prints the card of the WooCommerce screen.
	 *
	 * @param array $settings Module settings.
	 */
	public static function card( array $settings ): void {
		$attributes = Variants::attributes();
		$opted      = Variants::opted();
		$types      = Variants::types();
		$named      = array_flip( array_filter( (array) $settings['variant_named'], 'is_string' ) );

		Settings_Page::card_open(
			__( 'Real Variation SEO', 'seosonar' ),
			__( 'A product sold in several colors or sizes is one page for search engines. Here each variation is described to them, gets its own title, and may earn a page of its own.', 'seosonar' ),
			'woocommerce-variations'
		);

		Settings_Page::switch_row(
			self::name( '[variants_enabled]' ),
			! empty( $settings['variants_enabled'] ),
			__( 'Real Variation SEO', 'seosonar' ),
			__( 'Describes every variation of a product to search engines, each with its own price, stock, codes and image, instead of one price range.', 'seosonar' )
		);

		Settings_Page::field_open( __( 'Attributes That Count', 'seosonar' ), '', 'nx-field-wide' );
		echo '<input type="hidden" name="' . esc_attr( self::name( '[variant_table]' ) ) . '" value="1" />';
		if ( empty( $attributes ) ) {
			echo '<p class="description">' . esc_html__( 'This shop has no attribute yet. Create them in Products → Attributes, then use them for the variations of your products.', 'seosonar' ) . '</p>';
		} else {
			echo '<table class="nx-table nx-variant-attrs"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Attribute', 'seosonar' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'In titles', 'seosonar' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Name before the value', 'seosonar' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'For search engines, it is a', 'seosonar' ) . '</th>';
			echo '</tr></thead><tbody>';
			$index = 0;
			foreach ( $attributes as $taxonomy => $label ) {
				++$index;
				$row  = '[variant_attr][' . $taxonomy . ']';
				$id   = 'nx-variant-attr-' . $index;
				$type = isset( $types[ $taxonomy ] ) ? $types[ $taxonomy ] : '';
				echo '<tr>';
				printf( '<th scope="row">%1$s <code>%2$s</code></th>', esc_html( $label ), esc_html( $taxonomy ) );
				printf(
					'<td><label><input type="checkbox" id="%1$s-on" name="%2$s" value="1" %3$s /> <span class="screen-reader-text">%4$s</span></label></td>',
					esc_attr( $id ),
					esc_attr( self::name( $row . '[on]' ) ),
					checked( isset( $opted[ $taxonomy ] ), true, false ),
					/* translators: %s: name of a product attribute, Color for example. */
					esc_html( sprintf( __( 'Use %s in the titles of variations', 'seosonar' ), $label ) )
				);
				printf(
					'<td><label><input type="checkbox" id="%1$s-named" name="%2$s" value="1" %3$s /> <span class="screen-reader-text">%4$s</span></label></td>',
					esc_attr( $id ),
					esc_attr( self::name( $row . '[named]' ) ),
					checked( isset( $named[ $taxonomy ] ), true, false ),
					/* translators: %s: name of a product attribute, Size for example. */
					esc_html( sprintf( __( 'Write "%s" before its value', 'seosonar' ), $label ) )
				);
				printf( '<td><select id="%1$s-type" name="%2$s" aria-label="%3$s">', esc_attr( $id ), esc_attr( self::name( $row . '[type]' ) ), esc_attr__( 'Kind of variation', 'seosonar' ) );
				foreach ( self::type_labels() as $value => $text ) {
					printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $value ), selected( $type, $value, false ), esc_html( $text ) );
				}
				echo '</select></td></tr>';
			}
			echo '</tbody></table>';
		}
		Settings_Page::field_close( __( 'Nothing is chosen for you. Tick "In titles" for the attributes shoppers search by, a color for example: an address that carries that choice then gets its own title. "Name before the value" writes "Size 46" rather than "46". The last column tells search engines what each attribute is; they know these four kinds only.', 'seosonar' ) );

		Settings_Page::field_open( __( 'Variation Title', 'seosonar' ), 'nx-wc-variant-title' );
		printf(
			'<input type="text" class="regular-text" id="nx-wc-variant-title" name="%1$s" value="%2$s" maxlength="300" />',
			esc_attr( self::name( '[variant_title]' ) ),
			esc_attr( (string) $settings['variant_title'] )
		);
		echo '<p class="description">';
		printf(
			/* translators: 1: the title token, 2: the variation token. */
			esc_html__( 'The title of the product is never changed: %1$s is that title and %2$s the chosen values. Each variation can also have a title typed for it, in the "Variation SEO" tab of the product.', 'seosonar' ),
			'<code>%title%</code>',
			'<code>%variation%</code>'
		);
		echo '</p>';
		Settings_Page::field_close();

		Settings_Page::field_open( __( 'Variation Description', 'seosonar' ), 'nx-wc-variant-description' );
		printf(
			'<input type="text" class="large-text" id="nx-wc-variant-description" name="%1$s" value="%2$s" maxlength="300" />',
			esc_attr( self::name( '[variant_description]' ) ),
			esc_attr( (string) $settings['variant_description'] )
		);
		echo '<p class="description">';
		printf(
			/* translators: %s: the excerpt token. */
			esc_html__( '%s is the description of the variation itself when it has one, and the description of the product otherwise.', 'seosonar' ),
			'<code>%excerpt%</code>'
		);
		echo '</p>';
		Settings_Page::field_close();

		Settings_Page::switch_row(
			self::name( '[variants_choices]' ),
			! empty( $settings['variants_choices'] ),
			__( 'Name the Choices on the Product Page', 'seosonar' ),
			__( 'Adds the choices to the description of a variable product, "Color: Red, Blue." for example, so that the product page itself can be found by them. Never added to a description you typed for one product.', 'seosonar' )
		);

		Settings_Page::switch_row(
			self::name( '[variants_own_pages]' ),
			! empty( $settings['variants_own_pages'] ),
			__( 'Own Page for a Variation That Is Ready', 'seosonar' ),
			__( 'A variation with its own description and its own image gets its own address for search engines, and a line in the sitemap. Every other variation keeps pointing to the product page, so no copy of a page is ever sent to search engines. Switch off and everything points to the product again.', 'seosonar' )
		);

		Settings_Page::card_close();
	}

	/**
	 * Cleans this part of the shop settings.
	 *
	 * @param array $current Settings so far.
	 * @param array $input   Raw input of the module.
	 */
	public static function sanitize( array $current, array $input ): array {
		$templates = array(
			'variant_title'       => Variants::DEFAULT_TITLE,
			'variant_description' => Variants::DEFAULT_DESCRIPTION,
		);
		foreach ( $templates as $key => $default ) {
			if ( array_key_exists( $key, $input ) ) {
				$text            = Settings::clean_text( is_scalar( $input[ $key ] ) ? $input[ $key ] : '', 300 );
				$current[ $key ] = '' !== $text ? $text : $default;
			}
		}

		// The table is only in the form of the shop screen: elsewhere the
		// stored choices are left alone.
		if ( empty( $input['variant_table'] ) ) {
			return $current;
		}
		$rows  = isset( $input['variant_attr'] ) && is_array( $input['variant_attr'] ) ? $input['variant_attr'] : array();
		$on    = array();
		$named = array();
		$types = array();
		// Only attributes the shop has are kept, under the name the shop gives them.
		foreach ( array_slice( array_keys( Variants::attributes() ), 0, 100 ) as $taxonomy ) {
			$row = isset( $rows[ $taxonomy ] ) && is_array( $rows[ $taxonomy ] ) ? $rows[ $taxonomy ] : array();
			if ( ! empty( $row['on'] ) ) {
				$on[] = $taxonomy;
			}
			if ( ! empty( $row['named'] ) ) {
				$named[] = $taxonomy;
			}
			$type = isset( $row['type'] ) && is_string( $row['type'] ) ? $row['type'] : '';
			if ( in_array( $type, Variants::TYPES, true ) ) {
				$types[] = $taxonomy . ':' . $type;
			}
		}
		$current['variant_on']    = $on;
		$current['variant_named'] = $named;
		$current['variant_types'] = $types;
		return $current;
	}

	/**
	 * What a choice lacks, in words.
	 *
	 * @param string[] $missing Codes of Variants::missing().
	 * @return string[]
	 */
	private static function reasons( array $missing ): array {
		$words = array(
			'several' => __( 'it covers several variations: also tick the other attributes in the settings', 'seosonar' ),
			'any'     => __( 'one of its attributes is left on "Any"', 'seosonar' ),
			/* translators: %d: number of characters. */
			'text'    => sprintf( __( 'its own description is missing (at least %d characters, in the Variations tab)', 'seosonar' ), Variants::MIN_DESCRIPTION ),
			'image'   => __( 'its own image is missing (in the Variations tab)', 'seosonar' ),
			'buy'     => __( 'it cannot be bought (no price, or switched off)', 'seosonar' ),
		);
		$out = array();
		foreach ( $missing as $code ) {
			if ( isset( $words[ $code ] ) ) {
				$out[] = $words[ $code ];
			}
		}
		return $out;
	}

	/**
	 * Prints the list of choices in the "Variation SEO" tab of a product.
	 *
	 * @param mixed $product Product being edited.
	 */
	public static function product_tab( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$settings_url = Settings_Page::url( Admin::SLUG );

		echo '<div class="options_group nxp-variants">';

		// WooCommerce only shows this tab for a variable product. A product
		// just switched to "Variable product" is not one until it is saved.
		if ( ! $product->is_type( 'variable' ) ) {
			self::hint( __( 'This tab is for a variable product. Add its variations in the Variations tab, update the product, and they are listed here.', 'seosonar' ) );
			echo '</div>';
			return;
		}

		if ( ! Variants::enabled() ) {
			self::hint( __( 'Switched off. Switch it on to describe each variation of this product to search engines.', 'seosonar' ), $settings_url );
			echo '</div>';
			return;
		}

		Variants::reset();
		$model = Variants::model( $product );
		if ( null === $model ) {
			$count = count( (array) $product->get_children() );
			if ( $count > Variants::max_variations() ) {
				/* translators: 1: number of variations of the product, 2: the most that are read. */
				self::hint( sprintf( __( 'This product has %1$s variations, more than the %2$s that are described one by one: it stays one page with a price range.', 'seosonar' ), number_format_i18n( $count ), number_format_i18n( Variants::max_variations() ) ) );
			} else {
				self::hint( __( 'No published variation yet. Add them in the Variations tab, update the product, and they are listed here.', 'seosonar' ) );
			}
			echo '</div>';
			return;
		}

		/* translators: %s: number of variations. */
		self::hint( sprintf( _n( '%s variation is described to search engines, with its own price, stock, codes and image.', '%s variations are described to search engines, each with its own price, stock, codes and image.', count( $model['variations'] ), 'seosonar' ), number_format_i18n( count( $model['variations'] ) ) ) );

		if ( empty( $model['axes'] ) ) {
			self::hint( __( 'No attribute of this product is ticked "In titles" yet, so its variations keep the title of the product.', 'seosonar' ), $settings_url );
			echo '</div>';
			return;
		}

		$base = Context::for_object( 'post', (int) $product->get_id() );
		if ( null === $base ) {
			echo '</div>';
			return;
		}
		$overrides = Variants::overrides( (int) $product->get_id() );
		$own_pages = Variants::own_pages();

		echo '<p class="form-field nxp-variants-intro">' . esc_html__( 'One line per choice. The title and the description are made from the title of the product and the chosen values; type your own in a field to replace one. The title of the product itself is never changed.', 'seosonar' ) . '</p>';

		echo '<div class="nxp-variant-list">';
		$index = 0;
		foreach ( $model['groups'] as $key => $group ) {
			$page          = clone $base;
			$page->memo    = array();
			$page->variant = (string) $key;
			$resolved      = Resolver::resolve( $page );
			$typed         = isset( $overrides[ $key ] ) ? $overrides[ $key ] : array(
				'title'       => '',
				'description' => '',
			);
			$missing = Variants::missing( $product, $group );
			$url     = Variants::url( $product, $group );
			$name    = self::FIELD . '[' . $index . ']';
			$id      = 'nxp-variant-' . $index;

			echo '<div class="nxp-variant">';
			printf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( $name . '[key]' ), esc_attr( (string) $key ) );
			echo '<div class="nxp-variant-head"><strong>' . esc_html( Variants::label( $model, $group ) ) . '</strong> ';
			if ( empty( $missing ) && $own_pages ) {
				echo '<span class="nxp-variant-state is-good">' . esc_html__( 'Own page', 'seosonar' ) . '</span>';
			} elseif ( empty( $missing ) ) {
				echo '<span class="nxp-variant-state is-idle">' . esc_html__( 'Ready for its own page', 'seosonar' ) . '</span>';
			} else {
				echo '<span class="nxp-variant-state is-idle">' . esc_html__( 'On the product page', 'seosonar' ) . '</span>';
			}
			if ( '' !== $url ) {
				printf( ' <a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>', esc_url( $url ), esc_html__( 'Open', 'seosonar' ) );
			}
			echo '</div>';

			printf(
				'<p class="nxp-variant-field"><label for="%1$s-title">%2$s</label><input type="text" id="%1$s-title" name="%3$s" value="%4$s" placeholder="%5$s" maxlength="300" autocomplete="off" /></p>',
				esc_attr( $id ),
				esc_html__( 'SEO title', 'seosonar' ),
				esc_attr( $name . '[title]' ),
				esc_attr( $typed['title'] ),
				esc_attr( '' === $typed['title'] ? (string) $resolved['title']['value'] : '' )
			);
			printf(
				'<p class="nxp-variant-field"><label for="%1$s-description">%2$s</label><textarea id="%1$s-description" name="%3$s" rows="2" maxlength="1000" placeholder="%5$s">%4$s</textarea></p>',
				esc_attr( $id ),
				esc_html__( 'SEO description', 'seosonar' ),
				esc_attr( $name . '[description]' ),
				esc_textarea( $typed['description'] ),
				esc_attr( '' === $typed['description'] ? (string) $resolved['description']['value'] : '' )
			);

			if ( ! empty( $missing ) ) {
				/* translators: %s: what is missing, as a list. */
				echo '<p class="nxp-variant-note">' . esc_html( sprintf( __( 'No page of its own: %s.', 'seosonar' ), implode( '; ', self::reasons( $missing ) ) ) ) . '</p>';
			} elseif ( ! $own_pages ) {
				echo '<p class="nxp-variant-note">' . esc_html__( 'It has its own description and its own image. Switch on "Own Page for a Variation That Is Ready" in the settings to give it its own address.', 'seosonar' ) . '</p>';
			} else {
				echo '<p class="nxp-variant-note">' . esc_html__( 'Search engines are given this address as a page of its own, and the sitemap lists it.', 'seosonar' ) . '</p>';
			}
			echo '</div>';
			++$index;
		}
		echo '</div>';

		if ( ! empty( $model['truncated'] ) ) {
			/* translators: %s: number of choices listed. */
			self::hint( sprintf( __( 'Only the first %s choices are listed.', 'seosonar' ), number_format_i18n( Variants::MAX_GROUPS ) ) );
		}
		echo '</div>';
	}

	/**
	 * One line of explanation in the tab, with a link to the settings when given.
	 *
	 * @param string $text Text.
	 * @param string $url  Address of the settings, or empty.
	 */
	private static function hint( string $text, string $url = '' ): void {
		echo '<p class="form-field nxp-variants-hint">' . esc_html( $text );
		if ( '' !== $url ) {
			printf( ' <a href="%1$s">%2$s</a>', esc_url( $url ), esc_html__( 'Open the settings', 'seosonar' ) );
		}
		echo '</p>';
	}

	/**
	 * Saves the titles and descriptions typed in the list. WooCommerce
	 * calls this while it saves the product, after its own checks; the
	 * nonce of the tab and the right to edit the product are checked
	 * again here.
	 *
	 * @param mixed $product Product being saved.
	 */
	public static function save( $product ): void {
		if ( ! $product instanceof \WC_Product || ! $product->is_type( 'variable' ) ) {
			return;
		}
		if ( ! isset( $_POST[ Product_Codes::NONCE ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ Product_Codes::NONCE ] ) ), Product_Codes::ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', (int) $product->get_id() ) || ! \SEOsonar\Roles::box() || ! isset( $_POST[ self::FIELD ] ) || ! is_array( $_POST[ self::FIELD ] ) ) {
			return;
		}

		// Titles, descriptions and switches of the variants, all plain text: tags are removed from each value as it
		// is read (1.11.8); Variants::save_overrides() then cleans each by its kind.
		$rows = map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'wp_strip_all_tags' );
		Variants::save_overrides( $product, array_values( array_filter( (array) $rows, 'is_array' ) ) );
	}
}
