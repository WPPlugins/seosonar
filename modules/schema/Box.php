<?php
/**
 * Schema: its section in the SEO box of a page.
 *
 * @package SEOsonar
 */

namespace SEOsonar\Modules\Schema;

use SEOsonar\Admin\Item_Panel;
use SEOsonar\Resolver;
use SEOsonar\Context;

defined( 'ABSPATH' ) || exit;

/**
 * "Schema", folded like "Social preview": the default of the content
 * type, the schemas chosen for this page with their fields, or none.
 * Each schema says whether it is printed, and if not, what Google
 * still needs.
 */
final class Box {

	const FIELD = 'seosonar_schema';

	/**
	 * Prints the section, on the screen of a page (not of a category).
	 *
	 * @param mixed $object_type post or term.
	 * @param mixed $object_id   Object ID.
	 */
	public static function render( $object_type, $object_id ): void {
		if ( 'post' !== $object_type ) {
			return;
		}
		$post = get_post( (int) $object_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$data      = Data::get( (int) $post->ID );
		$offered   = Types::offered( (string) $post->post_type );
		$default   = Graph::default_item( (string) $post->post_type );
		$context   = Context::for_object( 'post', (int) $post->ID );
		$resolved  = null !== $context ? Resolver::resolve( $context ) : array();
		$url       = isset( $resolved['canonical']['value'] ) && '' !== $resolved['canonical']['value'] ? (string) $resolved['canonical']['value'] : (string) Resolver::public_url( (string) get_permalink( $post ) );
		$desc      = isset( $resolved['description']['value'] ) ? (string) $resolved['description']['value'] : '';
		$image     = null !== $context ? $context->main_image_id() : 0;
		$built     = Graph::page( $post, $url, $desc, $image, $data );
		$autos     = array(
			'title'       => \SEOsonar\Tokens::plain( get_the_title( $post ) ),
			'description' => $desc,
			'author'      => (string) get_the_author_meta( 'display_name', (int) $post->post_author ),
			'owner'       => \SEOsonar\Identity::name(),
			'url'         => $url,
		);
		$default_label = '';
		if ( null !== $default ) {
			$type          = Types::get( $default['type'] );
			$default_label = '' !== $default['subtype'] && isset( $type['subtypes'][ $default['subtype'] ] ) ? (string) $type['subtypes'][ $default['subtype'] ] : (string) $type['label'];
		}

		// The line under the name of the section: what applies now.
		if ( 'none' === $data['mode'] ) {
			$state = __( 'None on this page', 'seosonar' );
		} elseif ( empty( $built ) ) {
			$state = __( 'None', 'seosonar' );
		} else {
			$state = implode( ', ', array_column( $built, 'label' ) ) . ( 'default' === $data['mode'] ? ' · ' . __( 'default of this content type', 'seosonar' ) : '' );
		}

		echo '<details class="nxp-fold nxs-schema" data-nxs-schema>';
		echo wp_kses( Item_Panel::fold_head( 'schema', __( 'Schema', 'seosonar' ), $state ), \SEOsonar\Kses::admin() );
		echo '<div class="nxp-fold-body">';
		echo '<p class="description nxs-intro">' . esc_html__( 'Structured data tells Google what this page is about (an article, a question list, an event…) and can earn it a richer result. Write here only what the page itself shows.', 'seosonar' ) . '</p>';

		echo '<fieldset class="nxs-modes"><legend class="screen-reader-text">' . esc_html__( 'Schema of this page', 'seosonar' ) . '</legend>';
		$modes = array(
			/* translators: %s: name of a schema type, such as "Blog post". */
			'default' => null !== $default ? sprintf( __( 'As set for this content type: %s', 'seosonar' ), $default_label ) : __( 'As set for this content type: none', 'seosonar' ),
			'custom'  => __( 'Chosen for this page', 'seosonar' ),
			'none'    => __( 'None', 'seosonar' ),
		);
		foreach ( $modes as $mode => $label ) {
			printf( '<label class="nxs-mode"><input type="radio" name="%1$s[mode]" value="%2$s"%3$s data-nxs-mode /> %4$s</label>', esc_attr( self::FIELD ), esc_attr( $mode ), checked( $data['mode'], $mode, false ), esc_html( $label ) );
		}
		echo '</fieldset>';

		// Switching to "chosen for this page" starts from the default, so that adding a FAQ to a post keeps its article.
		echo '<div class="nxs-custom" data-nxs-custom' . ( null !== $default ? ' data-nxs-start="' . esc_attr( $default['type'] ) . '" data-nxs-start-sub="' . esc_attr( $default['subtype'] ) . '"' : '' ) . ( 'custom' === $data['mode'] ? '' : ' hidden' ) . '><div class="nxs-items" data-nxs-items>';
		foreach ( 'custom' === $data['mode'] ? $data['items'] : array() as $index => $item ) {
			self::card( $item, (string) $index, $autos, $built[ $index ]['missing'] ?? null );
		}
		echo '</div>';
		echo '<div class="nxs-add" data-nxs-adder' . ( 'custom' === $data['mode'] && count( $data['items'] ) >= Types::MAX_ITEMS ? ' hidden' : '' ) . '><label class="screen-reader-text" for="nxs-new-type">' . esc_html__( 'Type of schema to add', 'seosonar' ) . '</label><select id="nxs-new-type" data-nxs-type>';
		foreach ( $offered as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		/* translators: %s: most schemas on one page. */
		echo '</select> <button type="button" class="button" data-nxs-add>' . esc_html__( 'Add this schema', 'seosonar' ) . '</button><span class="description">' . esc_html( sprintf( __( 'Up to %s on one page.', 'seosonar' ), number_format_i18n( Types::MAX_ITEMS ) ) ) . '</span></div>';
		foreach ( array_keys( $offered ) as $key ) {
			echo '<template data-nxs-template="' . esc_attr( $key ) . '">';
			self::card(
				array(
					'type'    => $key,
					'subtype' => '',
					'fields'  => array(),
				),
				'__i__',
				$autos,
				null
			);
			echo '</template>';
		}
		echo '</div>';

		// What the page carries now, as saved.
		$printed = array_values( array_filter( $built, static function ( $schema ) {
			return empty( $schema['missing'] );
		} ) );
		echo '<div class="nxs-now">';
		if ( ! empty( $printed ) && 'publish' === $post->post_status ) {
			echo '<a class="button-link" href="' . esc_url( 'https://search.google.com/test/rich-results?url=' . rawurlencode( $url ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Test this page with Google', 'seosonar' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'seosonar' ) . '</span></a>';
		}
		if ( ! empty( $printed ) ) {
			echo '<details class="nxs-code"><summary>' . esc_html__( 'See the code, as saved', 'seosonar' ) . '</summary><pre>' . esc_html( (string) wp_json_encode( count( $printed ) > 1 ? array_column( $printed, 'node' ) : $printed[0]['node'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . '</pre></details>';
		}
		if ( 'default' === $data['mode'] ) {
			foreach ( $built as $schema ) {
				if ( ! empty( $schema['missing'] ) ) {
					/* translators: 1: name of the schema, 2: list of fields. */
					echo '<p class="nxs-missing">' . esc_html( sprintf( __( '%1$s is not printed: Google needs %2$s. Choose it for this page to fill it in.', 'seosonar' ), $schema['label'], wp_sprintf_l( '%l', $schema['missing'] ) ) ) . '</p>';
				}
			}
		}
		echo '</div>';
		echo '</div></details>';
	}

	/**
	 * One schema: its name, its kind, its fields.
	 *
	 * @param array      $item    Item: type, subtype, fields.
	 * @param string     $index   Its place in the list, or __i__ in a template.
	 * @param array      $autos   What fills empty fields, shown as a hint.
	 * @param array|null $missing What Google still needs; null when not known yet.
	 */
	private static function card( array $item, string $index, array $autos, ?array $missing ): void {
		$type = Types::get( $item['type'] );
		if ( null === $type ) {
			return;
		}
		$base = self::FIELD . '[items][' . $index . ']';
		echo '<div class="nxs-item" data-nxs-item>';
		echo '<div class="nxs-item-head"><strong>' . esc_html( (string) $type['label'] ) . '</strong>';
		echo '<input type="hidden" name="' . esc_attr( $base . '[type]' ) . '" value="' . esc_attr( (string) $item['type'] ) . '" />';
		if ( ! empty( $type['subtypes'] ) ) {
			echo ' <label class="screen-reader-text" for="' . esc_attr( 'nxs-' . $index . '-subtype' ) . '">' . esc_html__( 'Kind', 'seosonar' ) . '</label><select id="' . esc_attr( 'nxs-' . $index . '-subtype' ) . '" name="' . esc_attr( $base . '[subtype]' ) . '">';
			foreach ( $type['subtypes'] as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '"' . selected( $item['subtype'], $key, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
		}
		echo '<button type="button" class="button-link nxs-remove" data-nxs-remove>' . esc_html__( 'Remove', 'seosonar' ) . '</button></div>';
		if ( ! empty( $type['help'] ) ) {
			echo '<p class="description">' . esc_html( (string) $type['help'] ) . '</p>';
		}
		if ( null !== $missing ) {
			echo empty( $missing )
				? '<p class="nxs-state is-good">' . esc_html__( 'Printed on the page.', 'seosonar' ) . '</p>'
				/* translators: %s: list of fields. */
				: '<p class="nxs-state is-warn">' . esc_html( sprintf( __( 'Not printed yet: Google needs %s.', 'seosonar' ), wp_sprintf_l( '%l', $missing ) ) ) . '</p>';
		}
		$required = isset( $type['required'] ) && is_array( $type['required'] ) ? $type['required'] : array();
		echo '<div class="nxs-fields">';
		foreach ( $type['fields'] as $field ) {
			self::field( $field, $base . '[fields]', 'nxs-' . $index . '-' . $field['key'], $item['fields'][ $field['key'] ] ?? '', $autos, in_array( $field['key'], $required, true ) );
		}
		echo '</div></div>';
	}

	/**
	 * One field.
	 *
	 * @param array        $field    Description of the field.
	 * @param string       $name     Name of its group.
	 * @param string       $id       ID of the control.
	 * @param string|array $value    Stored value.
	 * @param array        $autos    What fills empty fields.
	 * @param bool         $required Whether Google needs it.
	 */
	private static function field( array $field, string $name, string $id, $value, array $autos, bool $required ): void {
		$kind  = (string) $field['kind'];
		$name .= '[' . $field['key'] . ']';
		$wide  = in_array( $kind, array( 'textarea', 'lines', 'list' ), true );
		echo '<div class="nxs-field' . ( $wide ? ' is-wide' : '' ) . '">';
		if ( 'check' !== $kind ) {
			echo '<label class="nxs-label" for="' . esc_attr( $id ) . '">' . esc_html( (string) $field['label'] ) . ( $required ? ' <span class="nxs-need">' . esc_html__( 'needed by Google', 'seosonar' ) . '</span>' : '' ) . '</label>';
		}
		$hint = '';
		if ( isset( $field['auto'] ) ) {
			$from = array(
				'image'     => __( 'Empty: the main image of the page.', 'seosonar' ),
				'published' => __( 'Empty: the date the page was published.', 'seosonar' ),
				'modified'  => __( 'Empty: the date the page was last changed.', 'seosonar' ),
				'url'       => __( 'Empty: the address of this page.', 'seosonar' ),
				'home'      => __( 'Empty: the address of the site.', 'seosonar' ),
			);
			$hint = $from[ $field['auto'] ] ?? '';
		}
		$placeholder = isset( $field['auto'], $autos[ $field['auto'] ] ) ? mb_substr( (string) $autos[ $field['auto'] ], 0, 120 ) : '';

		switch ( $kind ) {
			case 'textarea':
				echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="3" placeholder="' . esc_attr( $placeholder ) . '">' . esc_textarea( is_string( $value ) ? $value : '' ) . '</textarea>';
				break;
			case 'lines':
				echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="4">' . esc_textarea( is_array( $value ) ? implode( "\n", $value ) : '' ) . '</textarea>';
				break;
			case 'select':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"><option value="">' . esc_html__( '—', 'seosonar' ) . '</option>';
				foreach ( $field['options'] as $key => $label ) {
					echo '<option value="' . esc_attr( (string) $key ) . '"' . selected( (string) $value, (string) $key, false ) . '>' . esc_html( (string) $label ) . '</option>';
				}
				echo '</select>';
				break;
			case 'check':
				echo '<label class="nxs-check"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( '1', $value, false ) . ' /> ' . esc_html( (string) $field['label'] ) . '</label>';
				break;
			case 'image':
				$own = is_string( $value ) ? absint( $value ) : 0;
				$src = $own > 0 ? wp_get_attachment_image_url( $own, 'thumbnail' ) : '';
				echo '<div class="nxp-media nxs-media" data-nxp-media><img data-nxp-media-preview alt="" src="' . esc_url( is_string( $src ) ? $src : '' ) . '"' . ( is_string( $src ) && '' !== $src ? '' : ' hidden' ) . ' />';
				echo '<input type="hidden" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $own > 0 ? (string) $own : '' ) . '" data-nxp-media-id />';
				echo '<button type="button" class="button" data-nxp-media-choose data-title="' . esc_attr( (string) $field['label'] ) . '" data-button="' . esc_attr__( 'Use this image', 'seosonar' ) . '">' . esc_html__( 'Choose an image', 'seosonar' ) . '</button> ';
				echo '<button type="button" class="button-link nxp-media-remove" data-nxp-media-remove' . ( $own > 0 ? '' : ' hidden' ) . '>' . esc_html__( 'Remove', 'seosonar' ) . '</button></div>';
				break;
			case 'list':
				// A new list opens on one empty row, ready to be written.
				$rows = is_array( $value ) && ! empty( $value ) ? $value : array( array() );
				echo '<div class="nxs-list" data-nxs-list id="' . esc_attr( $id ) . '">';
				foreach ( $rows as $row_index => $row ) {
					self::row( $field, $name, $id, (string) $row_index, is_array( $row ) ? $row : array() );
				}
				echo '<template data-nxs-row>';
				self::row( $field, $name, $id, '__j__', array() );
				echo '</template>';
				echo '<button type="button" class="button button-small" data-nxs-add-row>' . esc_html( isset( $field['add'] ) ? (string) $field['add'] : __( '+ Add', 'seosonar' ) ) . '</button></div>';
				break;
			default:
				$types = array(
					'url'      => 'url',
					'email'    => 'email',
					'tel'      => 'tel',
					'date'     => 'date',
					'datetime' => 'datetime-local',
					'time'     => 'time',
					'duration' => 'number',
				);
				$input = $types[ $kind ] ?? 'text';
				echo '<input type="' . esc_attr( $input ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_string( $value ) ? $value : '' ) . '" placeholder="' . esc_attr( $placeholder ) . '"' . ( isset( $field['max'] ) ? ' maxlength="' . esc_attr( (string) (int) $field['max'] ) . '"' : '' ) . ( 'number' === $kind ? ' inputmode="decimal"' : ( 'duration' === $kind ? ' min="1" step="1"' : '' ) ) . ' />';
		}
		$help = trim( $hint . ' ' . ( isset( $field['help'] ) ? (string) $field['help'] : '' ) );
		if ( '' !== $help && 'check' !== $kind ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * One row of a list: a question and its answer, a step…
	 *
	 * @param array  $field Description of the list.
	 * @param string $name  Name of the list.
	 * @param string $id    ID of the list.
	 * @param string $index Place of the row, or __j__ in a template.
	 * @param array  $row   Stored values.
	 */
	private static function row( array $field, string $name, string $id, string $index, array $row ): void {
		echo '<div class="nxs-row" data-nxs-row-item>';
		foreach ( $field['fields'] as $sub ) {
			self::field( $sub, $name . '[' . $index . ']', $id . '-' . $index . '-' . $sub['key'], $row[ $sub['key'] ] ?? '', array(), false );
		}
		echo '<button type="button" class="button-link nxs-remove" data-nxs-remove-row>' . esc_html__( 'Remove', 'seosonar' ) . '</button></div>';
	}

	/**
	 * Saves the section with the page.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function save( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST[ self::FIELD ], $_POST[ Item_Panel::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ Item_Panel::NONCE_NAME ] ) ), Item_Panel::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || ! \SEOsonar\Roles::box() ) {
			return;
		}
		// The fields of the structured data are plain text (names, dates, addresses, numbers): tags are removed from
		// each value as it is read (1.11.8); Data::sanitize() then cleans each by its kind.
		$raw = is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'wp_strip_all_tags' ) : array();
		Data::save( $post_id, $raw );
	}
}
