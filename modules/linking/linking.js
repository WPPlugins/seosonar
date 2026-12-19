/* SEOsonar, internal links: the section of the SEO box. Asks again when the keyphrases or the title change, and copies an address. */
( function () {
	'use strict';

	function start() {
		var box = document.querySelector( '[data-nxl]' );
		var panel, body, state, config, last = '', timer = null, running = false;
		if ( ! box || ! window.fetch || ! window.FormData ) {
			return;
		}
		panel = box.closest( '.seosonar-panel' );
		body  = box.querySelector( '[data-nxl-body]' );
		state = box.querySelector( '[data-nxp-state="links"]' );
		try {
			config = JSON.parse( box.getAttribute( 'data-nxl' ) );
		} catch ( error ) {
			return;
		}
		if ( ! panel || ! body || ! config ) {
			return;
		}

		function nonce() {
			var field = document.querySelector( 'input[name="seosonar_item_nonce"]' );
			var data  = null;
			try {
				data = JSON.parse( panel.getAttribute( 'data-nxp' ) );
			} catch ( error ) {
				data = null;
			}
			return data && data.nonce ? data.nonce : ( field ? field.value : '' );
		}

		// What matters for the suggestions: the keyphrases, the title, the links of the text.
		function signature( draft ) {
			var keys = Object.keys( draft ).filter( function ( key ) {
				return /^keyphrase(_\d+)?$/.test( key );
			} ).sort();
			var links = String( draft.content || '' ).match( /href\s*=\s*["'][^"']*["']/gi ) || [];
			return JSON.stringify( [ keys.map( function ( key ) {
				return draft[ key ];
			} ), draft.title || '', links ] );
		}

		function ask( force ) {
			var draft = typeof panel.seosonarDraft === 'function' ? panel.seosonarDraft() : {};
			var sign  = signature( draft );
			var data  = new FormData();
			if ( running || ( ! force && sign === last ) ) {
				return;
			}
			last    = sign;
			running = true;
			box.classList.add( 'is-loading' );
			data.append( 'action', config.action );
			data.append( 'nonce', nonce() );
			data.append( 'object_type', config.type );
			data.append( 'object_id', config.id );
			Object.keys( draft ).forEach( function ( key ) {
				if ( /^keyphrase(_\d+)?$/.test( key ) || 'title' === key || 'content' === key ) {
					data.append( 'draft[' + key + ']', String( draft[ key ] || '' ) );
				}
			} );
			window.fetch( config.url, { method: 'POST', credentials: 'same-origin', body: data } ).then( function ( response ) {
				return response.json();
			} ).then( function ( json ) {
				if ( json && true === json.success && json.data && 'string' === typeof json.data.html ) {
					body.innerHTML = json.data.html; // Built and escaped by the server.
					if ( state && 'string' === typeof json.data.state ) {
						state.textContent = json.data.state;
					}
				} else {
					throw new Error( 'failed' );
				}
			} ).catch( function () {
				last = '';
				if ( state ) {
					state.textContent = config.failed;
				}
			} ).then( function () {
				running = false;
				box.classList.remove( 'is-loading' );
			} );
		}

		// After each refresh of the box, once things have settled.
		panel.addEventListener( 'seosonar:refreshed', function () {
			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				ask( false );
			}, 1500 );
		} );

		box.addEventListener( 'click', function ( event ) {
			var target = event.target && event.target.closest ? event.target : null;
			var copy, refresh;
			if ( ! target ) {
				return;
			}
			refresh = target.closest( '[data-nxl-refresh]' );
			if ( refresh ) {
				event.preventDefault();
				ask( true );
				return;
			}
			copy = target.closest( '[data-nxl-copy]' );
			if ( copy ) {
				event.preventDefault();
				( function ( url ) {
					var done = function () {
						copy.textContent = copy.getAttribute( 'data-nxl-done' ) || copy.textContent;
					};
					if ( window.navigator.clipboard && window.navigator.clipboard.writeText ) {
						window.navigator.clipboard.writeText( url ).then( done ).catch( function () {
							window.prompt( '', url );
						} );
					} else {
						window.prompt( '', url );
					}
				}( copy.getAttribute( 'data-nxl-copy' ) || '' ) );
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
