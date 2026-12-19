/* SEOsonar: the Related pages and Sub-pages blocks in the editor. The real list depends on the page shown, so the
   editor draws a sample; the server draws the real list on the site. */
( function ( wp, data ) {
	'use strict';
	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor || ! data ) {
		return;
	}
	var el = wp.element.createElement;
	var __ = wp.i18n && wp.i18n.__ ? wp.i18n.__ : function ( s ) { return s; };

	function edit( fallbackTitle ) {
		return function ( props ) {
			var blockProps = wp.blockEditor.useBlockProps( { className: 'seosonar-related' } );
			var title = props.attributes && props.attributes.title ? props.attributes.title : fallbackTitle;
			var controls = null;
			if ( wp.blockEditor.InspectorControls && wp.components ) {
				controls = el(
					wp.blockEditor.InspectorControls,
					{},
					el(
						wp.components.PanelBody,
						{ title: __( 'Settings', 'seosonar' ), initialOpen: true },
						el( wp.components.TextControl, {
							label: __( 'Heading', 'seosonar' ),
							value: props.attributes.title || '',
							placeholder: fallbackTitle,
							onChange: function ( value ) { props.setAttributes( { title: value } ); }
						} ),
						el( wp.components.RangeControl, {
							label: __( 'How many at most', 'seosonar' ),
							value: props.attributes.number || 5,
							min: 1,
							max: 20,
							onChange: function ( value ) { props.setAttributes( { number: value } ); }
						} )
					)
				);
			}
			return el(
				wp.element.Fragment,
				{},
				controls,
				el(
					'nav',
					blockProps,
					el( 'p', { className: 'seosonar-related__title' }, title ),
					el(
						'ul',
						{ className: 'seosonar-related__list' },
						data.sample.map( function ( name, index ) {
							return el( 'li', { className: 'seosonar-related__item', key: index }, el( 'a', { href: '#', onClick: function ( e ) { e.preventDefault(); } }, name ) );
						} )
					)
				)
			);
		};
	}

	wp.blocks.registerBlockType( 'seosonar/related', { edit: edit( data.relatedTitle ), save: function () { return null; } } );
	wp.blocks.registerBlockType( 'seosonar/subpages', { edit: edit( data.subpagesTitle ), save: function () { return null; } } );
}( window.wp, window.seosonarRelated ) );
