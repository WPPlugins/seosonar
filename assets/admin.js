/* SEOsonar admin. Loaded on the plugin's own screens and on edit screens only. */

/*
 * SEO panel of the edit screens. The server works out the search preview
 * and the checks with the very code that prints the tags; this script only
 * sends what is being typed and shows the answer. Without it the panel
 * still works: it then shows the saved state.
 */
( function () {
	'use strict';

	var WAIT_MS = 500;

	function fill( text, values ) {
		return String( text ).replace( /%(\d)\$s/g, function ( match, number ) {
			var value = values[ parseInt( number, 10 ) - 1 ];
			return undefined === value ? '' : String( value );
		} );
	}

	var KINDS = [ 'seo', 'readability' ];

	/* Fields of a product screen read for the checks: the id of the field, the name it is sent under. */
	var SHOP_FIELDS = [ [ 'product_image_gallery', 'gallery' ], [ '_sku', 'sku' ], [ '_global_unique_id', 'gtin' ], [ 'nxp-field-mpn', 'mpn' ] ];

	/* A score as the page shows it: state, checks passed, checks in all, share. */
	function readScore( score ) {
		var total, good;
		if ( ! score || ! /^(good|warn|bad)$/.test( score.state ) ) {
			return null;
		}
		total = Math.max( 0, parseInt( score.total, 10 ) || 0 );
		good  = Math.max( 0, Math.min( total, parseInt( score.good, 10 ) || 0 ) );
		return total ? { state: score.state, good: good, total: total, share: Math.round( 100 * good / total ) } : null;
	}

	/* The bars and the words of one kind, wherever the server printed them, and a signal for the block editor line. The stylesheet lights the bars from the state. */
	function paintScore( kind, score, config ) {
		var read = readScore( score );
		if ( ! read || KINDS.indexOf( kind ) < 0 ) {
			return;
		}

		document.querySelectorAll( '[data-nxp-score="' + kind + '"]' ).forEach( function ( node ) {
			var word  = node.querySelector( '[data-nxp-score-word]' );
			var count = node.querySelector( '[data-nxp-score-count]' );
			node.classList.remove( 'is-good', 'is-warn', 'is-bad' );
			node.classList.add( 'is-' + read.state );
			node.setAttribute( 'title', fill( config.text.passed, [ read.good, read.total ] ) );
			if ( word ) {
				word.textContent = config.states[ read.state ] || '';
			}
			if ( count ) {
				count.textContent = fill( config.text.length, [ read.good, read.total ] );
			}
		} );

		try {
			document.dispatchEvent( new CustomEvent( 'seosonar-score', { detail: { kind: kind, score: read } } ) );
		} catch ( error ) {
			// A browser without CustomEvent: the block editor line keeps its first state.
		}
	}

	/* Shows one of the two lists of checks. */
	function showTab( kind ) {
		document.querySelectorAll( '.seosonar-panel [data-nxp-tab]' ).forEach( function ( tab ) {
			var on = tab.getAttribute( 'data-nxp-tab' ) === kind;
			tab.classList.toggle( 'is-current', on );
			tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
		} );
		document.querySelectorAll( '.seosonar-panel [data-nxp-pane]' ).forEach( function ( pane ) {
			pane.classList.toggle( 'is-current', pane.getAttribute( 'data-nxp-pane' ) === kind );
		} );
	}

	/*
	 * Block editor: meta boxes live in a strip at the bottom that can be
	 * folded, and a folded strip hides all it holds. Whether it is open is
	 * a preference of the user, the one its own button sets
	 * (core/edit-post, metaBoxesMainIsOpen): unfolded the same way here.
	 */
	function openStrip( box ) {
		var data = window.wp && window.wp.data;
		var prefs, change;
		if ( ! box.closest || ! box.closest( '.edit-post-meta-boxes-main' ) || ! data || ! data.select || ! data.dispatch ) {
			return;
		}
		try {
			prefs  = data.select( 'core/preferences' );
			change = data.dispatch( 'core/preferences' );
			if ( prefs && prefs.get && change && change.set && ! prefs.get( 'core/edit-post', 'metaBoxesMainIsOpen' ) ) {
				change.set( 'core/edit-post', 'metaBoxesMainIsOpen', true );
			}
		} catch ( error ) {
			// An editor without that preference: its meta boxes are always shown.
		}
	}

	/* A click on a score leads to the box, opened if it was folded, on the list of that score. */
	function toBox( event, kind ) {
		var box = document.getElementById( 'seosonar' );
		var tries = 0;
		if ( ! box ) {
			return;
		}
		if ( event && event.preventDefault ) {
			event.preventDefault();
		}
		if ( KINDS.indexOf( kind ) >= 0 ) {
			showTab( kind );
		}
		openStrip( box );
		box.classList.remove( 'closed' );

		// In the block editor the box lives in the SEOsonar sidebar (1.0.0): a
		// click on a score opens that sidebar, where the box is then shown.
		if ( document.body.classList.contains( 'seosonar-has-sidebar' ) && window.wp && window.wp.data && window.wp.data.dispatch ) {
			var area     = 'seosonar-sidebar/seosonar-sidebar';
			var editPost = window.wp.data.dispatch( 'core/edit-post' );
			var shell    = window.wp.data.dispatch( 'core/interface' );
			if ( editPost && editPost.openGeneralSidebar ) {
				editPost.openGeneralSidebar( area );
			} else if ( shell && shell.enableComplementaryArea ) {
				shell.enableComplementaryArea( 'core', area );
			}
		}

		// The editor unfolds its strip on its next draw: go to the checks
		// once they can be seen, and give up quietly if they never are.
		( function reach() {
			var target = box.querySelector( '.nxp-analysis' ) || box;
			if ( target.getClientRects().length || tries >= 20 ) {
				if ( target.scrollIntoView ) {
					// Bring the box just into view at the bottom, so the content above stays visible.
					target.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
				}
				return;
			}
			tries++;
			window.setTimeout( reach, 50 );
		}() );
	}

	/*
	 * Block editor: it has no Publish box, so the scores go into its
	 * summary. Built with the editor's own tools, already on the page.
	 */
	function blockEditorLine( config ) {
		var wp = window.wp || {};
		var el, slot, first = {};
		if ( ! wp.plugins || ! wp.plugins.registerPlugin || ! wp.element || ! wp.element.createElement || ! wp.element.useState || ! wp.element.useEffect ) {
			return;
		}
		slot = ( wp.editor && wp.editor.PluginPostStatusInfo ) || ( wp.editPost && wp.editPost.PluginPostStatusInfo );
		if ( ! slot || ! config.scores || ! config.kinds ) {
			return;
		}
		if ( wp.plugins.getPlugin && wp.plugins.getPlugin( 'seosonar-score' ) ) {
			return;
		}
		KINDS.forEach( function ( kind ) {
			var read = readScore( config.scores[ kind ] );
			if ( read ) {
				first[ kind ] = read;
			}
		} );
		if ( ! first.seo && ! first.readability ) {
			return;
		}
		el = wp.element.createElement;

		function Line() {
			var pair   = wp.element.useState( first );
			var scores = pair[ 0 ];
			wp.element.useEffect( function () {
				function heard( event ) {
					var detail = event && event.detail;
					if ( detail && KINDS.indexOf( detail.kind ) >= 0 && detail.score ) {
						pair[ 1 ]( function ( before ) {
							var next = { seo: before.seo, readability: before.readability };
							next[ detail.kind ] = detail.score;
							return next;
						} );
					}
				}
				document.addEventListener( 'seosonar-score', heard );
				return function () {
					document.removeEventListener( 'seosonar-score', heard );
				};
			}, [] );

			return el( slot, { className: 'nxp-score-line' },
				el( 'div', { className: 'nxp-score-items' }, KINDS.map( function ( kind ) {
					var score = scores[ kind ];
					if ( ! score ) {
						return null;
					}
					return el( 'div', { className: 'nxp-score-item', key: kind },
						el( 'a', {
							href: '#seosonar',
							className: 'nxp-score is-' + score.state,
							title: fill( config.text.passed, [ score.good, score.total ] ),
							onClick: function ( event ) {
								toBox( event, kind );
							}
						},
							el( 'span', { className: 'nxp-bars', 'aria-hidden': 'true' },
								el( 'svg', { viewBox: '0 0 24 24', width: 22, height: 22, focusable: 'false' },
									// The three bars of the score, the same shapes as Item_Panel::BARS_SVG.
									el( 'rect', { className: 'nxp-b nxp-b1', x: 3, y: 14, width: 4.5, height: 7, rx: 1.4 } ),
									el( 'rect', { className: 'nxp-b nxp-b2', x: 9.75, y: 9, width: 4.5, height: 12, rx: 1.4 } ),
									el( 'rect', { className: 'nxp-b nxp-b3', x: 16.5, y: 4, width: 4.5, height: 17, rx: 1.4 } ),
									el( 'g', { className: 'nxp-none' },
										el( 'rect', { x: 3.7, y: 14.7, width: 3.1, height: 5.6, rx: 1 } ),
										el( 'rect', { x: 10.45, y: 9.7, width: 3.1, height: 10.6, rx: 1 } ),
										el( 'rect', { x: 17.2, y: 4.7, width: 3.1, height: 15.6, rx: 1 } )
									)
								)
							),
							el( 'span', { className: 'nxp-score-text' }, ( config.kinds[ kind ] || '' ) + ' ', el( 'strong', null, config.states[ score.state ] || '' ) ),
							' ',
							el( 'span', { className: 'nxp-score-count' }, fill( config.text.length, [ score.good, score.total ] ) )
						)
					);
				} ) )
			);
		}

		try {
			wp.plugins.registerPlugin( 'seosonar-score', { render: Line } );
		} catch ( error ) {
			// The editor refused the line: the panel below still shows the scores.
		}
	}

	/* What the editor holds right now, saved or not. */
	function editorText() {
		var out = {};
		var editor, node, mce, given;

		// The editor of a page builder (Elementor) holds the page in its own way: it says here what it holds.
		if ( 'function' === typeof window.seosonarEditorSource ) {
			try {
				given = window.seosonarEditorSource();
			} catch ( error ) {
				given = null;
			}
			if ( given && 'object' === typeof given ) {
				[ 'title', 'content', 'excerpt', 'slug', 'featured_image' ].forEach( function ( key ) {
					if ( 'string' === typeof given[ key ] ) {
						out[ key ] = given[ key ];
					}
				} );
				return out;
			}
		}

		try {
			editor = window.wp && window.wp.data && window.wp.data.select ? window.wp.data.select( 'core/editor' ) : null;
			if ( editor && editor.getEditedPostAttribute && editor.getCurrentPostId && editor.getCurrentPostId() ) {
				out.title   = editor.getEditedPostAttribute( 'title' );
				out.excerpt = editor.getEditedPostAttribute( 'excerpt' );
				out.slug    = editor.getEditedPostAttribute( 'slug' );
				out.content = editor.getEditedPostContent ? editor.getEditedPostContent() : editor.getEditedPostAttribute( 'content' );
			}
		} catch ( error ) {
			out = {};
		}

		// Classic editor, and term screens.
		if ( undefined === out.title ) {
			node = document.getElementById( 'title' ) || document.getElementById( 'name' );
			if ( node ) {
				out.title = node.value;
			}
		}
		if ( undefined === out.content ) {
			mce = window.tinymce && window.tinymce.get ? window.tinymce.get( 'content' ) : null;
			node = document.getElementById( 'content' );
			if ( mce && ! mce.isHidden() ) {
				out.content = mce.getContent();
			} else if ( node ) {
				out.content = node.value;
			}
		}
		if ( undefined === out.excerpt ) {
			mce = window.tinymce && window.tinymce.get ? ( window.tinymce.get( 'excerpt' ) || window.tinymce.get( 'description' ) ) : null;
			node = document.getElementById( 'excerpt' ) || document.getElementById( 'description' );
			if ( mce && ! mce.isHidden() ) {
				out.excerpt = mce.getContent();
			} else if ( node ) {
				out.excerpt = node.value;
			}
		}
		if ( undefined === out.slug ) {
			node = document.getElementById( 'post_name' ) || document.getElementById( 'slug' );
			if ( node && node.value ) {
				out.slug = node.value;
			}
		}

		// The main image: the block editor knows it, the classic screen keeps it in a hidden field.
		try {
			if ( editor && editor.getEditedPostAttribute && editor.getCurrentPostId && editor.getCurrentPostId() && 'number' === typeof editor.getEditedPostAttribute( 'featured_media' ) ) {
				out.featured_image = String( editor.getEditedPostAttribute( 'featured_media' ) );
			}
		} catch ( error ) {
			delete out.featured_image;
		}
		if ( undefined === out.featured_image ) {
			node = document.getElementById( '_thumbnail_id' );
			if ( node ) {
				out.featured_image = String( node.value );
			}
		}
		// A product: its gallery and its codes, as the screen holds them.
		SHOP_FIELDS.forEach( function ( pair ) {
			var field = document.getElementById( pair[ 0 ] );
			if ( field && 'string' === typeof field.value ) {
				out[ pair[ 1 ] ] = field.value;
			}
		} );
		return out;
	}

	function setup( panel ) {
		var config, timer, sequence = 0, lastSent = '';
		var hasImage = !! panel.querySelector( '[data-nxp="social-frame"]:not(.is-empty)' );
		var preview = panel.querySelector( '.nxp-preview' );
		var status  = panel.querySelector( '.nxp-status' );

		try {
			config = JSON.parse( panel.getAttribute( 'data-nxp' ) );
		} catch ( error ) {
			return;
		}
		if ( ! config || ! config.url || ! window.fetch || ! window.FormData ) {
			return;
		}

		function part( name ) {
			return panel.querySelector( '[data-nxp="' + name + '"]' );
		}

		function meter( name, data ) {
			var node = panel.querySelector( '[data-nxp-meter="' + name + '"]' );
			var limit, state;
			if ( ! node || ! data ) {
				return;
			}
			limit = Math.max( 1, parseInt( data.limit, 10 ) || 1 );
			state = /^(good|warn|bad)$/.test( data.state ) ? data.state : 'warn';
			node.className = 'nxp-meter is-' + state;
			node.querySelector( '.nxp-bar span' ).style.width = Math.min( 100, Math.round( 100 * data.length / limit ) ) + '%';
			node.querySelector( '.nxp-count' ).textContent = fill( config.text.length, [ data.length, limit ] );
		}

		/*
		 * The remarks under the fields (1.5.0). Each check that is about one field is also shown under that field, where
		 * it is put right: a banner with a face and a tip while there is something to do; a green word for a moment once
		 * the field has been put right, then nothing. The list of checks at the bottom keeps them all.
		 *
		 * Three fields are in this box. Five are fields of WordPress itself (the title, the address, the text, the main
		 * image, the short description): they are only there on the classic screens, a product's among them. Where a field is
		 * not on the screen, its checks are simply not repeated.
		 */
		var HINT_PLACES = [ 'seo_title', 'seo_description', 'keyphrase', 'wp_title', 'wp_slug', 'wp_content', 'wp_image', 'wp_excerpt' ];
		var hintBoxes = {};
		// What each field last said, the time a green line stays (1.5.2), and whether the screen has been painted once.
		var hintSigns = {}, hintTimers = {}, hintsPainted = false;
		var HINT_STAY = 4000, HINT_FADE = 450;

		function hintAnchor( place ) {
			var node;
			switch ( place ) {
				case 'seo_title':
					node = panel.querySelector( '[data-nxp-meter="title"]' ) || document.getElementById( 'nxp-field-title' );
					return node ? { node: node, how: 'after' } : null;
				case 'seo_description':
					node = panel.querySelector( '[data-nxp-meter="description"]' ) || document.getElementById( 'nxp-field-description' );
					return node ? { node: node, how: 'after' } : null;
				case 'keyphrase':
					node = document.getElementById( 'nxp-field-keyphrase' );
					return node ? { node: node, how: 'after' } : null;
				case 'wp_title':
					node = document.getElementById( 'titlewrap' );
					return node && ! panel.contains( node ) ? { node: node, how: 'after' } : null;
				case 'wp_slug':
					// The line of the address is empty until the page has one.
					node = document.getElementById( 'edit-slug-box' );
					return node && ! panel.contains( node ) && node.firstElementChild ? { node: node, how: 'after' } : null;
				case 'wp_content':
					// The editor of the text, on the classic screens: the description of a product is one.
					node = document.getElementById( 'postdivrich' );
					return node && ! panel.contains( node ) ? { node: node, how: 'after' } : null;
				case 'wp_image':
					// WordPress rewrites the inside of this box at each change of image: the remark stands beside it, not in it.
					node = document.getElementById( 'postimagediv' );
					return node && ! panel.contains( node ) ? { node: node, how: 'append' } : null;
				case 'wp_excerpt':
					node = document.querySelector( '#postexcerpt .inside' );
					return node && ! panel.contains( node ) ? { node: node, how: 'append' } : null;
			}
			return null;
		}

		function hintBox( place ) {
			var box = hintBoxes[ place ];
			var anchor;
			if ( box && document.documentElement.contains( box ) ) {
				return box;
			}
			anchor = hintAnchor( place );
			if ( ! anchor ) {
				return null;
			}
			box = document.createElement( 'div' );
			box.className = 'nxh' + ( panel.contains( anchor.node ) ? '' : ' nxh-out' );
			box.setAttribute( 'data-nxh', place );
			box.setAttribute( 'aria-live', 'polite' );
			box.hidden = true;
			if ( 'append' === anchor.how ) {
				anchor.node.appendChild( box );
			} else {
				anchor.node.parentNode.insertBefore( box, anchor.node.nextSibling );
			}
			hintBoxes[ place ] = box;
			return box;
		}

		function hintItem( state, text, tip ) {
			var item = document.createElement( 'div' );
			var face = document.createElement( 'span' );
			var body = document.createElement( 'span' );
			var said = document.createElement( 'span' );
			var line = document.createElement( 'span' );
			item.className = 'nxh-item is-' + state;
			face.className = 'nxh-face';
			face.setAttribute( 'aria-hidden', 'true' );
			body.className = 'nxh-body';
			// The face says the state to the eye; these words say it to a screen reader.
			said.className = 'screen-reader-text';
			said.textContent = ( config.states && config.states[ state ] ? config.states[ state ] : state ) + '. ';
			line.className = 'nxh-text';
			line.appendChild( said );
			line.appendChild( document.createTextNode( text ) );
			body.appendChild( line );
			if ( tip ) {
				line = document.createElement( 'span' );
				line.className = 'nxh-tip';
				line.textContent = tip;
				body.appendChild( line );
			}
			item.appendChild( face );
			item.appendChild( body );
			return item;
		}

		function hints( checks ) {
			var by = {};
			if ( ! config.hints || ! Array.isArray( checks ) ) {
				return;
			}
			checks.forEach( function ( check ) {
				var note;
				if ( check && 'string' === typeof check.at && HINT_PLACES.indexOf( check.at ) >= 0 && /^(good|warn|bad)$/.test( check.state ) && 'string' === typeof check.text ) {
					// Under its field a check may say more than in the list: a title of one word, a text that is empty.
					note = check.note && /^(good|warn|bad)$/.test( check.note.state ) && 'string' === typeof check.note.text ? check.note : null;
					( by[ check.at ] = by[ check.at ] || [] ).push( note ? { state: note.state, text: note.text, tip: 'string' === typeof note.tip ? note.tip : '' } : check );
				}
			} );
			HINT_PLACES.forEach( function ( place ) {
				var list = by[ place ] || [];
				var box, open, sign, praise;
				// What is to fix first, then what can be improved.
				open = list.filter( function ( check ) {
					return 'good' !== check.state;
				} ).sort( function ( a, b ) {
					return ( 'bad' === a.state ? 0 : 1 ) - ( 'bad' === b.state ? 0 : 1 );
				} );
				sign = ! list.length ? '' : ( open.length ? JSON.stringify( open.map( function ( check ) {
					return [ check.state, check.text, check.tip || '' ];
				} ) ) : 'good' );
				// Written again only when it changed: a screen reader is not told twice, and the boxes this script watches stay quiet.
				if ( hintSigns[ place ] === sign ) {
					return;
				}
				// A field that has just been put right is told so, for a moment (1.5.2). One that was good when the
				// screen opened says nothing: only what is left to do stays on the screen.
				praise = ! open.length && list.length > 0 && hintsPainted;
				box = open.length || praise ? hintBox( place ) : ( hintBoxes[ place ] && document.documentElement.contains( hintBoxes[ place ] ) ? hintBoxes[ place ] : null );
				// A field that is not on the screen yet (the address of a page that has none) is tried again at the next change.
				if ( ! box && open.length ) {
					return;
				}
				hintSigns[ place ] = sign;
				window.clearTimeout( hintTimers[ place ] );
				if ( ! box ) {
					return;
				}
				box.classList.remove( 'is-leaving' );
				box.textContent = '';
				box.hidden = ! open.length && ! praise;
				if ( open.length ) {
					open.forEach( function ( check ) {
						box.appendChild( hintItem( check.state, check.text, 'string' === typeof check.tip ? check.tip : '' ) );
					} );
				} else if ( praise ) {
					box.appendChild( hintItem( 'good', config.hints.ok && config.hints.ok[ place ] ? config.hints.ok[ place ] : list[ 0 ].text, '' ) );
					hintTimers[ place ] = window.setTimeout( function () {
						box.classList.add( 'is-leaving' );
						hintTimers[ place ] = window.setTimeout( function () {
							box.hidden = true;
							box.textContent = '';
							box.classList.remove( 'is-leaving' );
						}, HINT_FADE );
					}, HINT_STAY );
				}
			} );
			hintsPainted = true;
		}

		function show( data ) {
			var node, list, result;

			node = part( 'title' );
			if ( node && data.title ) {
				node.textContent = data.title.value;
			}
			node = part( 'description' );
			if ( node && data.description ) {
				node.textContent = data.description.value;
			}
			node = part( 'trail' );
			if ( node && Array.isArray( data.trail ) ) {
				node.textContent = data.trail.join( ' › ' );
			}

			node = part( 'details' );
			if ( node ) {
				node.textContent = '';
				( Array.isArray( data.details ) ? data.details : [] ).forEach( function ( line ) {
					var row, dt, dd;
					if ( ! line || ! line.value ) {
						return;
					}
					row = document.createElement( 'div' );
					dt  = document.createElement( 'dt' );
					dd  = document.createElement( 'dd' );
					dt.textContent = line.label;
					dd.textContent = line.value;
					row.appendChild( dt );
					row.appendChild( dd );
					node.appendChild( row );
				} );
				node.hidden = ! node.firstChild;
			}

			result = panel.querySelector( '.nxp-result' );
			node   = part( 'flag' );
			if ( result && node ) {
				result.classList.toggle( 'is-hidden', ! data.indexable );
				node.hidden = !! data.indexable;
			}

			meter( 'title', data.title );
			meter( 'description', data.description );
			share( data.social );
			paintScore( 'seo', data.score, config );
			if ( data.readability ) {
				paintScore( 'readability', data.readability.score, config );
			}

			// The checks of each kind, sorted into their three groups. A
			// group keeps the open or closed state its reader gave it.
			groups( 'seo', data.checks );
			groups( 'readability', data.readability ? data.readability.checks : null );
			hints( data.checks );
			related( data.related );
			states( data.social );
		}

		// The small arrow of a row that folds, drawn as the server draws it.
		function arrow() {
			var ns = 'http://www.w3.org/2000/svg';
			var svg = document.createElementNS( ns, 'svg' );
			var path = document.createElementNS( ns, 'path' );
			svg.setAttribute( 'viewBox', '0 0 24 24' );
			svg.setAttribute( 'width', '18' );
			svg.setAttribute( 'height', '18' );
			svg.setAttribute( 'fill', 'none' );
			svg.setAttribute( 'stroke', 'currentColor' );
			svg.setAttribute( 'stroke-width', '2' );
			path.setAttribute( 'd', 'M6 9l6 6 6-6' );
			svg.appendChild( path );
			return svg;
		}

		// The related keyphrases: one row each with its state, its checks behind it. A row keeps the open or closed state its reader gave it.
		function related( list ) {
			var box   = panel.querySelector( '[data-nxp-related]' );
			var items = box ? box.querySelector( '[data-nxp-related-items]' ) : null;
			var open  = {};
			if ( ! items || ! Array.isArray( list ) ) {
				return;
			}
			items.querySelectorAll( 'details[data-key]' ).forEach( function ( row ) {
				open[ row.getAttribute( 'data-key' ) ] = row.open;
			} );
			items.textContent = '';
			list.forEach( function ( entry ) {
				var row, head, pill, text, chevron, ul;
				if ( ! entry || ! config.states[ entry.state ] ) {
					return;
				}
				row  = document.createElement( 'details' );
				head = document.createElement( 'summary' );
				pill = document.createElement( 'span' );
				text = document.createElement( 'span' );
				ul   = document.createElement( 'ul' );
				row.className = 'nxp-related-item';
				row.setAttribute( 'data-key', String( entry.key || '' ) );
				row.open        = !! open[ String( entry.key || '' ) ];
				head.className  = 'nxp-check is-' + entry.state;
				pill.className  = 'nxp-pill';
				pill.textContent = config.states[ entry.state ];
				text.className  = 'nxp-check-text';
				text.textContent = String( entry.phrase || '' );
				chevron = document.createElement( 'span' );
				chevron.className = 'nxp-chevron';
				chevron.setAttribute( 'aria-hidden', 'true' );
				chevron.appendChild( arrow() );
				head.appendChild( pill );
				head.appendChild( text );
				head.appendChild( chevron );
				ul.className = 'nxp-checks';
				( Array.isArray( entry.checks ) ? entry.checks : [] ).forEach( function ( check ) {
					var li, p2, t2;
					if ( ! check || ! config.states[ check.state ] ) {
						return;
					}
					li = document.createElement( 'li' );
					p2 = document.createElement( 'span' );
					t2 = document.createElement( 'span' );
					li.className   = 'nxp-check is-' + check.state;
					p2.className   = 'nxp-pill';
					p2.textContent = config.states[ check.state ];
					t2.className   = 'nxp-check-text';
					t2.textContent = String( check.text );
					li.appendChild( p2 );
					li.appendChild( t2 );
					ul.appendChild( li );
				} );
				row.appendChild( head );
				row.appendChild( ul );
				items.appendChild( row );
			} );
			box.hidden = ! items.firstChild;
		}

		// The card a shared page shows: its text, and its image when it has one.
		function share( social ) {
			var image = part( 'social-image' );
			var frame = part( 'social-frame' );
			var node;
			if ( ! social ) {
				return;
			}
			node = part( 'social-title' );
			if ( node ) {
				node.textContent = social.title || '';
			}
			node = part( 'social-description' );
			if ( node ) {
				node.textContent = social.description || '';
			}
			node = part( 'social-host' );
			if ( node ) {
				node.textContent = social.host || '';
			}
			if ( image && frame ) {
				if ( 'string' === typeof social.image && /^https?:\/\//i.test( social.image ) ) {
					image.setAttribute( 'src', social.image );
					image.hidden = false;
					frame.classList.remove( 'is-empty' );
				} else {
					image.removeAttribute( 'src' );
					image.hidden = true;
					frame.classList.add( 'is-empty' );
				}
			}
		}

		// One row per check: the problems first, then what can be improved. The checks passed are folded behind a row that counts them.
		function groups( kind, checks ) {
			var box = panel.querySelector( '[data-nxp-checks="' + kind + '"]' );
			var open, good, fold, told, passed = 0;
			if ( ! box || ! Array.isArray( checks ) ) {
				return;
			}
			open = box.querySelector( '[data-nxp-list="open"]' );
			good = box.querySelector( '[data-nxp-list="good"]' );
			fold = box.querySelector( '.nxp-passed' );
			told = box.querySelector( '[data-nxp-passed]' );
			if ( ! open || ! good ) {
				return;
			}
			open.textContent = '';
			good.textContent = '';
			[ 'bad', 'warn', 'good' ].forEach( function ( state ) {
				checks.forEach( function ( check ) {
					var item, pill, text;
					if ( ! check || check.state !== state ) {
						return;
					}
					item = document.createElement( 'li' );
					pill = document.createElement( 'span' );
					text = document.createElement( 'span' );
					item.className   = 'nxp-check is-' + state;
					pill.className   = 'nxp-pill';
					pill.textContent = config.states[ state ] || '';
					text.className   = 'nxp-check-text';
					text.textContent = String( check.text );
					item.appendChild( pill );
					item.appendChild( text );
					if ( 'good' === state ) {
						good.appendChild( item );
						passed++;
					} else {
						open.appendChild( item );
					}
				} );
			} );
			// The fold keeps the open or closed state its reader gave it.
			if ( fold ) {
				fold.hidden = 0 === passed;
			}
			if ( told ) {
				told.textContent = fill( 1 === passed ? config.text.passed_one : config.text.passed_many, [ passed ] );
			}
		}

		// The line under "Social preview" and under "Advanced": what applies now, as the fields stand.
		function states( social ) {
			var line, field, own, image, index, follow;
			function choice( id, inherited ) {
				var select = document.getElementById( id );
				if ( ! select || '' === select.value ) {
					return !! inherited;
				}
				return '1' === select.value;
			}

			line = panel.querySelector( '[data-nxp-state="social"]' );
			if ( line ) {
				field = document.getElementById( 'nxp-field-social-title' );
				own   = document.getElementById( 'nxp-field-social-image' );
				if ( social ) {
					hasImage = 'string' === typeof social.image && /^https?:\/\//i.test( social.image );
				}
				image = 'social_image_none';
				if ( own && /^[1-9]\d*$/.test( own.value ) ) {
					image = 'social_image_own';
				} else if ( hasImage ) {
					image = 'social_image_auto';
				}
				line.textContent = config.text[ field && '' !== field.value.trim() ? 'social_title_own' : 'social_title_auto' ] + ' \u00b7 ' + config.text[ image ];
			}

			line = panel.querySelector( '[data-nxp-state="advanced"]' );
			if ( line && config.robots ) {
				index  = ! config.forced && choice( 'nxp-field-index', config.robots.index );
				follow = ! config.forced && choice( 'nxp-field-follow', config.robots.follow );
				field  = document.getElementById( 'nxp-field-canonical' );
				line.textContent = fill( config.text.robots, [ index ? 'index' : 'noindex', follow ? 'follow' : 'nofollow' ] ) + ' \u00b7 ' + config.text[ field && '' !== field.value.trim() ? 'canonical_own' : 'canonical_auto' ];
			}
		}

		function draft() {
			var out = editorText();
			panel.querySelectorAll( '[data-nxp-draft]' ).forEach( function ( field ) {
				// A tick says "1" when it is on and nothing when it is off; its value alone never changes.
				out[ field.getAttribute( 'data-nxp-draft' ) ] = 'checkbox' === field.type ? ( field.checked ? '1' : '' ) : field.value;
			} );
			return out;
		}

		// What the screen holds, for the parts of the box that modules add.
		panel.seosonarDraft = draft;

		function refresh() {
			var data = draft();
			var body = new FormData();
			var mine, signature = JSON.stringify( data );

			if ( signature === lastSent ) {
				return;
			}
			lastSent = signature;
			mine     = ++sequence;

			body.append( 'action', config.action );
			body.append( 'nonce', config.nonce );
			body.append( 'object_type', config.type );
			body.append( 'object_id', config.id );
			Object.keys( data ).forEach( function ( key ) {
				if ( 'string' === typeof data[ key ] ) {
					body.append( 'draft[' + key + ']', data[ key ] );
				}
			} );

			preview.classList.add( 'is-loading' );
			window.fetch( config.url, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
				return response.text();
			} ).then( function ( raw ) {
				var json = null;
				if ( mine !== sequence ) {
					return; // a newer answer is on its way
				}
				try {
					json = JSON.parse( raw );
				} catch ( error ) {
					json = null;
				}
				preview.classList.remove( 'is-loading' );
				if ( json && true === json.success && json.data ) {
					status.textContent = '';
					show( json.data );
					try {
						panel.dispatchEvent( new CustomEvent( 'seosonar:refreshed', { detail: json.data } ) );
					} catch ( error ) {
						// An old browser: the modules wait for their own click.
					}
				} else {
					status.textContent = json && json.data && json.data.message ? String( json.data.message ) : config.text.failed;
				}
			} ).catch( function () {
				if ( mine === sequence ) {
					preview.classList.remove( 'is-loading' );
					status.textContent = config.text.failed;
				}
			} );
		}

		function later() {
			window.clearTimeout( timer );
			timer = window.setTimeout( refresh, WAIT_MS );
		}

		// "Add a related keyphrase": shows the next empty field, and hides itself once the four are shown.
		( function () {
			var add = panel.querySelector( '[data-nxp-related-add]' );
			if ( ! add ) {
				return;
			}
			add.addEventListener( 'click', function () {
				var next = panel.querySelector( '[data-nxp-related-fields] input[hidden]' );
				if ( next ) {
					next.hidden = false;
					next.focus();
				}
				add.hidden = ! panel.querySelector( '[data-nxp-related-fields] input[hidden]' );
			} );
		}() );

		// A keyphrase idea from Google (0.77.0): a click puts the search in the focus keyphrase
		// field when it is empty, otherwise in the next empty related field, and checks the page again.
		panel.addEventListener( 'click', function ( event ) {
			var chip = event.target && event.target.closest ? event.target.closest( '[data-nxp-idea]' ) : null;
			if ( ! chip || ! panel.contains( chip ) ) {
				return;
			}
			var phrase = chip.getAttribute( 'data-nxp-idea' ) || '';
			var focus  = panel.querySelector( '#nxp-field-keyphrase' );
			var target = focus && '' === focus.value.trim() ? focus : null;
			if ( ! target ) {
				var next = panel.querySelector( '[data-nxp-related-fields] input[hidden]' );
				var fields = panel.querySelectorAll( '[data-nxp-related-fields] input[data-nxp-draft]' );
				var empty = null;
				fields.forEach( function ( field ) {
					if ( ! empty && '' === field.value.trim() ) {
						empty = field;
					}
				} );
				target = empty || next;
			}
			if ( ! target ) {
				return;
			}
			target.hidden = false;
			target.value  = phrase;
			var add = panel.querySelector( '[data-nxp-related-add]' );
			if ( add ) {
				add.hidden = ! panel.querySelector( '[data-nxp-related-fields] input[hidden]' );
			}
			chip.hidden = true;
			try {
				target.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			} catch ( error ) {
				later();
			}
			target.focus();
		} );

		// "Suggest from Google": free related-keyphrase ideas from autocomplete, no account
		// and no key. A click asks the server, which asks Google, and shows the answers as
		// chips; a click on a chip drops it into a related slot (the handler just above).
		( function () {
			var go     = panel.querySelector( '[data-nxp-suggest-go]' );
			var out    = panel.querySelector( '[data-nxp-suggest-list]' );
			var status = panel.querySelector( '[data-nxp-suggest-status]' );
			var text   = config.text || {};
			if ( ! go || ! out || ! config.suggest || ! window.fetch || ! window.FormData ) {
				return;
			}
			var busy = false;
			function say( message ) {
				if ( status ) {
					status.textContent = message || '';
				}
			}
			go.addEventListener( 'click', function () {
				if ( busy ) {
					return;
				}
				var focus = panel.querySelector( '#nxp-field-keyphrase' );
				var query = focus ? focus.value.trim() : '';
				if ( '' === query ) {
					say( text.suggest_empty || '' );
					return;
				}
				busy        = true;
				go.disabled = true;
				out.textContent = '';
				say( text.suggest_wait || '' );
				var body = new window.FormData();
				body.append( 'action', config.suggest );
				body.append( 'nonce', config.nonce );
				body.append( 'q', query );
				window.fetch( config.url, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
					return response.json();
				} ).then( function ( json ) {
					busy        = false;
					go.disabled = false;
					var ideas = json && json.success && json.data && Array.isArray( json.data.ideas ) ? json.data.ideas : [];
					if ( ! ideas.length ) {
						say( text.suggest_none || '' );
						return;
					}
					say( '' );
					ideas.forEach( function ( idea ) {
						if ( 'string' !== typeof idea || '' === idea ) {
							return;
						}
						var li     = document.createElement( 'li' );
						var button = document.createElement( 'button' );
						button.type        = 'button';
						button.className   = 'button button-small nxp-suggest-idea';
						button.textContent = idea;
						button.setAttribute( 'data-nxp-idea', idea );
						li.appendChild( button );
						out.appendChild( li );
					} );
				} ).catch( function () {
					busy        = false;
					go.disabled = false;
					say( text.suggest_none || '' );
				} );
			} );
		}() );

		// The remarks under the fields, as the page was when it opened.
		hints( config.hints ? config.hints.first : null );

		// Typing in the panel, or in the classic editor fields.
		panel.addEventListener( 'input', later );
		// A tick of the panel: some browsers only say "change" for it.
		panel.addEventListener( 'change', function ( event ) {
			if ( event && event.target && 'checkbox' === event.target.type && event.target.hasAttribute( 'data-nxp-draft' ) ) {
				later();
			}
		} );
		[ 'title', 'name', 'content', 'excerpt', 'description', 'post_name', 'slug', '_sku', '_global_unique_id', 'nxp-field-mpn' ].forEach( function ( id ) {
			var node = document.getElementById( id );
			if ( node && ! panel.contains( node ) ) {
				node.addEventListener( 'input', later );
				node.addEventListener( 'change', later );
			}
		} );
		// The main image and the gallery of a product change without a word: watch their boxes.
		if ( window.MutationObserver ) {
			[ 'postimagediv', 'woocommerce-product-images' ].forEach( function ( id ) {
				var box = document.getElementById( id );
				if ( box ) {
					new window.MutationObserver( function ( records ) {
						// A remark of this script written in the box is not a change of image.
						var real = records.some( function ( record ) {
							var node = record.target && 1 === record.target.nodeType ? record.target : null;
							var own  = function ( item ) {
								return 1 === item.nodeType && item.classList.contains( 'nxh' );
							};
							if ( node && node.closest( '.nxh' ) ) {
								return false;
							}
							return ! ( record.addedNodes.length + record.removedNodes.length ) || ! Array.prototype.every.call( record.addedNodes, own ) || ! Array.prototype.every.call( record.removedNodes, own );
						} );
						if ( real ) {
							later();
						}
					} ).observe( box, { childList: true, subtree: true } );
				}
			} );
		}
		// The visual editor, once it is ready.
		if ( window.tinymce && window.tinymce.on ) {
			window.tinymce.on( 'AddEditor', function ( event ) {
				if ( event && event.editor && /^(content|excerpt|description)$/.test( event.editor.id ) ) {
					event.editor.on( 'input change keyup', later );
				}
			} );
		}
		// The editor of a page builder that tells its changes itself (Elementor: modules/elementor/elementor.js).
		document.addEventListener( 'seosonar:changed', later );
		// WPBakery Page Builder: its editor writes the text field of the page without a word (no "input", no "change"),
		// and tells its own listeners instead: "shortcodes", each time a block is added, changed, moved or removed.
		// Measured with WPBakery 8.0 (17/11/2026): a heading changed in its editor left the score as it was until the save.
		( function () {
			function listen() {
				try {
					if ( window.vc && window.vc.events && 'function' === typeof window.vc.events.on ) {
						window.vc.events.on( 'shortcodes', later );
						return true;
					}
				} catch ( error ) {
					return false;
				}
				return false;
			}
			if ( ! listen() ) {
				window.addEventListener( 'load', listen );
			}
		}() );
		// The block editor: ask again when its text changed.
		if ( window.wp && window.wp.data && window.wp.data.subscribe ) {
			window.wp.data.subscribe( later );
		}

		// Mobile or desktop.
		// A picture that cannot be loaded leaves its place quietly.
		panel.querySelectorAll( '.nxp-preview img' ).forEach( function ( picture ) {
			var hide = function () {
				picture.hidden = true;
			};
			if ( picture.complete && 0 === picture.naturalWidth ) {
				hide();
			} else {
				picture.addEventListener( 'error', hide );
			}
		} );

		panel.querySelectorAll( '.nxp-view' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var view = 'desktop' === button.getAttribute( 'data-view' ) ? 'desktop' : 'mobile';
				preview.setAttribute( 'data-view', view );
				panel.setAttribute( 'data-nxp-view', view );
				panel.querySelectorAll( '.nxp-view' ).forEach( function ( other ) {
					var current = other === button;
					other.classList.toggle( 'is-current', current );
					other.setAttribute( 'aria-pressed', current ? 'true' : 'false' );
				} );
			} );
		} );

		// Insert variable: at the cursor of its field.
		panel.querySelectorAll( '.nxp-vars' ).forEach( function ( menu ) {
			// Looked for inside the panel only: an ID is not ours alone on a
			// page WordPress and other plugins also write to.
			var name  = menu.getAttribute( 'data-nxp-vars' );
			var field = name ? panel.querySelector( '[id="' + name.replace( /[^a-z0-9_-]/gi, '' ) + '"]' ) : null;
			if ( ! field || 'string' !== typeof field.value ) {
				return;
			}
			menu.addEventListener( 'click', function ( event ) {
				var button = event.target.closest ? event.target.closest( 'button[data-token]' ) : null;
				var token, start, end;
				if ( ! button ) {
					return;
				}
				event.preventDefault();
				token = button.getAttribute( 'data-token' );
				start = 'number' === typeof field.selectionStart ? field.selectionStart : field.value.length;
				end   = 'number' === typeof field.selectionEnd ? field.selectionEnd : field.value.length;
				field.value = field.value.slice( 0, start ) + token + field.value.slice( end );
				menu.removeAttribute( 'open' );
				field.focus();
				field.setSelectionRange( start + token.length, start + token.length );
				later();
			} );
		} );
		// A click elsewhere closes the open menu.
		document.addEventListener( 'click', function ( event ) {
			panel.querySelectorAll( '.nxp-vars[open]' ).forEach( function ( menu ) {
				if ( ! menu.contains( event.target ) ) {
					menu.removeAttribute( 'open' );
				}
			} );
		} );

		// The shared card, as Facebook or as X draws it.
		panel.querySelectorAll( '.nxp-network' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var network = 'x' === button.getAttribute( 'data-network' ) ? 'x' : 'facebook';
				var card    = panel.querySelector( '.nxp-share' );
				if ( card ) {
					card.setAttribute( 'data-network', network );
				}
				panel.querySelectorAll( '.nxp-network' ).forEach( function ( other ) {
					var on = other === button;
					other.classList.toggle( 'is-current', on );
					other.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
				} );
			} );
		} );

		// The lines of the two folded sections follow their fields at once.
		panel.querySelectorAll( '.nxp-fold' ).forEach( function ( fold ) {
			[ 'input', 'change' ].forEach( function ( name ) {
				fold.addEventListener( name, function () {
					states( null );
				} );
			} );
		} );

		// The two lists of checks, each behind its tab.
		panel.classList.add( 'nxp-tabbed' );
		panel.querySelectorAll( '[data-nxp-tab]' ).forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				showTab( tab.getAttribute( 'data-nxp-tab' ) );
			} );
		} );

		// The scores: links to the box in the Publish box, a line of their own in the block editor.
		document.querySelectorAll( 'a.nxp-score[href="#seosonar"]' ).forEach( function ( link ) {
			link.addEventListener( 'click', function ( event ) {
				toBox( event, link.getAttribute( 'data-nxp-score' ) );
			} );
		} );
		if ( 'post' === config.type ) {
			blockEditorLine( config );
		}

		// For modules: what the edit screen holds right now, saved or not.
		window.seosonarPanel = { draft: draft };

		// What the server drew is the saved state: ask only once something differs.
		lastSent = JSON.stringify( draft() );
	}

	function start() {
		document.querySelectorAll( '.seosonar-panel[data-nxp]' ).forEach( setup );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );

/*
 * Sitemaps screen: "Rebuild now" runs one content type after the other and
 * moves a progress bar, without leaving the page. Without JavaScript the
 * button stays a plain link that rebuilds everything in one go.
 */
( function () {
	'use strict';

	var MAX_WAITS = 6;
	var WAIT_MS   = 3000;

	function fill( text, values ) {
		return String( text ).replace( /%(\d)\$s/g, function ( match, number ) {
			var value = values[ parseInt( number, 10 ) - 1 ];
			return undefined === value ? '' : String( value );
		} );
	}

	function setup( button ) {
		var config, box, track, bar, text, built;
		var running = false;

		try {
			config = JSON.parse( button.getAttribute( 'data-nx-rebuild' ) );
		} catch ( error ) {
			return;
		}
		box = document.getElementById( 'nx-sm-progress' );
		if ( ! config || ! Array.isArray( config.steps ) || ! config.steps.length || ! box || ! window.fetch || ! window.FormData ) {
			return;
		}
		track = box.querySelector( '.nx-progress-track' );
		bar   = box.querySelector( '.nx-progress-fill' );
		text  = box.querySelector( '.nx-progress-text' );
		built = document.getElementById( 'nx-sm-built' );

		function row( key ) {
			var rows = document.querySelectorAll( 'tr[data-nx-type]' );
			var i;
			for ( i = 0; i < rows.length; i++ ) {
				if ( rows[ i ].getAttribute( 'data-nx-type' ) === key ) {
					return rows[ i ];
				}
			}
			return null;
		}

		function badge( cell, state, label ) {
			var span = document.createElement( 'span' );
			span.className   = 'nx-badge nx-badge-' + ( /^[a-z]+$/.test( state ) ? state : 'idle' );
			span.textContent = label;
			cell.textContent = '';
			cell.appendChild( span );
		}

		function progress( share ) {
			var percent = Math.max( 0, Math.min( 100, Math.round( share * 100 ) ) );
			bar.style.width = percent + '%';
			track.setAttribute( 'aria-valuenow', String( percent ) );
		}

		function busy( on ) {
			running = on;
			button.classList.toggle( 'is-busy', on );
			if ( on ) {
				button.setAttribute( 'aria-disabled', 'true' );
			} else {
				button.removeAttribute( 'aria-disabled' );
			}
		}

		function stop( message, current, cell, previous ) {
			if ( current ) {
				current.classList.remove( 'is-building' );
			}
			// What the row said before this step: its real state is unchanged or unknown.
			if ( cell && previous ) {
				cell.textContent = '';
				cell.appendChild( previous );
			}
			box.classList.add( 'is-error' );
			text.textContent = message;
			report( config.text.failed, false, [ message ] );
			busy( false );
		}

		function post( key ) {
			var body = new FormData();
			body.append( 'action', config.action );
			body.append( 'nonce', config.nonce );
			body.append( 'key', key );

			return window.fetch( config.url, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
				return response.text().then( function ( raw ) {
					var json = null;
					try {
						json = JSON.parse( raw );
					} catch ( error ) {
						json = null;
					}
					return { status: response.status, json: json };
				} );
			} );
		}

		// What was built, kind by kind, for the report in the corner of the screen.
		var listed = [];
		function report( title, ok, lines ) {
			if ( 'function' === typeof window.seosonarReport && title ) {
				window.seosonarReport( title, ok ? 'ok' : 'error', lines, 'sitemaps' );
			}
		}

		function run( index, waits ) {
			var step    = config.steps[ index ];
			var current = row( step.key );
			var cell    = current ? current.querySelector( '.nx-sm-state' ) : null;
			var before  = cell && cell.firstElementChild ? cell.firstElementChild.cloneNode( true ) : null;

			text.textContent = fill( config.text.building, [ step.label, index + 1, config.steps.length ] );
			if ( current ) {
				current.classList.add( 'is-building' );
				if ( cell ) {
					badge( cell, 'idle', config.text.row );
				}
			}

			post( step.key ).then( function ( answer ) {
				var json = answer.json;
				var data = json && json.data ? json.data : {};
				var urls, files;

				if ( json && true === json.success ) {
					if ( current ) {
						current.classList.remove( 'is-building' );
						urls  = current.querySelector( '.nx-sm-urls' );
						files = current.querySelector( '.nx-sm-files' );
						if ( urls && undefined !== data.urls ) {
							urls.textContent = data.urls;
						}
						if ( files && undefined !== data.files ) {
							files.textContent = data.files;
						}
						if ( cell && data.badge ) {
							badge( cell, String( data.badge.state ), String( data.badge.text ) );
						}
					}
					if ( undefined !== data.urls && config.text.listed ) {
						listed.push( fill( config.text.listed, [ step.label, data.urls ] ) );
					}
					progress( ( index + 1 ) / config.steps.length );

					if ( index + 1 < config.steps.length ) {
						run( index + 1, 0 );
						return;
					}

					box.classList.add( data.problem ? 'is-error' : 'is-done' );
					text.textContent = data.message || '';
					if ( built && data.built ) {
						built.textContent = data.built;
					}
					busy( false );
					if ( data.problem ) {
						report( config.text.failed, false, [ String( data.message || '' ) ] );
					} else {
						if ( data.message ) {
							listed.push( String( data.message ) );
						}
						report( config.text.done, true, listed );
					}
					return;
				}

				// Another build holds the lock (the daily one, say): wait for it.
				if ( data.busy && waits < MAX_WAITS ) {
					text.textContent = config.text.waiting;
					if ( cell && before ) {
						cell.textContent = '';
						cell.appendChild( before );
					}
					window.setTimeout( function () {
						run( index, waits + 1 );
					}, WAIT_MS );
					return;
				}

				if ( data.message ) {
					stop( String( data.message ), current, cell, before );
				} else if ( 403 === answer.status ) {
					stop( config.text.expired, current, cell, before );
				} else {
					stop( fill( config.text.stopped, [ step.label ] ), current, cell, before );
				}
			} ).catch( function () {
				stop( fill( config.text.stopped, [ step.label ] ), current, cell, before );
			} );
		}

		button.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			if ( running ) {
				return;
			}
			busy( true );
			box.hidden = false;
			box.classList.remove( 'is-done', 'is-error' );
			progress( 0 );
			listed = [];
			run( 0, 0 );
		} );
	}

	function start() {
		var button = document.getElementById( 'nx-sm-rebuild' );
		if ( button && button.hasAttribute( 'data-nx-rebuild' ) ) {
			setup( button );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );

/*
 * Choosing an image of the media library: the image a page is shared with,
 * on edit screens, and the default one of the site, in the settings. The
 * field keeps the ID of the image; the server works out its address.
 */
( function () {
	'use strict';

	function keep( box, input, id, url ) {
		var preview = box.querySelector( '[data-nxp-media-preview]' );
		var remove  = box.querySelector( '[data-nxp-media-remove]' );
		input.value = id;
		if ( preview ) {
			if ( 'string' === typeof url && /^https?:\/\//i.test( url ) ) {
				preview.setAttribute( 'src', url );
				preview.hidden = false;
			} else {
				preview.removeAttribute( 'src' );
				preview.hidden = true;
			}
		}
		if ( remove ) {
			remove.hidden = '' === id;
		}
		try {
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		} catch ( error ) {
			// An old browser: the preview follows at the next keystroke.
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		var choose, remove, box, input, frame;
		if ( ! target || ! target.closest ) {
			return;
		}
		choose = target.closest( '[data-nxp-media-choose]' );
		remove = target.closest( '[data-nxp-media-remove]' );
		if ( ! choose && ! remove ) {
			return;
		}
		box   = ( choose || remove ).closest( '[data-nxp-media]' );
		input = box ? box.querySelector( '[data-nxp-media-id]' ) : null;
		if ( ! input ) {
			return;
		}
		event.preventDefault();
		if ( remove ) {
			keep( box, input, '', '' );
			return;
		}
		if ( ! window.wp || ! window.wp.media ) {
			return;
		}
		frame = window.wp.media( {
			title: choose.getAttribute( 'data-title' ) || '',
			button: { text: choose.getAttribute( 'data-button' ) || '' },
			library: { type: 'image' },
			multiple: false
		} );
		frame.on( 'select', function () {
			var picked = frame.state().get( 'selection' ).first();
			var data   = picked && picked.toJSON ? picked.toJSON() : null;
			var id     = data ? parseInt( data.id, 10 ) : 0;
			if ( id > 0 ) {
				keep( box, input, String( id ), data.url );
			}
		} );
		frame.open();
	} );
}() );

/*
 * A form that goes on by itself: the import of a spreadsheet writes its
 * changes in batches; each page sends the next batch until all are written.
 */
( function () {
	var form = document.querySelector( 'form[data-nx-auto]' );
	if ( form ) {
		form.submit();
	}
}() );

/*
 * Setup, step 1: the address of the front is asked only when the site is
 * shown by a separate front.
 */
( function () {
	var radios = document.querySelectorAll( 'input[data-nx-headless]' );
	var row    = document.querySelector( '.nx-setup-headless' );
	if ( ! radios.length || ! row ) {
		return;
	}
	function update() {
		var yes = document.querySelector( 'input[data-nx-headless][value="1"]' );
		row.classList.toggle( 'is-hidden', ! ( yes && yes.checked ) );
	}
	Array.prototype.forEach.call( radios, function ( radio ) {
		radio.addEventListener( 'change', update );
	} );
	update();
}() );

/*
 * A link that makes the server ask someone else and wait for the answer
 * (Google, for a test): once clicked it says so, and a second click does
 * nothing, so the question is asked once.
 */
( function () {
	Array.prototype.forEach.call( document.querySelectorAll( 'a[data-nx-wait]' ), function ( link ) {
		link.addEventListener( 'click', function ( event ) {
			if ( link.getAttribute( 'aria-disabled' ) === 'true' ) {
				event.preventDefault();
				return;
			}
			link.setAttribute( 'aria-disabled', 'true' );
			link.classList.add( 'disabled' );
			link.textContent = link.getAttribute( 'data-nx-wait' );
		} );
	} );
}() );

/*
 * Setup, step 5: while a description is typed, the server says what it
 * gives on the example page. Typing in "My own" also chooses it.
 */
( function () {
	var box = document.querySelector( '[data-nx-tpl]' );
	if ( ! box || ! window.fetch || ! window.URLSearchParams ) {
		return;
	}
	var config;
	try {
		config = JSON.parse( box.getAttribute( 'data-nx-tpl' ) );
	} catch ( error ) {
		return;
	}
	var timers = {};

	function show( out, text ) {
		var empty = '' === text;
		out.hidden = false;
		out.classList.toggle( 'is-empty', empty );
		out.textContent = empty ? out.getAttribute( 'data-nx-tpl-empty' ) : text;
	}

	function ask( input ) {
		var out   = box.querySelector( '[data-nx-tpl-out="' + input.id + '"]' );
		var value = input.value.trim();
		if ( ! out ) {
			return;
		}
		if ( '' === value ) {
			out.hidden = true;
			return;
		}
		var body = new URLSearchParams();
		body.append( 'action', config.action );
		body.append( 'nonce', config.nonce );
		body.append( 'template', value );
		if ( input.hasAttribute( 'data-nx-tpl-term' ) ) {
			body.append( 'term', input.getAttribute( 'data-nx-tpl-term' ) );
		} else {
			body.append( 'type', input.getAttribute( 'data-nx-tpl-type' ) );
		}
		window.fetch( config.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( answer ) {
			// Only the answer to what is in the field now is shown.
			if ( answer && answer.success && answer.data && input.value.trim() === value ) {
				show( out, String( answer.data.text || '' ) );
			}
		} ).catch( function () {} );
	}

	box.addEventListener( 'input', function ( event ) {
		var input = event.target;
		if ( ! input || ! input.id || ! input.hasAttribute || ( ! input.hasAttribute( 'data-nx-tpl-type' ) && ! input.hasAttribute( 'data-nx-tpl-term' ) ) ) {
			return;
		}
		var radio = input.getAttribute( 'data-nx-tpl-radio' );
		radio     = radio ? document.getElementById( radio ) : null;
		if ( radio ) {
			radio.checked = true;
		}
		window.clearTimeout( timers[ input.id ] );
		timers[ input.id ] = window.setTimeout( function () {
			ask( input );
		}, 350 );
	} );
}() );

// The settings save, over AJAX: no page reload, a toast slides in instead. If
// anything goes wrong the form falls back to a normal submit, so a change is
// never lost; with JavaScript off the form posts the usual way.
( function () {
	if ( ! window.fetch || ! window.FormData ) {
		return;
	}
	var url = window.ajaxurl || '/wp-admin/admin-ajax.php';

	/**
	 * The report of an operation, in the corner of the screen: whether it went
	 * well, and when there is more to say, the list of what happened. A plain
	 * "done" leaves by itself; a failure, or a report with a list of several
	 * lines, stays until it is closed.
	 */
	// The reports sit bottom right, above the bar a screen keeps at its bottom
	// ("Save changes", the bar of the Bulk editor), so its buttons stay in reach.
	function placeReports() {
		var wrap = document.getElementById( 'nx-reports' );
		var tall = window.innerHeight;
		var base = window.innerWidth <= 600 ? 12 : 20;
		var lift = base;
		if ( ! wrap ) {
			return;
		}
		Array.prototype.forEach.call( document.querySelectorAll( '.nx-savebar, .nx-bulk-bar' ), function ( bar ) {
			var box = bar.getBoundingClientRect();
			// A bar in sight, in the lower half of the screen, that the reports would cover.
			if ( box.height > 0 && box.top < tall && box.top > tall / 2 && box.bottom > tall - base - wrap.offsetHeight ) {
				lift = Math.max( lift, Math.round( tall - box.top ) + 12 );
			}
		} );
		wrap.style.bottom = lift + 'px';
		wrap.style.maxHeight = Math.max( 120, tall - lift - 46 ) + 'px';
	}
	window.addEventListener( 'resize', placeReports );
	window.addEventListener( 'scroll', placeReports, { passive: true } );
	// A screen moves under a report without scrolling (a note appears under a
	// line, a bar shows up): while a report is shown, its place is checked again.
	var placing = 0;
	function watchReports() {
		var wrap = document.getElementById( 'nx-reports' );
		if ( wrap && wrap.children.length ) {
			placeReports();
			if ( ! placing ) {
				placing = window.setInterval( watchReports, 300 );
			}
		} else if ( placing ) {
			window.clearInterval( placing );
			placing = 0;
		}
	}

	// A screen shown to be read (client mode, 1.0.19): its fields are switched
	// off by the page itself; the links that would run something take no click
	// and leave the keyboard's path. The server refuses them whatever happens here.
	Array.prototype.forEach.call( document.querySelectorAll( '.nx-readonly .nx-readonly-set a[href*="admin-post.php"], .nx-readonly .nx-readonly-set a[href*="_wpnonce="]' ), function ( link ) {
		link.setAttribute( 'aria-disabled', 'true' );
		link.setAttribute( 'tabindex', '-1' );
		link.addEventListener( 'click', function ( event ) {
			event.preventDefault();
		} );
	} );

	/**
	 * Two places (1.0.17). A plain word after a save ("Settings saved", or why
	 * it was refused) is said at the top right, as it always was. The report
	 * of an operation that ran (sitemaps rebuilt, an import, a save of the
	 * Bulk editor) sits at the bottom right, dark, with its list.
	 */
	function toast( message, kind, lines, low ) {
		var id   = low ? 'nx-reports' : 'nx-toasts';
		var wrap = document.getElementById( id );
		if ( ! wrap ) {
			wrap = document.createElement( 'div' );
			wrap.id = id;
			wrap.className = low ? 'nx-toasts nx-reports' : 'nx-toasts';
			document.body.appendChild( wrap );
		}
		var failed = 'error' === kind;
		var list = Array.isArray( lines ) ? lines.filter( function ( line ) {
			return 'string' === typeof line && '' !== line.trim();
		} ).slice( 0, 30 ) : [];
		var node = document.createElement( 'div' );
		node.className = 'nx-toast' + ( failed ? ' is-error' : '' ) + ( list.length ? ' has-lines' : '' );
		node.setAttribute( 'role', failed ? 'alert' : 'status' );
		var icon = document.createElement( 'span' );
		icon.className = 'nx-toast-icon';
		icon.setAttribute( 'aria-hidden', 'true' );
		var body = document.createElement( 'div' );
		body.className = 'nx-toast-body';
		var label = document.createElement( 'span' );
		label.className = 'nx-toast-title';
		label.textContent = message;
		body.appendChild( label );
		if ( list.length ) {
			var ul = document.createElement( 'ul' );
			ul.className = 'nx-toast-lines';
			list.forEach( function ( line ) {
				var li = document.createElement( 'li' );
				li.textContent = line.length > 300 ? line.slice( 0, 297 ) + '…' : line;
				ul.appendChild( li );
			} );
			body.appendChild( ul );
		}
		var close = document.createElement( 'button' );
		close.type = 'button';
		close.className = 'nx-toast-close';
		close.setAttribute( 'aria-label', ( window.seosonarAdmin && window.seosonarAdmin.close ) || 'Close' );
		node.appendChild( icon );
		node.appendChild( body );
		node.appendChild( close );
		wrap.appendChild( node );
		if ( low ) {
			watchReports();
		}
		window.requestAnimationFrame( function () {
			node.classList.add( 'is-in' );
			if ( low ) {
				placeReports();
			}
		} );
		function leave() {
			node.classList.remove( 'is-in' );
			window.setTimeout( function () {
				if ( node.parentNode ) {
					node.parentNode.removeChild( node );
				}
			}, 300 );
		}
		close.addEventListener( 'click', leave );
		// One line is read in a glance; a longer list waits for the reader.
		if ( ! failed && list.length < 2 ) {
			window.setTimeout( leave, list.length ? 8000 : 6000 );
		}
		return node;
	}

	// An operation done again on the same screen (a second save of the Bulk
	// editor, a second rebuild) says its new result in place of the one before:
	// the results of one thing do not pile up over the screen (1.0.19).
	function report( title, kind, lines, source ) {
		var wrap = document.getElementById( 'nx-reports' );
		if ( wrap && 'string' === typeof source && /^[a-z]{1,20}$/.test( source ) ) {
			Array.prototype.forEach.call( wrap.querySelectorAll( '[data-nx-source="' + source + '"]' ), function ( old ) {
				wrap.removeChild( old );
			} );
		}
		var node = toast( title, kind, lines, true );
		if ( node && 'string' === typeof source && /^[a-z]{1,20}$/.test( source ) ) {
			node.setAttribute( 'data-nx-source', source );
		}
		return node;
	}

	// One thing is said once (1.0.18): a notice of the screen whose words were
	// just shown in the corner is taken away. Without JavaScript nothing is
	// shown in the corner, and the notice stays.
	function saidOnce( notice ) {
		if ( notice ) {
			notice.hidden = true;
			notice.classList.add( 'nx-said' );
		}
	}

	// Other scripts of the plugin (the Bulk editor) report the same way.
	window.seosonarReport = report;

	// A field made to be copied (a secret shown once, a line for a .env file) selects its text when it gets the
	// focus (1.11.6: said by an attribute, where an inline handler used to be).
	document.addEventListener( 'focusin', function ( event ) {
		var field = event.target;
		if ( field && field.hasAttribute && field.hasAttribute( 'data-nx-select' ) && 'function' === typeof field.select ) {
			field.select();
		}
	} );

	// What an operation said when the screen was drawn: the server marks its
	// notice with the report, shown here in the corner. Without JavaScript the
	// notice alone says it.
	Array.prototype.forEach.call( document.querySelectorAll( '[data-nx-report]' ), function ( source ) {
		var said = null;
		try {
			said = JSON.parse( source.getAttribute( 'data-nx-report' ) );
		} catch ( error ) {
			said = null;
		}
		if ( said && 'string' === typeof said.title && '' !== said.title ) {
			// A plain save marked so by the server keeps the place of a save: the top.
			toast( said.title, said.ok ? 'ok' : 'error', said.lines, 'top' !== said.place );
			// Said once: the notice it came from leaves the screen.
			if ( source.classList.contains( 'notice' ) ) {
				saidOnce( source );
			}
		}
	} );

	// After a save the screen is loaded again, so that it shows what the server
	// holds and not what was typed. The message and the place on the page are
	// kept for that one load, in the memory of this tab only.
	var BACK = 'seosonarSaved';

	function comeBack( message, address ) {
		var target = null;
		try {
			window.sessionStorage.setItem( BACK, JSON.stringify( { message: String( message ), top: window.pageYOffset || 0 } ) );
		} catch ( error ) {
			// No memory for this tab: the screen still comes back, with its own notice.
		}
		try {
			target = address ? new window.URL( String( address ), window.location.href ) : null;
		} catch ( error ) {
			target = null;
		}
		// Only ever a screen of this very admin: same site, same folder.
		if ( target && target.origin === window.location.origin && target.pathname === window.location.pathname ) {
			window.location.assign( target.href );
		} else {
			window.location.reload();
		}
	}

	/*
	 * The values of the fields of a form, taken from the same form as the
	 * server prints it now: what was typed is replaced by what was kept
	 * (a text cleaned, a number brought back into its limits, a new nonce).
	 * Fields are matched by their name, in their order.
	 */
	function takeValues( form, fresh ) {
		var seen = {};
		Array.prototype.forEach.call( fresh.elements, function ( next ) {
			if ( ! next.name || 'file' === next.type || 'submit' === next.type || 'button' === next.type ) {
				return;
			}
			var nth  = seen[ next.name ] = ( seen[ next.name ] || 0 ) + 1;
			var same = Array.prototype.filter.call( form.elements, function ( one ) {
				return one.name === next.name;
			} );
			var now  = same[ nth - 1 ];
			if ( ! now || now.type !== next.type ) {
				return;
			}
			if ( 'checkbox' === now.type || 'radio' === now.type ) {
				now.checked = next.checked;
			} else if ( 'select-multiple' === now.type ) {
				Array.prototype.forEach.call( now.options, function ( option, index ) {
					option.selected = !! ( next.options[ index ] && next.options[ index ].selected );
				} );
			} else if ( now.value !== next.value ) {
				now.value = next.value;
			}
		} );
	}

	function inPlace( form, message, address, button ) {
		var done = function () {
			form.removeAttribute( 'data-nx-saving' );
			if ( button ) {
				button.disabled = false;
			}
		};
		var shape = form.getAttribute( 'data-nx-shape' );
		var target = null;
		try {
			target = address ? new window.URL( String( address ), window.location.href ) : null;
		} catch ( error ) {
			target = null;
		}
		// Only ever a screen of this very admin, and only when the screen told its shape.
		if ( ! shape || ! window.DOMParser || ! target || target.origin !== window.location.origin || target.pathname !== window.location.pathname ) {
			comeBack( message, address );
			return;
		}
		// Asked "to look": what the screen says once (a key refused, a line left out) is left for the page the person may then be shown.
		var look = new window.URL( target.href );
		look.searchParams.set( 'nx_peek', '1' );
		window.fetch( look.href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } } ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'refused' );
			}
			return response.text();
		} ).then( function ( html ) {
			var fresh = new window.DOMParser().parseFromString( html, 'text/html' );
			var next  = fresh.querySelector( 'form.nx-form[data-nx-shape]' );
			// Anything the server has to say beyond "saved" (a refusal, a report, a warning that was not
			// there), a screen of another shape, or a part of the frame that moved: the page is loaded
			// again, as it always was, and says it there.
			var said  = fresh.querySelector( '.nx-app .notice-error, .nx-app .notice-warning, .nx-app .notice[data-nx-report]' );
			var here  = document.querySelector( '.nx-app .notice-error, .nx-app .notice-warning' );
			var bar   = !! fresh.getElementById( 'wp-admin-bar-seosonar' ) === !! document.getElementById( 'wp-admin-bar-seosonar' );
			// The same screens under every big title, and in the menu of this one: a setting that adds or removes a screen asks for a real page load.
			var menus = function ( root ) {
				return Array.prototype.map.call( root.querySelectorAll( '.nx-tab-item' ), function ( item ) {
					return JSON.parse( item.getAttribute( 'data-nx-screens' ) || '[]' ).length;
				} ).join( ',' ) + '|' + root.querySelectorAll( '.nx-subtab' ).length;
			};
			var tabs  = menus( fresh ) === menus( document );
			if ( ! next || next.getAttribute( 'data-nx-shape' ) !== shape || ( said && ! here ) || ( ! said && here ) || ! bar || ! tabs ) {
				comeBack( message, address );
				return;
			}
			takeValues( form, next );
			done();
			forgetFound();
			toast( String( message ).slice( 0, 220 ), 'ok' );
		} ).catch( function () {
			comeBack( message, address );
		} );
	}

	( function sayResult() {
		var kept = null;
		var raw  = null;
		try {
			raw = window.sessionStorage.getItem( BACK );
			window.sessionStorage.removeItem( BACK );
			kept = raw ? JSON.parse( raw ) : null;
		} catch ( error ) {
			kept = null;
		}
		if ( ! kept || 'object' !== typeof kept ) {
			kept = null;
		}
		// The notice "Settings saved." of the screen: there after a save, with
		// or without this script having sent it.
		var note = document.querySelector( '.notice.nx-saved-note' );
		if ( ! kept && ! note ) {
			return;
		}
		if ( kept && 'number' === typeof kept.top && kept.top > 0 ) {
			window.scrollTo( 0, kept.top );
		}
		// What the server refused in this save (marked "nx-refused") is said in
		// red, in its own words; a standing warning of the screen is not a refusal.
		var refused = document.querySelector( '.notice-error.nx-refused' );
		var words   = refused ? ( refused.textContent || '' ).replace( /\s+/g, ' ' ).trim() : '';
		var saved   = kept && 'string' === typeof kept.message && kept.message ? kept.message : ( note ? ( note.textContent || '' ).replace( /\s+/g, ' ' ).trim() : '' );
		if ( words ) {
			toast( words.length > 400 ? words.slice( 0, 397 ) + '…' : words, 'error' );
			// Said whole at the top: the notice leaves. Cut short: it stays, to be read in full.
			if ( words.length <= 400 ) {
				saidOnce( refused );
			}
		} else if ( saved ) {
			toast( saved.slice( 0, 220 ), 'ok' );
		}
		// Said once, at the top: the notice of the screen leaves, and the mark of
		// the save leaves the address, so that loading the screen again says nothing.
		saidOnce( note );
		try {
			var here = new window.URL( window.location.href );
			if ( note && here.searchParams.has( 'updated' ) && window.history && window.history.replaceState ) {
				here.searchParams.delete( 'updated' );
				window.history.replaceState( window.history.state, '', here.pathname + here.search + here.hash );
			}
		} catch ( error ) {
			// An old browser: the address keeps its mark.
		}
	}() );

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form || ! form.classList || ! form.classList.contains( 'nx-form' ) ) {
			return;
		}
		var action = form.querySelector( 'input[name="action"]' );
		if ( ! action || 'seosonar_save_settings' !== action.value ) {
			return;
		}
		event.preventDefault();
		var data = new window.FormData( form );
		data.set( 'action', 'seosonar_save_settings_ajax' );
		var button = form.querySelector( '[type="submit"]' );
		if ( button ) {
			button.disabled = true;
		}
		form.setAttribute( 'data-nx-saving', '1' );
		window.fetch( url, { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( response ) {
			return response.json();
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				form.removeAttribute( 'data-nx-saving' );
				if ( button ) {
					button.disabled = false;
				}
			}
			if ( json && json.success ) {
				// Saved. What the screen shows comes from the server (a key that was
				// refused, an account now connected, a list made again): the screen
				// is asked for again, at the same place, and says the result there.
				// 1.1.0: asked in the background first. When it has the same shape as
				// the screen shown (only the values of its fields moved), the values
				// are taken from it and the page is not loaded again.
				inPlace( form, ( json.data && json.data.message ) || 'Saved', json.data && json.data.redirect, button );
			} else {
				toast( ( json && json.data && json.data.message ) || 'Could not save', 'error' );
			}
		} ).catch( function () {
			// The network failed: submit the normal way so the change is kept.
			if ( form.submit ) {
				window.HTMLFormElement.prototype.submit.call( form );
			}
		} );
	} );

	/*
	 * 1.1.0. A screen of this admin, asked again in the background: the parts
	 * named are taken from the answer and put in place of the ones shown. Only
	 * for parts the server prints whole and no script holds on to (lists of
	 * links, figures, forms caught by one listener on the document).
	 */
	function freshParts( selectors ) {
		return window.fetch( window.location.href, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } } ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'refused' );
			}
			return response.text();
		} ).then( function ( html ) {
			var fresh = new window.DOMParser().parseFromString( html, 'text/html' );
			selectors.forEach( function ( selector ) {
				var now  = document.querySelector( selector );
				var next = fresh.querySelector( selector );
				if ( now && next ) {
					now.innerHTML = next.innerHTML;
				}
			} );
		} );
	}

	var WORDS = window.seosonarAdmin || {};

	/*
	 * 1.1.0. The text under the title of a card, when it runs over two
	 * lines, is cut at two with a "More" button beside its "Learn more" link.
	 * Without this script the text is shown whole.
	 */
	Array.prototype.forEach.call( document.querySelectorAll( '.nx-app .nx-card-title > p' ), function ( text ) {
		var style = window.getComputedStyle( text );
		var line  = parseFloat( style.lineHeight ) || 20;
		if ( text.scrollHeight < line * 3.4 ) {
			return;
		}
		var row    = document.createElement( 'p' );
		var button = document.createElement( 'button' );
		var more   = text.querySelector( 'a.nx-more' );
		row.className    = 'nx-clamp-row';
		button.type      = 'button';
		button.className = 'button-link nx-clamp-toggle';
		button.textContent = WORDS.more || 'More';
		button.setAttribute( 'aria-expanded', 'false' );
		row.appendChild( button );
		if ( more ) {
			row.appendChild( more );
		}
		text.classList.add( 'nx-clamp' );
		text.parentNode.insertBefore( row, text.nextSibling );
		button.addEventListener( 'click', function () {
			var open = text.classList.toggle( 'is-open' );
			button.textContent = open ? ( WORDS.less || 'Less' ) : ( WORDS.more || 'More' );
			button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		} );
	} );

	/*
	 * 1.1.0. The search of the settings. It knows the screens of the menu
	 * and the fields of the screen shown at once; the fields of the other
	 * screens of "Settings" are read in the background, the first time the
	 * field is used, by asking for those screens as a click would: nothing
	 * the person could not open is ever listed. Kept for the tab.
	 */
	var FOUND = 'seosonarFind:' + ( WORDS.version || '' ) + ':' + ( document.documentElement.lang || '' );

	function forgetFound() {
		try {
			window.sessionStorage.removeItem( FOUND );
		} catch ( error ) {
			// Nothing was kept.
		}
	}

	( function find() {
		var box   = document.querySelector( '[data-nx-find]' );
		var input = box ? box.querySelector( 'input' ) : null;
		var list  = box ? box.querySelector( '[role="listbox"]' ) : null;
		if ( ! box || ! input || ! list ) {
			return;
		}
		var plain = function ( text ) {
			var out = String( text ).toLowerCase();
			return out.normalize ? out.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ) : out;
		};
		var clean = function ( text ) {
			return String( text ).replace( /\s+/g, ' ' ).trim();
		};
		var entries = [];
		var known   = {};
		var add     = function ( label, where, address ) {
			label = clean( label ).slice( 0, 120 );
			var key = label + '|' + address;
			if ( ! label || known[ key ] ) {
				return;
			}
			// Only ever a screen of this very admin, whatever was kept for the tab: same site, same file.
			try {
				var to = new window.URL( String( address ), window.location.href );
				if ( to.origin !== window.location.origin || to.pathname !== window.location.pathname || ! /^seosonar(-[a-z0-9\-]+)?$/.test( to.searchParams.get( 'page' ) || '' ) ) {
					return;
				}
				address = to.href;
			} catch ( error ) {
				return;
			}
			known[ key ] = true;
			entries.push( { label: label, where: clean( where ).slice( 0, 60 ), address: address, plain: plain( label + ' ' + where ) } );
		};
		// What a screen holds: its cards and its fields, each at its place when it has one.
		var read = function ( root, where, address ) {
			var base = address.split( '#' )[0];
			Array.prototype.forEach.call( root.querySelectorAll( '.nx-option-name[for], .nx-field-label label[for]' ), function ( label ) {
				add( label.textContent, where, base + '#' + label.getAttribute( 'for' ) );
			} );
			Array.prototype.forEach.call( root.querySelectorAll( '.nx-card-head h2' ), function ( title ) {
				add( title.textContent, where, base );
			} );
		};
		var screens = [];
		Array.prototype.forEach.call( document.querySelectorAll( '.nx-tabs .nx-tab-item' ), function ( item ) {
			var tab   = item.querySelector( '.nx-tab' );
			var group = tab ? clean( tab.textContent ) : '';
			// The screens of each big title, given as data since 1.3.1 (the list that opened under the title is gone).
			var links = [];
			try {
				links = JSON.parse( item.getAttribute( 'data-nx-screens' ) || '[]' );
			} catch ( e ) {
				links = [];
			}
			if ( ! Array.isArray( links ) ) {
				links = [];
			}
			if ( ! links.length && tab ) {
				add( group, '', tab.href );
			}
			links.forEach( function ( link ) {
				if ( ! link || 'string' !== typeof link.t || 'string' !== typeof link.u ) {
					return;
				}
				add( link.t, group, link.u );
				screens.push( { title: clean( link.t ), address: link.u, deep: 'settings' === item.getAttribute( 'data-nx-group' ), here: !! link.c } );
			} );
		} );
		var title = document.querySelector( '.nx-app h1.nx-title' );
		read( document.querySelector( '.nx-main' ) || document, title ? title.textContent : '', window.location.href );

		var crawled = false;
		var crawl   = function () {
			if ( crawled || ! window.fetch || ! window.DOMParser ) {
				return;
			}
			crawled = true;
			try {
				var kept = JSON.parse( window.sessionStorage.getItem( FOUND ) || 'null' );
				if ( kept && kept.length ) {
					kept.forEach( function ( one ) {
						add( one[0], one[1], one[2] );
					} );
					return;
				}
			} catch ( error ) {
				// Read again.
			}
			var todo  = screens.filter( function ( screen ) {
				return screen.deep && ! screen.here;
			} );
			var first = entries.length;
			var next  = function () {
				var screen = todo.shift();
				if ( ! screen ) {
					try {
						window.sessionStorage.setItem( FOUND, JSON.stringify( entries.slice( first ).map( function ( one ) {
							return [ one.label, one.where, one.address ];
						} ) ) );
					} catch ( error ) {
						// Read again next time.
					}
					return;
				}
				window.fetch( screen.address, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } } ).then( function ( response ) {
					return response.ok ? response.text() : '';
				} ).then( function ( html ) {
					var page = html ? new window.DOMParser().parseFromString( html, 'text/html' ) : null;
					// Locked: the screens are behind the lock, there is nothing more to read.
					if ( page && page.querySelector( '.nx-lock-screen' ) ) {
						todo = [];
					} else if ( page && page.querySelector( '.nx-main' ) ) {
						read( page.querySelector( '.nx-main' ), screen.title, screen.address );
					}
					show();
					next();
				} ).catch( next );
			};
			next();
		};

		var active = -1;
		var shown  = [];
		var close  = function () {
			list.hidden = true;
			list.innerHTML = '';
			shown  = [];
			active = -1;
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
		};
		var mark = function ( index ) {
			active = index;
			Array.prototype.forEach.call( list.children, function ( item, at ) {
				item.classList.toggle( 'is-active', at === index );
				item.setAttribute( 'aria-selected', at === index ? 'true' : 'false' );
			} );
			if ( index >= 0 && list.children[ index ] ) {
				input.setAttribute( 'aria-activedescendant', list.children[ index ].id );
			}
		};
		function show() {
			var asked = plain( clean( input.value ) );
			if ( asked.length < 2 || document.activeElement !== input ) {
				close();
				return;
			}
			var words = asked.split( ' ' );
			shown = entries.filter( function ( one ) {
				return words.every( function ( word ) {
					return one.plain.indexOf( word ) !== -1;
				} );
			} ).sort( function ( a, b ) {
				return ( 0 === plain( a.label ).indexOf( asked ) ? 0 : 1 ) - ( 0 === plain( b.label ).indexOf( asked ) ? 0 : 1 );
			} ).slice( 0, 8 );
			list.innerHTML = '';
			if ( ! shown.length ) {
				var none = document.createElement( 'li' );
				none.className   = 'nx-find-none';
				none.textContent = WORDS.nothing || 'Nothing found';
				list.appendChild( none );
			}
			shown.forEach( function ( one, index ) {
				var item  = document.createElement( 'li' );
				var link  = document.createElement( 'a' );
				var where = document.createElement( 'span' );
				item.id = 'nx-find-' + index;
				item.setAttribute( 'role', 'option' );
				link.href = one.address;
				link.textContent  = one.label;
				where.className   = 'nx-find-where';
				where.textContent = one.where;
				link.appendChild( where );
				item.appendChild( link );
				list.appendChild( item );
			} );
			list.hidden = false;
			input.setAttribute( 'aria-expanded', 'true' );
			mark( shown.length ? 0 : -1 );
		}
		var go = function ( one ) {
			if ( ! one ) {
				return;
			}
			var same = one.address.split( '#' )[0] === window.location.href.split( '#' )[0];
			window.location.assign( one.address );
			if ( same ) {
				close();
				input.value = '';
				input.blur();
				found();
			}
		};
		input.addEventListener( 'focus', function () {
			crawl();
			show();
		} );
		input.addEventListener( 'input', show );
		input.addEventListener( 'keydown', function ( event ) {
			if ( 'ArrowDown' === event.key && shown.length ) {
				event.preventDefault();
				mark( ( active + 1 ) % shown.length );
			} else if ( 'ArrowUp' === event.key && shown.length ) {
				event.preventDefault();
				mark( ( active - 1 + shown.length ) % shown.length );
			} else if ( 'Enter' === event.key ) {
				event.preventDefault();
				go( shown[ active ] );
			} else if ( 'Escape' === event.key ) {
				input.value = '';
				close();
			}
		} );
		list.addEventListener( 'mousedown', function ( event ) {
			// The click must reach the link before the field loses the focus and the list closes.
			event.preventDefault();
		} );
		list.addEventListener( 'click', function ( event ) {
			var item = event.target.closest ? event.target.closest( 'li[role="option"]' ) : null;
			if ( item ) {
				event.preventDefault();
				go( shown[ Array.prototype.indexOf.call( list.children, item ) ] );
			}
		} );
		input.addEventListener( 'blur', function () {
			window.setTimeout( close, 120 );
		} );
		// "/" goes to the search, as on many sites, unless something is being typed.
		document.addEventListener( 'keydown', function ( event ) {
			var at = event.target;
			if ( '/' === event.key && ! event.ctrlKey && ! event.metaKey && ! event.altKey && at && ! /^(INPUT|TEXTAREA|SELECT)$/.test( at.tagName ) && ! at.isContentEditable ) {
				event.preventDefault();
				input.focus();
			}
		} );
	}() );

	// The field a search led to (the address ends with its name) is brought into view and marked for a moment.
	function found() {
		var name = window.location.hash ? window.location.hash.slice( 1 ) : '';
		var at   = name && /^[A-Za-z][\w\-]*$/.test( name ) ? document.getElementById( name ) : null;
		var app  = document.querySelector( '.nx-app' );
		if ( ! at || ! app || ! app.contains( at ) ) {
			return;
		}
		var row = ( at.closest && at.closest( '.nx-option, .nx-field' ) ) || at;
		if ( row.scrollIntoView ) {
			row.scrollIntoView( { block: 'center' } );
		}
		row.classList.add( 'nx-found' );
		window.setTimeout( function () {
			row.classList.remove( 'nx-found' );
		}, 2600 );
	}
	found();

	// A button that starts something long says so once clicked, and cannot be clicked twice (1.2.0).
	document.addEventListener( 'submit', function ( event ) {
		var button = event.target && event.target.querySelector ? event.target.querySelector( 'button[data-nx-wait]' ) : null;
		if ( button ) {
			window.setTimeout( function () {
				button.textContent = button.getAttribute( 'data-nx-wait' );
				button.disabled = true;
			}, 0 );
		}
	} );

	// A section that folds under its title stays as the person left it.
	Array.prototype.forEach.call( document.querySelectorAll( 'details[data-nx-fold]' ), function ( fold ) {
		var key = 'seosonarFold:' + fold.getAttribute( 'data-nx-fold' );
		try {
			if ( '1' === window.localStorage.getItem( key ) ) {
				fold.open = true;
			}
		} catch ( error ) {
			// No memory in this browser: the section opens closed.
		}
		fold.addEventListener( 'toggle', function () {
			try {
				window.localStorage.setItem( key, fold.open ? '1' : '0' );
			} catch ( error ) {
				// Nothing to keep it in.
			}
		} );
	} );

	// The switch of a module, on the dashboard: turned without loading the page again. The parts of the
	// dashboard that depend on it (the cards, the count, the tiles, the tasks, the menu) are asked again.
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form || ! form.classList || ! form.classList.contains( 'nx-module-switch' ) || ! window.fetch || ! window.DOMParser ) {
			return;
		}
		var action = form.querySelector( 'input[name="action"]' );
		var named  = form.querySelector( 'input[name="seosonar_module"]' );
		if ( ! action || 'seosonar_toggle_module' !== action.value || ! named ) {
			return;
		}
		event.preventDefault();
		var plain  = function () {
			window.HTMLFormElement.prototype.submit.call( form );
		};
		var module = named.value;
		var button = form.querySelector( '[type="submit"]' );
		var data   = new window.FormData( form );
		data.set( 'action', 'seosonar_toggle_module_ajax' );
		if ( button ) {
			button.disabled = true;
		}
		window.fetch( url, { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( response ) {
			return response.json();
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				if ( button ) {
					button.disabled = false;
				}
				toast( ( json && json.data && json.data.message ) || 'Could not save', 'error' );
				return null;
			}
			forgetFound();
			return freshParts( [ '[data-nx-modules] .nx-modules', '[data-nx-modules] .nx-fold-count', '.nx-tiles', '[data-nx-tasks]', '.nx-tabs' ] ).then( function () {
				toast( ( json.data && json.data.message ) || 'Switched', 'ok' );
				var again = document.querySelector( '.nx-module-switch input[name="seosonar_module"][value="' + module.replace( /[^a-z0-9_]/g, '' ) + '"]' );
				var focus = again && again.form ? again.form.querySelector( '[type="submit"]' ) : null;
				if ( focus ) {
					focus.focus();
				}
			} );
		} ).catch( plain );
	} );

	// The lock screen: unlock and "forgot password" go through AJAX too, so a
	// wrong password or answer shows a toast without reloading and losing what
	// was typed. On success we move to the now-open settings; when the 24-hour
	// block kicks in we reload so the full block screen (with the wp-config way
	// out) is shown.
	var lockActions = {
		seosonar_lock_unlock: 'seosonar_lock_unlock_ajax',
		seosonar_lock_recover: 'seosonar_lock_recover_ajax'
	};
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form || ! form.classList || ! form.classList.contains( 'nx-lock-form' ) ) {
			return;
		}
		var action = form.querySelector( 'input[name="action"]' );
		var ajaxAction = action ? lockActions[ action.value ] : null;
		if ( ! ajaxAction ) {
			return;
		}
		event.preventDefault();
		var data = new window.FormData( form );
		data.set( 'action', ajaxAction );
		var button = form.querySelector( '[type="submit"]' );
		if ( button ) {
			button.disabled = true;
		}
		window.fetch( url, { method: 'POST', body: data, credentials: 'same-origin' } ).then( function ( response ) {
			return response.json();
		} ).then( function ( json ) {
			if ( json && json.success ) {
				toast( ( json.data && json.data.message ) || 'OK', 'ok' );
				var go = json.data && json.data.redirect;
				window.setTimeout( function () {
					if ( go ) {
						window.location.assign( go );
					} else {
						window.location.reload();
					}
				}, 650 );
				return;
			}
			toast( ( json && json.data && json.data.message ) || 'Error', 'error' );
			if ( json && json.data && json.data.blocked ) {
				window.setTimeout( function () {
					window.location.reload();
				}, 1200 );
			} else if ( button ) {
				button.disabled = false;
			}
		} ).catch( function () {
			// The network failed: submit the normal way (the no-JS flow).
			if ( form.submit ) {
				window.HTMLFormElement.prototype.submit.call( form );
			}
		} );
	} );
}() );

// A show/hide eye on the lock password fields (class nx-pass). With JavaScript
// off the fields are plain password inputs, as before.
( function () {
	function enhance( input ) {
		if ( ! input || input.dataset.nxEye || ! input.parentNode ) {
			return;
		}
		input.dataset.nxEye = '1';
		var wrap = document.createElement( 'span' );
		wrap.className = 'nx-pass-wrap';
		input.parentNode.insertBefore( wrap, input );
		wrap.appendChild( input );
		var btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'nx-pass-eye';
		btn.setAttribute( 'aria-label', 'Show password' );
		if ( input.disabled ) {
			btn.disabled = true;
		}
		var icon = document.createElement( 'span' );
		icon.className = 'dashicons dashicons-visibility';
		icon.setAttribute( 'aria-hidden', 'true' );
		btn.appendChild( icon );
		wrap.appendChild( btn );
		btn.addEventListener( 'click', function () {
			var show = 'password' === input.type;
			input.type = show ? 'text' : 'password';
			icon.className = 'dashicons ' + ( show ? 'dashicons-hidden' : 'dashicons-visibility' );
			btn.setAttribute( 'aria-label', show ? 'Hide password' : 'Show password' );
		} );
	}
	function run() {
		var list = document.querySelectorAll( 'input.nx-pass' );
		for ( var i = 0; i < list.length; i++ ) {
			enhance( list[ i ] );
		}
	}
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', run );
	} else {
		run();
	}
}() );

// Import screen: the "Replace" confirmation box shows only once Replace is ticked,
// so it never pushes the Import button out of view in its own column.
( function () {
	document.addEventListener( 'change', function ( event ) {
		var box = event.target;
		if ( ! box || ! box.matches || ! box.matches( 'input[data-nx-replace]' ) ) {
			return;
		}
		var form = box.closest ? box.closest( 'form' ) : null;
		var wrap = form ? form.querySelector( '.nx-confirm-wrap' ) : null;
		if ( ! wrap ) {
			return;
		}
		wrap.hidden = ! box.checked;
		if ( box.checked ) {
			var field = wrap.querySelector( 'input' );
			if ( field ) {
				field.focus();
			}
		}
	} );
}() );
