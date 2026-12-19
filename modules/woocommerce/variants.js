/**
 * Real Variation SEO, on a variable product page.
 *
 * Keeps the address and the title of the page in step with the choice
 * the visitor makes: choosing "Red" then "46" puts both in the address,
 * so the page can be shared or opened again as chosen, and shows the
 * title that address gets from the server when it is opened directly.
 *
 * Nothing is sent anywhere. The titles come with the page, written by
 * the server; this script only picks one.
 */
( function () {
	'use strict';

	var data = window.seosonarVariants;
	var $ = window.jQuery;
	if ( ! data || 'object' !== typeof data || ! $ || ! window.history || 'function' !== typeof window.history.replaceState ) {
		return;
	}
	var axes = Array.isArray( data.axes ) ? data.axes : [];
	var titles = data.titles && 'object' === typeof data.titles ? data.titles : {};
	var PREFIX = 'attribute_';

	/**
	 * The values chosen in a form, by field name. Only the fields
	 * WooCommerce names after an attribute are read.
	 */
	function chosen( form ) {
		var out = {};
		$( form ).find( '.variations select, .variations input[type="radio"]:checked, .variations input[type="hidden"]' ).each( function () {
			var name = String( this.name || '' );
			var value = String( this.value || '' );
			if ( 0 === name.indexOf( PREFIX ) && '' !== value ) {
				out[ name ] = value;
			}
		} );
		return out;
	}

	/**
	 * The title of the choice made, or the title of the product when the
	 * choice is not complete or is not one the server knows.
	 */
	function titleOf( values ) {
		var parts = [];
		for ( var i = 0; i < axes.length; i++ ) {
			var value = values[ PREFIX + axes[ i ] ];
			if ( 'string' !== typeof value || '' === value ) {
				return String( data.title || '' );
			}
			parts.push( axes[ i ] + ':' + value );
		}
		var key = parts.join( '|' );
		return Object.prototype.hasOwnProperty.call( titles, key ) && 'string' === typeof titles[ key ] ? titles[ key ] : String( data.title || '' );
	}

	/**
	 * Writes the choice into the address, replacing whatever choice was
	 * there. Every other parameter of the address is left as it is.
	 */
	function addressOf( values ) {
		var url;
		try {
			url = new URL( window.location.href );
		} catch ( error ) {
			return '';
		}
		var kept = [];
		url.searchParams.forEach( function ( value, name ) {
			if ( 0 !== name.indexOf( PREFIX ) ) {
				kept.push( [ name, value ] );
			}
		} );
		var params = new URLSearchParams();
		kept.forEach( function ( pair ) {
			params.append( pair[ 0 ], pair[ 1 ] );
		} );
		Object.keys( values ).forEach( function ( name ) {
			params.append( name, values[ name ] );
		} );
		var query = params.toString();
		return url.pathname + ( query ? '?' + query : '' ) + url.hash;
	}

	function update( form ) {
		// A choice that is not complete yet stays in the address as far as it
		// goes: the title is then the title of the product.
		var values = chosen( form );
		var title = titleOf( values );
		if ( '' !== title && document.title !== title ) {
			document.title = title;
		}
		var address = addressOf( values );
		if ( '' !== address && address !== window.location.pathname + window.location.search + window.location.hash ) {
			try {
				window.history.replaceState( window.history.state, '', address );
			} catch ( error ) {
				// An address the browser refuses changes nothing: the page works as before.
			}
		}
	}

	$( function () {
		$( document.body )
			.on( 'found_variation reset_data', 'form.variations_form', function () {
				update( this );
			} );
	} );
}() );
