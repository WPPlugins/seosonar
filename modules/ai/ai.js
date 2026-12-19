/* SEOsonar, AI generator. Loaded on edit screens and on the module's settings screen, while the module is on. */
( function () {
	'use strict';

	function post( url, fields ) {
		var body = new FormData();
		Object.keys( fields ).forEach( function ( key ) {
			body.append( key, fields[ key ] );
		} );
		return window.fetch( url, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
			return response.text();
		} ).then( function ( raw ) {
			try {
				return JSON.parse( raw );
			} catch ( error ) {
				return null;
			}
		} );
	}

	/* Puts a suggestion where it belongs. The page is saved by its owner, not here. */
	function use( panel, key, text ) {
		var names = { title: 'seosonar[title]', description: 'seosonar[description]', keyphrase: 'seosonar[keyphrase]', social_title: 'seosonar[social_title]', social_description: 'seosonar[social_description]' };
		var field, editor;
		if ( names[ key ] ) {
			field = panel.querySelector( '[name="' + names[ key ] + '"]' );
			if ( ! field ) {
				return false;
			}
			field.value = text;
			field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			return true;
		}
		if ( 'short_description' !== key ) {
			return false;
		}
		// The short description of a product is its excerpt.
		try {
			if ( window.wp && window.wp.data && window.wp.data.dispatch && window.wp.data.select && window.wp.data.select( 'core/editor' ) && window.wp.data.select( 'core/editor' ).getCurrentPostId && window.wp.data.select( 'core/editor' ).getCurrentPostId() ) {
				window.wp.data.dispatch( 'core/editor' ).editPost( { excerpt: text } );
				return true;
			}
		} catch ( error ) {
			// Not the block editor: the classic field below.
		}
		field  = document.getElementById( 'excerpt' );
		editor = window.tinymce && window.tinymce.get ? window.tinymce.get( 'excerpt' ) : null;
		if ( editor && ! editor.isHidden() ) {
			editor.setContent( editor.dom.encode( text ) );
			editor.save();
			editor.fire( 'change' );
			return true;
		}
		if ( field ) {
			field.value = text;
			field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			return true;
		}
		return false;
	}

	function bar( node ) {
		var config, button, status, out, panel;
		try {
			config = JSON.parse( node.getAttribute( 'data-nxp-ai' ) );
		} catch ( error ) {
			return;
		}
		button = node.querySelector( '[data-nxp-ai-go]' );
		var improve = node.querySelector( '[data-nxp-ai-improve]' );
		status = node.querySelector( '[data-nxp-ai-status]' );
		out    = node.querySelector( '[data-nxp-ai-out]' );
		panel  = node.closest( '.seosonar-panel' );
		if ( ! config || ! config.url || ! button || ! status || ! out || ! panel || ! window.fetch || ! window.FormData ) {
			return;
		}

		function show( suggestions ) {
			out.textContent = '';
			[ 'title', 'description', 'keyphrase', 'short_description', 'social_title', 'social_description' ].forEach( function ( key ) {
				var row, label, text, pick;
				if ( 'string' !== typeof suggestions[ key ] || '' === suggestions[ key ] ) {
					return;
				}
				row   = document.createElement( 'div' );
				label = document.createElement( 'span' );
				text  = document.createElement( 'span' );
				pick  = document.createElement( 'button' );
				row.className     = 'nxp-ai-row';
				label.className   = 'nxp-ai-label';
				text.className    = 'nxp-ai-text';
				pick.className    = 'button button-small';
				pick.type         = 'button';
				label.textContent = config.labels[ key ] || key;
				text.textContent  = suggestions[ key ];
				pick.textContent  = config.text.use;
				pick.addEventListener( 'click', function () {
					if ( use( panel, key, suggestions[ key ] ) ) {
						pick.textContent = config.text.used;
						pick.disabled    = true;
					}
				} );
				row.appendChild( label );
				row.appendChild( text );
				row.appendChild( pick );
				out.appendChild( row );
			} );
			out.hidden = ! out.firstChild;
		}

		function run( mode, busy ) {
			var draft  = window.seosonarPanel && window.seosonarPanel.draft ? window.seosonarPanel.draft() : {};
			var fields = { action: config.action, nonce: config.nonce, object_type: config.type, object_id: config.id };
			if ( mode ) {
				fields.mode = mode;
			}
			[ 'title', 'content', 'excerpt', 'slug', 'keyphrase' ].forEach( function ( key ) {
				if ( 'string' === typeof draft[ key ] ) {
					fields[ 'draft[' + key + ']' ] = draft[ key ];
				}
			} );

			button.disabled = true;
			if ( improve ) {
				improve.disabled = true;
			}
			status.textContent = busy;
			post( config.url, fields ).then( function ( json ) {
				button.disabled = false;
				if ( improve ) {
					improve.disabled = false;
				}
				if ( json && true === json.success && json.data && json.data.suggestions ) {
					status.textContent = config.text.ready;
					show( json.data.suggestions );
				} else {
					status.textContent = json && json.data && json.data.message ? String( json.data.message ) : config.text.failed;
				}
			} ).catch( function () {
				button.disabled = false;
				if ( improve ) {
					improve.disabled = false;
				}
				status.textContent = config.text.failed;
			} );
		}

		button.addEventListener( 'click', function () { run( '', config.text.writing ); } );
		if ( improve ) {
			improve.addEventListener( 'click', function () { run( 'improve', config.text.improving || config.text.writing ); } );
		}
	}

	/* Settings screen: does the saved key work? */
	function tester( button ) {
		button.addEventListener( 'click', function () {
			var result = button.parentNode ? button.parentNode.querySelector( '[data-nxp-ai-result]' ) : null;
			var label  = button.textContent;
			if ( ! result || ! window.fetch || ! window.FormData ) {
				return;
			}
			button.disabled    = true;
			button.textContent = button.getAttribute( 'data-busy' ) || label;
			result.textContent = '';
			result.className   = 'nx-ai-result';
			post( button.getAttribute( 'data-url' ), {
				action: button.getAttribute( 'data-action' ),
				nonce: button.getAttribute( 'data-nonce' ),
				provider: button.getAttribute( 'data-provider' )
			} ).then( function ( json ) {
				var good = !! ( json && true === json.success );
				button.disabled    = false;
				button.textContent = label;
				result.className   = 'nx-ai-result ' + ( good ? 'is-good' : 'is-bad' );
				result.textContent = json && json.data && json.data.message ? String( json.data.message ) : ( button.getAttribute( 'data-failed' ) || '' );
			} ).catch( function () {
				button.disabled    = false;
				button.textContent = label;
				result.className   = 'nx-ai-result is-bad';
				result.textContent = button.getAttribute( 'data-failed' ) || '';
			} );
		} );
	}

	function start() {
		document.querySelectorAll( '[data-nxp-ai]' ).forEach( bar );
		document.querySelectorAll( '[data-nxp-ai-test]' ).forEach( tester );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
