/* SEOsonar in the front editor of WPBakery Page Builder: a button in WPBakery's top bar opens the SEO panel, the panel
   reads the page as the editor holds it, saved or not, and it is saved when the page is. Measured with WPBakery 8.0
   (18/11/2026): the editor keeps the page as a list of blocks (vc.shortcodes), tells its listeners "shortcodes" when one
   changes, and saves with a request of its own, "vc_save", that carries nothing of the panel. */
( function () {
	'use strict';

	var config = window.seosonarWpbakery;
	var MAX_TEXT = 400000;
	var drawer, form, foot, isOpen = false, touched = false, lastFocus = null;

	if ( ! config || ! config.id ) {
		return;
	}

	/* What the editor holds right now: the panel asks here (assets/admin.js, editorText). Until the editor has read
	   the page, it holds nothing: the panel then keeps the saved state, and never takes "nothing yet" for an empty page. */
	window.seosonarEditorSource = function () {
		var out = {};
		var vc = window.vc;
		var content;
		if ( ! vc || true !== vc.loaded || ! vc.builder || 'function' !== typeof vc.builder.getContent ) {
			return out;
		}
		try {
			content = vc.builder.getContent();
		} catch ( error ) {
			return out;
		}
		// A page too long to be sent while it is edited: the checks then show the saved state.
		if ( 'string' === typeof content && content.length <= MAX_TEXT ) {
			out.content = content;
		}
		if ( 'string' === typeof vc.title && '' !== vc.title ) {
			out.title = vc.title;
		}
		return out;
	};

	function buttons() {
		return document.querySelectorAll( '[data-nxw-open]' );
	}

	function place() {
		var bar = document.getElementById( 'vc_navbar' );
		var height = bar ? Math.round( bar.getBoundingClientRect().bottom ) : 0;
		drawer.style.top = ( height > 0 && height < 240 ? height : 0 ) + 'px';
	}

	function open( state ) {
		if ( ! drawer || state === isOpen ) {
			return;
		}
		isOpen = state;
		buttons().forEach( function ( button ) {
			button.setAttribute( 'aria-expanded', state ? 'true' : 'false' );
			button.classList.toggle( 'is-open', state );
		} );
		if ( state ) {
			lastFocus = document.activeElement;
			place();
			drawer.hidden = false;
			drawer.querySelector( '[data-nxw-close]' ).focus();
			// The panel catches up with the editor.
			try {
				document.dispatchEvent( new CustomEvent( 'seosonar:changed' ) );
			} catch ( error ) {
				// An old browser: the panel shows the saved state.
			}
		} else {
			drawer.hidden = true;
			if ( lastFocus && lastFocus.focus && document.body.contains( lastFocus ) ) {
				lastFocus.focus();
			}
		}
	}

	/* The SEO score of the page as the panel shows it right now, on the button: a small dot, green, orange or red. */
	function dot() {
		var node = document.querySelector( '#seosonar-wpbakery [data-nxp-score="seo"]' );
		var found = '';
		if ( node ) {
			[ 'good', 'warn', 'bad' ].forEach( function ( state ) {
				if ( node.classList.contains( 'is-' + state ) ) {
					found = state;
				}
			} );
		}
		document.querySelectorAll( '[data-nxw-dot]' ).forEach( function ( one ) {
			one.className = 'nxw-dot' + ( found ? ' is-' + found : '' );
		} );
	}

	function failed( message ) {
		var text = message || config.text.failed;
		foot.textContent = text;
		foot.classList.add( 'is-error' );
		open( true );
		try {
			window.vc.showMessage( text, 'error' );
		} catch ( error ) {
			// The panel itself says it.
		}
	}

	/* A field of the panel changed: WPBakery is told the page has something to save, as for any change of the page. */
	function touch() {
		touched = true;
		try {
			window.vc.setDataChanged();
		} catch ( error ) {
			// The panel is still saved with the next save.
		}
	}

	/* WPBakery saved the page with a request of its own: the panel follows with its fields. */
	function save() {
		var body, wasTouched = touched;
		if ( ! form || ! window.fetch || ! window.FormData ) {
			return;
		}
		body = new window.FormData( form );
		body.append( 'action', config.action );
		body.append( 'post_id', String( config.id ) );
		body.append( 'touched', wasTouched ? '1' : '0' );
		touched = false;
		window.fetch( config.url, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
			return response.text();
		} ).then( function ( raw ) {
			var json = null;
			try {
				json = JSON.parse( raw );
			} catch ( error ) {
				json = null;
			}
			if ( json && true === json.success ) {
				foot.classList.remove( 'is-error' );
				foot.textContent = foot.getAttribute( 'data-nxw-text' );
				return;
			}
			touched = touched || wasTouched;
			if ( touched ) {
				touch();
			}
			failed( json && json.data && json.data.message ? String( json.data.message ) : '' );
		} ).catch( function () {
			touched = touched || wasTouched;
			if ( touched ) {
				touch();
			}
			failed( '' );
		} );
	}

	/* Whether a finished request is WPBakery's save of this page, and went well. */
	function isSave( xhr, settings ) {
		var data = settings && 'string' === typeof settings.data ? settings.data : '';
		var answer;
		if ( ! /(^|&)action=vc_save(&|$)/.test( data ) || ! new RegExp( '(^|&)post_id=' + Number( config.id ) + '(&|$)' ).test( data ) ) {
			return false;
		}
		try {
			answer = JSON.parse( xhr.responseText );
		} catch ( error ) {
			return false;
		}
		return !! answer && true === answer.success;
	}

	function start() {
		drawer = document.getElementById( 'seosonar-wpbakery' );
		form   = drawer ? drawer.querySelector( '[data-nxw-form]' ) : null;
		foot   = drawer ? drawer.querySelector( '[data-nxw-foot]' ) : null;
		if ( ! drawer || ! form || ! foot ) {
			return;
		}
		foot.setAttribute( 'data-nxw-text', foot.textContent );
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
		} );
		form.addEventListener( 'input', touch );
		form.addEventListener( 'change', touch );
		// The two copies of the button (the bar, and the "More" menu of narrow screens).
		document.addEventListener( 'click', function ( event ) {
			var button = event.target && event.target.closest ? event.target.closest( '[data-nxw-open]' ) : null;
			if ( button ) {
				event.preventDefault();
				open( ! isOpen );
			}
		} );
		drawer.querySelector( '[data-nxw-close]' ).addEventListener( 'click', function () {
			open( false );
		} );
		drawer.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				event.stopPropagation();
				open( false );
			}
		} );
		window.addEventListener( 'resize', function () {
			if ( isOpen ) {
				place();
			}
		} );
		document.addEventListener( 'seosonar-score', dot );
		dot();
		if ( window.jQuery ) {
			window.jQuery( document ).on( 'ajaxSuccess', function ( event, xhr, settings ) {
				if ( isSave( xhr, settings ) ) {
					save();
				}
			} );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
