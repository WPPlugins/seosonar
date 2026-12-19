<?php
/**
 * What the plugin may print: the lists given to wp_kses() where markup built by a helper is echoed (1.11.6).
 *
 * Every helper of the plugin escapes each value where it builds its markup. Since 1.11.6 the markup is also
 * passed through wp_kses() at the very moment it is printed, with the lists below, so that nothing but the tags
 * and attributes the screens really use can ever reach the page, whatever a helper is changed to return later.
 *
 * @package SEOsonar
 */

namespace SEOsonar;

defined( 'ABSPATH' ) || exit;

/**
 * Allowed tags and attributes.
 */
final class Kses {

	/**
	 * The list for the admin screens, built once.
	 *
	 * @var array|null
	 */
	private static $admin = null;

	/**
	 * Attributes any tag of the screens may carry. No event handler (onclick…) is in the list: scripts are files.
	 *
	 * @return array
	 */
	private static function common(): array {
		return array(
			'class'            => true,
			'id'               => true,
			'style'            => true,
			'title'            => true,
			'role'             => true,
			'hidden'           => true,
			'tabindex'         => true,
			'lang'             => true,
			'dir'              => true,
			'data-*'           => true,
			'aria-checked'     => true,
			'aria-controls'    => true,
			'aria-current'     => true,
			'aria-describedby' => true,
			'aria-expanded'    => true,
			'aria-hidden'      => true,
			'aria-label'       => true,
			'aria-labelledby'  => true,
			'aria-live'        => true,
			'aria-pressed'     => true,
			'aria-selected'    => true,
			'aria-valuemax'    => true,
			'aria-valuemin'    => true,
			'aria-valuenow'    => true,
		);
	}

	/**
	 * Tags and attributes of the admin screens: text, tables, forms and the small drawings (SVG).
	 *
	 * @return array Allowed HTML, for wp_kses().
	 */
	public static function admin(): array {
		if ( null !== self::$admin ) {
			return self::$admin;
		}
		$common = self::common();
		$plain  = array( 'div', 'span', 'p', 'strong', 'b', 'em', 'i', 'small', 'code', 'pre', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'section', 'header', 'nav', 'aside', 'article', 'figure', 'figcaption', 'summary', 'legend', 'thead', 'tbody', 'tfoot', 'tr', 'caption', 'datalist' );
		$tags   = array_fill_keys( $plain, $common );

		$tags['a']        = $common + array(
			'href'     => true,
			'target'   => true,
			'rel'      => true,
			'download' => true,
			'hreflang' => true,
		);
		$tags['img']      = $common + array(
			'src'      => true,
			'alt'      => true,
			'width'    => true,
			'height'   => true,
			'loading'  => true,
			'decoding' => true,
		);
		$tags['time']     = $common + array( 'datetime' => true );
		$tags['details']  = $common + array( 'open' => true );
		$tags['table']    = $common;
		$tags['th']       = $common + array(
			'scope'   => true,
			'colspan' => true,
			'rowspan' => true,
		);
		$tags['td']       = $common + array(
			'colspan' => true,
			'rowspan' => true,
		);
		$tags['form']     = $common + array(
			'action'     => true,
			'method'     => true,
			'enctype'    => true,
			'novalidate' => true,
		);
		$tags['fieldset'] = $common + array( 'disabled' => true );
		$tags['label']    = $common + array( 'for' => true );
		$tags['input']    = $common + array(
			'type'              => true,
			'name'              => true,
			'value'             => true,
			'checked'           => true,
			'disabled'          => true,
			'readonly'          => true,
			'required'          => true,
			'placeholder'       => true,
			'min'               => true,
			'max'               => true,
			'step'              => true,
			'maxlength'         => true,
			'size'              => true,
			'pattern'           => true,
			'accept'            => true,
			'list'              => true,
			'autocomplete'      => true,
			'inputmode'         => true,
			'spellcheck'        => true,
			'aria-autocomplete' => true,
		);
		$tags['textarea'] = $common + array(
			'name'         => true,
			'rows'         => true,
			'cols'         => true,
			'wrap'         => true,
			'disabled'     => true,
			'readonly'     => true,
			'required'     => true,
			'placeholder'  => true,
			'maxlength'    => true,
			'spellcheck'   => true,
			'autocomplete' => true,
		);
		$tags['select']   = $common + array(
			'name'     => true,
			'disabled' => true,
			'required' => true,
			'multiple' => true,
			'size'     => true,
		);
		$tags['option']   = $common + array(
			'value'    => true,
			'selected' => true,
			'disabled' => true,
			'label'    => true,
		);
		$tags['optgroup'] = $common + array(
			'label'    => true,
			'disabled' => true,
		);
		$tags['button']   = $common + array(
			'type'     => true,
			'name'     => true,
			'value'    => true,
			'disabled' => true,
			'form'     => true,
		);
		// The preview of a report: a sandboxed frame that holds the e-mail as text of an attribute, never a remote page.
		$tags['iframe'] = $common + array(
			'sandbox' => true,
			'srcdoc'  => true,
		);

		self::$admin = $tags + self::svg();
		return self::$admin;
	}

	/**
	 * Tags and attributes of the drawings the plugin makes itself: icons, rings, curves. Attribute names are in
	 * lower case, as wp_kses() compares them.
	 *
	 * @return array Allowed HTML, for wp_kses().
	 */
	public static function svg(): array {
		$shape = array(
			'class'             => true,
			'id'                => true,
			'style'             => true,
			'data-*'            => true,
			'fill'              => true,
			'fill-opacity'      => true,
			'fill-rule'         => true,
			'clip-rule'         => true,
			'stroke'            => true,
			'stroke-width'      => true,
			'stroke-linecap'    => true,
			'stroke-linejoin'   => true,
			'stroke-dasharray'  => true,
			'stroke-dashoffset' => true,
			'stroke-opacity'    => true,
			'opacity'           => true,
			'transform'         => true,
			'pathlength'        => true,
		);
		return array(
			'svg'            => $shape + array(
				'xmlns'               => true,
				'viewbox'             => true,
				'width'               => true,
				'height'              => true,
				'role'                => true,
				'focusable'           => true,
				'preserveaspectratio' => true,
				'aria-hidden'         => true,
				'aria-label'          => true,
				'aria-labelledby'     => true,
			),
			'g'              => $shape,
			'title'          => array( 'id' => true ),
			'defs'           => array(),
			'path'           => $shape + array( 'd' => true ),
			'circle'         => $shape + array(
				'cx' => true,
				'cy' => true,
				'r'  => true,
			),
			'rect'           => $shape + array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'ry'     => true,
			),
			'line'           => $shape + array(
				'x1' => true,
				'y1' => true,
				'x2' => true,
				'y2' => true,
			),
			'polyline'       => $shape + array( 'points' => true ),
			'polygon'        => $shape + array( 'points' => true ),
			'text'           => $shape + array(
				'x'           => true,
				'y'           => true,
				'dx'          => true,
				'dy'          => true,
				'text-anchor' => true,
				'font-size'   => true,
			),
			'lineargradient' => array(
				'id'            => true,
				'x1'            => true,
				'y1'            => true,
				'x2'            => true,
				'y2'            => true,
				'gradientunits' => true,
			),
			'stop'           => array(
				'offset'       => true,
				'stop-color'   => true,
				'stop-opacity' => true,
			),
		);
	}

	/**
	 * Tags and attributes of the breadcrumb trail printed on the site: a navigation, a list, links.
	 *
	 * @return array Allowed HTML, for wp_kses().
	 */
	public static function trail(): array {
		$common = array(
			'class'        => true,
			'id'           => true,
			'aria-label'   => true,
			'aria-current' => true,
			'aria-hidden'  => true,
		);
		return array(
			'nav'  => $common,
			'ol'   => $common,
			'ul'   => $common,
			'li'   => $common,
			'span' => $common,
			'a'    => $common + array(
				'href' => true,
				'rel'  => true,
			),
		);
	}
}
