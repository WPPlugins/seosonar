/**
 * Block-editor sidebar: the whole SEOsonar box, shown in a panel that opens
 * from the top bar (like a pro SEO plugin), so the page content stays visible.
 *
 * It is the real box, moved into the sidebar — every option, every live score,
 * exactly as at the bottom of the screen. While it is in the sidebar it is out
 * of the post form, so the normal save does nothing (your reader needs the
 * fields and finds none); a background save sends the same fields through the
 * same reader and the same store instead. Close the sidebar and the box goes
 * back to the bottom and saves the normal way. Nothing about the data changes.
 */
( function () {
	var wp = window.wp;
	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.data || ! ( wp.editPost || wp.editor ) ) {
		return;
	}
	var el = wp.element.createElement;
	var useRef = wp.element.useRef;
	var useEffect = wp.element.useEffect;
	var Fragment = wp.element.Fragment;
	var host = wp.editPost || wp.editor;
	var PluginSidebar = host.PluginSidebar;
	var PluginSidebarMoreMenuItem = host.PluginSidebarMoreMenuItem;
	if ( ! PluginSidebar ) {
		return;
	}

	// Where the box lives and whether it is in the sidebar now.
	var moved = { panel: null, home: null };

	function box() {
		return document.getElementById( 'seosonar' );
	}

	// Editing a field in the sidebar happens outside the post form, so the editor
	// would not know the page changed and would leave Save greyed out. This tells
	// it the page changed (through a tiny registered field), so Save lights up; the
	// background save below then stores the SEO data when the page is saved.
	function markDirty() {
		var dispatch = wp.data.dispatch( 'core/editor' );
		if ( dispatch && dispatch.editPost ) {
			dispatch.editPost( { meta: { _seosonar_touch: String( Date.now() ) } } );
		}
	}

	// The panel of the box, shown in the sidebar.
	function Body() {
		var ref = useRef( null );
		useEffect( function () {
			var b = box();
			var panel = b ? b.querySelector( '.seosonar-panel' ) : null;
			if ( ! panel || ! ref.current ) {
				return;
			}
			moved.panel = panel;
			moved.home = panel.parentNode;
			ref.current.appendChild( panel );
			if ( b ) {
				b.setAttribute( 'data-nxp-in-sidebar', '1' );
			}
			// Light up Save when a field here is edited (debounced so it is not
			// called on every keystroke).
			var timer = null;
			var onInput = function () {
				if ( timer ) {
					return;
				}
				timer = window.setTimeout( function () {
					timer = null;
					markDirty();
				}, 200 );
			};
			panel.addEventListener( 'input', onInput );
			panel.addEventListener( 'change', onInput );
			return function () {
				panel.removeEventListener( 'input', onInput );
				panel.removeEventListener( 'change', onInput );
				if ( timer ) {
					window.clearTimeout( timer );
				}
				if ( moved.home && moved.panel ) {
					moved.home.appendChild( moved.panel );
				}
				moved.panel = null;
				moved.home = null;
				if ( b ) {
					b.removeAttribute( 'data-nxp-in-sidebar' );
				}
			};
		}, [] );
		return el( 'div', { className: 'seosonar-sb', ref: ref } );
	}

	// A background save, only while the box is in the sidebar (otherwise the
	// normal form save handles it, so nothing is sent twice).
	function sendSave() {
		var b = box();
		if ( ! b || ! moved.panel || ! b.getAttribute( 'data-nxp-in-sidebar' ) ) {
			return;
		}
		var editor = wp.data.select( 'core/editor' );
		var id = editor && editor.getCurrentPostId ? editor.getCurrentPostId() : 0;
		if ( ! id ) {
			return;
		}
		var form = new window.FormData();
		moved.panel.querySelectorAll( 'input[name], textarea[name], select[name]' ).forEach( function ( node ) {
			if ( 'checkbox' === node.type || 'radio' === node.type ) {
				if ( node.checked ) {
					form.append( node.name, node.value );
				}
			} else {
				form.append( node.name, node.value );
			}
		} );
		var nonce = b.querySelector( 'input[name="seosonar_item_nonce"]' );
		if ( nonce ) {
			form.append( 'seosonar_item_nonce', nonce.value );
		}
		form.append( 'action', 'seosonar_save_item' );
		form.append( 'object_type', 'post' );
		form.append( 'object_id', String( id ) );
		var url = window.ajaxurl || ( wp.ajax && wp.ajax.settings && wp.ajax.settings.url ) || '/wp-admin/admin-ajax.php';
		try {
			window.fetch( url, { method: 'POST', body: form, credentials: 'same-origin', keepalive: true } );
		} catch ( error ) {
			// Nothing to do: on the next save it is sent again.
		}
	}

	// Fires the background save once each time the post starts saving.
	( function watchSave() {
		if ( ! wp.data.subscribe ) {
			return;
		}
		var saving = false;
		wp.data.subscribe( function () {
			var editor = wp.data.select( 'core/editor' );
			if ( ! editor || ! editor.isSavingPost ) {
				return;
			}
			var now = editor.isSavingPost() && ! editor.isAutosavingPost();
			if ( now && ! saving ) {
				sendSave();
			}
			saving = now;
		} );
	} )();

	// The logo as a real SVG element (markup passed from PHP), so every place that
	// shows it draws a true icon — unlike a CSS-background span, which the Panels
	// menu does not reliably style, leaving the row with no logo.
	var ICON = ( window.SEOsonarSidebar && window.SEOsonarSidebar.icon ) || '';
	function logo() {
		return el( 'span', { className: 'seosonar-sb-mark', 'aria-hidden': 'true', dangerouslySetInnerHTML: { __html: ICON } } );
	}

	// The icon and the name together, so the top-bar button reads like a pro
	// plugin's. The name is hidden in the sidebar header, where the title says it.
	function brand() {
		return el(
			'span',
			{ className: 'seosonar-sb-brand' },
			logo(),
			el( 'span', { className: 'seosonar-sb-name' }, 'SEOsonar' )
		);
	}

	wp.plugins.registerPlugin( 'seosonar-sidebar', {
		render: function () {
			if ( ! box() ) {
				return null;
			}
			// The sidebar is live and the box is on this screen: the classic box at
			// the bottom is hidden by CSS from here on, so the page is not doubled.
			document.body.classList.add( 'seosonar-has-sidebar' );
			return el(
				Fragment,
				null,
				PluginSidebarMoreMenuItem && el( PluginSidebarMoreMenuItem, { target: 'seosonar-sidebar', icon: logo() }, 'SEOsonar' ),
				el( PluginSidebar, { name: 'seosonar-sidebar', title: 'SEOsonar', icon: brand() }, el( Body, null ) )
			);
		},
	} );
} )();
