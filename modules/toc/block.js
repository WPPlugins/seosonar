( function ( blocks, element, blockEditor, components, i18n ) {
	var el = element.createElement;
	var __ = i18n.__;
	var data = window.seosonarToc || { title: 'Table of contents', sample: [] };

	blocks.registerBlockType( 'seosonar/toc', {
		edit: function ( props ) {
			var a = props.attributes;
			var blockProps = blockEditor.useBlockProps( { className: 'seosonar-toc' } );
			var listTag = a.numbered ? 'ol' : 'ul';
			var rows = ( data.sample || [] ).map( function ( text, i ) {
				return el( 'li', { key: i, className: 'seosonar-toc__item' + ( i === 1 ? ' is-l1' : '' ) }, el( 'a', { href: '#' }, text ) );
			} );

			return el(
				element.Fragment,
				{},
				el(
					blockEditor.InspectorControls,
					{},
					el(
						components.PanelBody,
						{ title: __( 'Table of contents', 'seosonar' ), initialOpen: true },
						el( components.TextControl, {
							label: __( 'Heading', 'seosonar' ),
							value: a.title || '',
							placeholder: data.title,
							onChange: function ( v ) { props.setAttributes( { title: v } ); }
						} ),
						el( components.ToggleControl, {
							label: __( 'Numbered list', 'seosonar' ),
							checked: !! a.numbered,
							onChange: function ( v ) { props.setAttributes( { numbered: !! v } ); }
						} )
					)
				),
				el(
					'nav',
					blockProps,
					el( 'p', { className: 'seosonar-toc__title' }, a.title || data.title ),
					el( listTag, { className: 'seosonar-toc__list' }, rows )
				)
			);
		},
		save: function () { return null; }
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n );
