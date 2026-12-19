/* SEOsonar, breadcrumbs: the block in the editor. The real trail depends on the page shown, so the editor draws a
   sample with the owner's own home name and separator; the server draws the trail on the site. */
( function ( wp, data ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor || ! data ) {
		return;
	}
	var el = wp.element.createElement;

	function item( name, last, first ) {
		var inner = last ? el( 'span', { 'aria-current': 'page' }, name ) : el( 'a', { href: '#', onClick: function ( event ) {
			event.preventDefault();
		} }, name );
		return el(
			'li',
			{ className: 'seosonar-breadcrumbs__item', key: name },
			first ? null : el( 'span', { className: 'seosonar-breadcrumbs__sep', 'aria-hidden': 'true' }, data.separator ),
			inner
		);
	}

	wp.blocks.registerBlockType( 'seosonar/breadcrumbs', {
		edit: function () {
			var props = wp.blockEditor.useBlockProps( { className: 'seosonar-breadcrumbs', 'aria-label': data.label } );
			var names = [ data.home ].concat( data.words );
			return el(
				'nav',
				props,
				el(
					'ol',
					{ className: 'seosonar-breadcrumbs__list' },
					names.map( function ( name, index ) {
						return item( name, index === names.length - 1, 0 === index );
					} )
				)
			);
		},
		save: function () {
			return null;
		}
	} );
}( window.wp, window.seosonarBreadcrumbs ) );
