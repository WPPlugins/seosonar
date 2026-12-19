/* SEOsonar, schema: the section of the SEO box. Adds and removes schemas and rows; the server checks everything at the save. */
( function () {
	'use strict';

	var counter = 0;

	function start() {
		var box = document.querySelector( '[data-nxs-schema]' );
		var custom, items, adder, select;
		if ( ! box ) {
			return;
		}
		custom = box.querySelector( '[data-nxs-custom]' );
		items  = box.querySelector( '[data-nxs-items]' );
		adder  = box.querySelector( '[data-nxs-adder]' );
		select = box.querySelector( '[data-nxs-type]' );
		if ( ! custom || ! items || ! adder || ! select ) {
			return;
		}

		function mode( value ) {
			var radio = box.querySelector( '[data-nxs-mode][value="' + value + '"]' );
			if ( radio ) {
				radio.checked = true;
			}
			custom.hidden = 'custom' !== value;
		}

		function room() {
			adder.hidden = items.querySelectorAll( ':scope > [data-nxs-item]' ).length >= 5;
		}

		// A copy of a template, its placeholder replaced by a number used nowhere else.
		function copy( template, placeholder ) {
			var holder = document.createElement( 'div' );
			counter++;
			holder.innerHTML = template.innerHTML.split( placeholder ).join( 'n' + Date.now().toString( 36 ) + counter );
			return holder.firstElementChild;
		}

		// Adds a schema of a type; its kind is set when one is given.
		function add( type, sub ) {
			var template = box.querySelector( 'template[data-nxs-template="' + type + '"]' );
			var node, kind;
			if ( ! template || items.querySelectorAll( ':scope > [data-nxs-item]' ).length >= 5 ) {
				return null;
			}
			node = copy( template, '__i__' );
			if ( ! node ) {
				return null;
			}
			kind = node.querySelector( '.nxs-item-head select' );
			if ( kind && sub ) {
				kind.value = sub;
			}
			items.appendChild( node );
			room();
			return node;
		}

		box.querySelectorAll( '[data-nxs-mode]' ).forEach( function ( radio ) {
			radio.addEventListener( 'change', function () {
				if ( ! radio.checked ) {
					return;
				}
				mode( radio.value );
				// The first time, the list starts with the default of the content type.
				if ( 'custom' === radio.value && ! items.querySelector( '[data-nxs-item]' ) && custom.getAttribute( 'data-nxs-start' ) ) {
					add( custom.getAttribute( 'data-nxs-start' ), custom.getAttribute( 'data-nxs-start-sub' ) );
				}
			} );
		} );

		box.addEventListener( 'click', function ( event ) {
			var target = event.target && event.target.closest ? event.target : null;
			var button, template, node, list;
			if ( ! target ) {
				return;
			}
			button = target.closest( '[data-nxs-add]' );
			if ( button ) {
				event.preventDefault();
				node = add( select.value, '' );
				if ( node ) {
					mode( 'custom' );
					( node.querySelector( '.nxs-fields input:not([type=hidden]), .nxs-fields select, .nxs-fields textarea' ) || node ).focus();
				}
				return;
			}
			button = target.closest( '[data-nxs-remove]' );
			if ( button ) {
				event.preventDefault();
				node = button.closest( '[data-nxs-item]' );
				if ( node ) {
					node.remove();
					room();
				}
				return;
			}
			button = target.closest( '[data-nxs-add-row]' );
			if ( button ) {
				event.preventDefault();
				list     = button.closest( '[data-nxs-list]' );
				template = list ? list.querySelector( ':scope > template[data-nxs-row]' ) : null;
				if ( template && list.querySelectorAll( ':scope > [data-nxs-row-item]' ).length < 50 ) {
					node = copy( template, '__j__' );
					if ( node ) {
						list.insertBefore( node, template );
						node.querySelector( 'input, textarea, select' ) && node.querySelector( 'input, textarea, select' ).focus();
					}
				}
				return;
			}
			button = target.closest( '[data-nxs-remove-row]' );
			if ( button ) {
				event.preventDefault();
				node = button.closest( '[data-nxs-row-item]' );
				if ( node ) {
					node.remove();
				}
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
