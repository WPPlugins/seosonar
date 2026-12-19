/* SEOsonar in the editor of Elementor: a button in Elementor's top bar opens the SEO panel, the panel reads the page as
   the editor shows it, saved or not, and it is saved when the page is. Measured with Elementor 4.4.1 (17/11/2026). */
( function () {
	'use strict';

	var config = window.seosonarElementor;
	var MAX_HTML = 400000;
	// What Elementor adds to the page while it is edited, and a visitor never sees: handles, "Drag widget here", empty places.
	var EDITOR_ONLY = '.elementor-element-overlay, .elementor-editor-element-settings, .elementor-add-section, .elementor-add-section-inline, .ui-resizable-handle, .elementor-empty-view, .elementor-first-add, .elementor-widget-empty-icon, .elementor-background-overlay, .elementor-shape, script, style, noscript, template';
	var drawer, form, foot, isOpen = false, touched = false, told = [], timer = null, observer = null, lastFocus = null;

	if ( ! config || ! config.id ) {
		return;
	}

	/* The page inside the preview of the editor. */
	function page() {
		var doc;
		try {
			doc = window.elementor && window.elementor.$previewContents && window.elementor.$previewContents[ 0 ];
			return doc && doc.querySelector ? doc.querySelector( '.elementor-' + config.id ) : null;
		} catch ( error ) {
			return null;
		}
	}

	/* Its HTML, as a visitor will get it: without what belongs to the editor. */
	function html() {
		var root = page();
		var copy, out;
		if ( ! root ) {
			return null;
		}
		copy = root.cloneNode( true );
		copy.querySelectorAll( EDITOR_ONLY ).forEach( function ( node ) {
			if ( node.parentNode ) {
				node.parentNode.removeChild( node );
			}
		} );
		out = copy.innerHTML;
		// A page too long to be sent while it is typed: the checks then show the saved state.
		return out.length > MAX_HTML ? null : out;
	}

	/* A setting of the page, kept by Elementor (its title, its main image). */
	function setting( name ) {
		try {
			return window.elementor.settings.page.model.get( name );
		} catch ( error ) {
			return undefined;
		}
	}

	/* What the editor holds right now: the panel asks here (assets/admin.js, editorText). */
	window.seosonarEditorSource = function () {
		var out = {};
		var content, title, excerpt, image;
		// While another document is edited in the same editor (a header, a footer), the panel keeps the saved state of its page.
		try {
			if ( Number( window.elementor.documents.getCurrent().id ) !== Number( config.id ) ) {
				return out;
			}
		} catch ( error ) {
			return out;
		}
		content = html();
		title   = setting( 'post_title' );
		excerpt = setting( 'post_excerpt' );
		image   = setting( 'post_featured_image' );
		if ( 'string' === typeof content ) {
			out.content = content;
		}
		if ( 'string' === typeof title ) {
			out.title = title;
		}
		if ( 'string' === typeof excerpt ) {
			out.excerpt = excerpt;
		}
		if ( image && 'object' === typeof image && undefined !== image.id ) {
			out.featured_image = String( image.id || '' );
		}
		return out;
	};

	/* Something changed in the editor: the panel is told, once the typing pauses. A closed panel asks the server nothing:
	   it catches up when it is opened. */
	function changed() {
		window.clearTimeout( timer );
		if ( ! isOpen ) {
			return;
		}
		timer = window.setTimeout( function () {
			try {
				document.dispatchEvent( new CustomEvent( 'seosonar:changed' ) );
			} catch ( error ) {
				// An old browser: the panel shows the saved state.
			}
		}, 300 );
	}

	/* Watches the page in the preview: every change of the editor ends there, whatever made it. */
	function watch() {
		var doc;
		if ( observer ) {
			observer.disconnect();
			observer = null;
		}
		try {
			doc = window.elementor.$previewContents[ 0 ];
		} catch ( error ) {
			doc = null;
		}
		if ( ! doc || ! doc.body || ! window.MutationObserver ) {
			return;
		}
		observer = new window.MutationObserver( changed );
		observer.observe( doc.body, { childList: true, subtree: true, characterData: true } );
		changed();
	}

	function tell() {
		told.forEach( function ( listener ) {
			listener( isOpen );
		} );
	}

	function place() {
		var bar = document.getElementById( 'elementor-editor-wrapper-v2' );
		var height = bar ? Math.round( bar.getBoundingClientRect().height ) : 0;
		drawer.style.top = ( height > 0 && height < 200 ? height : 0 ) + 'px';
	}

	function open( state ) {
		if ( ! drawer || state === isOpen ) {
			return;
		}
		isOpen = state;
		if ( state ) {
			lastFocus = document.activeElement;
			place();
			drawer.hidden = false;
			drawer.querySelector( '[data-nxe-close]' ).focus();
			changed();
		} else {
			drawer.hidden = true;
			if ( lastFocus && lastFocus.focus && document.body.contains( lastFocus ) ) {
				lastFocus.focus();
			}
		}
		tell();
	}

	/* The SEO score of the page as the panel shows it right now: good, warn, bad, or nothing when it is not known.
	   The panel is printed with the score of the page as it was saved, so the dot is right before the panel is ever opened. */
	var DOT = { good: '#22c55e', warn: '#f59e0b', bad: '#ef4444' };
	function scoreNow() {
		var node = document.querySelector( '#seosonar-elementor [data-nxp-score="seo"]' );
		var found = '';
		if ( node ) {
			[ 'good', 'warn', 'bad' ].forEach( function ( state ) {
				if ( node.classList.contains( 'is-' + state ) ) {
					found = state;
				}
			} );
		}
		return found;
	}

	/* The icon of SEOsonar for Elementor's top bar: the plugin's own drawing, in the colour of the icons around it, and a
	   small dot for the SEO score of the page (green, orange, red). Until 0.61.0 it was three bars, which said "figures"
	   more than "SEOsonar" among the icons of that bar (Kais, 17/11/2026). An install without the drawing keeps the bars. */
	function icon( React ) {
		var Svg = window.elementorV2 && window.elementorV2.ui && window.elementorV2.ui.SvgIcon ? window.elementorV2.ui.SvgIcon : 'svg';
		return function SeosonarIcon( props ) {
			var state = scoreNow();
			if ( 'string' !== typeof config.icon || '' === config.icon ) {
				return React.createElement(
					Svg,
					Object.assign( { viewBox: '0 0 24 24' }, props ),
					React.createElement( 'rect', { x: 3, y: 14, width: 4.5, height: 7, rx: 1.4, fill: 'currentColor' } ),
					React.createElement( 'rect', { x: 9.75, y: 9, width: 4.5, height: 12, rx: 1.4, fill: 'currentColor' } ),
					React.createElement( 'rect', { x: 16.5, y: 4, width: 4.5, height: 17, rx: 1.4, fill: 'currentColor' } )
				);
			}
			return React.createElement(
				Svg,
				Object.assign( { viewBox: '0 0 96 96' }, props ),
				React.createElement( 'path', { d: config.icon, fill: 'currentColor' } ),
				DOT[ state ] ? React.createElement( 'circle', { cx: 80, cy: 80, r: 15, fill: DOT[ state ], 'data-nxe-dot': state } ) : null
			);
		};
	}

	/* The button: in Elementor's top bar, beside "Structure", through the door Elementor gives to other plugins. */
	function button() {
		var bar   = window.elementorV2 && window.elementorV2.editorAppBar;
		var React = window.React;
		var Icon, fallback;
		if ( bar && bar.utilitiesMenu && 'function' === typeof bar.utilitiesMenu.registerToggleAction && React && React.useState && React.useEffect ) {
			try {
				Icon = icon( React );
				bar.utilitiesMenu.registerToggleAction( {
					id: 'seosonar',
					priority: 20,
					useProps: function () {
						var state = React.useState( isOpen );
						// The score of the page: when the panel paints a new one, the button is drawn again and its dot follows.
						var score = React.useState( scoreNow() );
						React.useEffect( function () {
							var listener = function ( now ) {
								state[ 1 ]( now );
							};
							var painted = function ( event ) {
								if ( event && event.detail && 'seo' === event.detail.kind ) {
									score[ 1 ]( scoreNow() + ':' + Date.now() );
								}
							};
							told.push( listener );
							document.addEventListener( 'seosonar-score', painted );
							return function () {
								told = told.filter( function ( one ) {
									return one !== listener;
								} );
								document.removeEventListener( 'seosonar-score', painted );
							};
						}, [] );
						return {
							title: config.text.title,
							icon: Icon,
							selected: state[ 0 ],
							onClick: function () {
								open( ! isOpen );
							}
						};
					}
				} );
				return;
			} catch ( error ) {
				// An Elementor without that door: the button below.
			}
		}
		// An older Elementor, without that top bar: a button of our own, at the bottom of the screen.
		fallback = document.createElement( 'button' );
		fallback.type = 'button';
		fallback.className = 'nxe-open';
		fallback.textContent = config.text.title;
		fallback.addEventListener( 'click', function () {
			open( ! isOpen );
		} );
		document.body.appendChild( fallback );
	}

	function failed( message ) {
		var text = message || config.text.failed;
		foot.textContent = text;
		foot.classList.add( 'is-error' );
		try {
			window.elementor.notifications.showToast( { message: text } );
		} catch ( error ) {
			open( true );
		}
	}

	/* Elementor saved the page with a request of its own: the panel follows with its fields. */
	function save( status ) {
		var body, wasTouched = touched;
		if ( 'autosave' === status || ! form || ! window.fetch || ! window.FormData ) {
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
				foot.textContent = foot.getAttribute( 'data-nxe-text' );
				return;
			}
			touched = touched || wasTouched;
			failed( json && json.data && json.data.message ? String( json.data.message ) : '' );
		} ).catch( function () {
			touched = touched || wasTouched;
			failed( '' );
		} );
	}

	function hookSave() {
		var Hook;
		try {
			// eslint-disable-next-line no-undef
			Hook = class extends $e.modules.hookData.After {
				getCommand() {
					return 'document/save/save';
				}
				getId() {
					return 'seosonar-save-panel';
				}
				apply( args ) {
					// Another document saved in the same editor (the settings of the site, a header): not this page.
					if ( args && args.document && args.document.id && Number( args.document.id ) !== Number( config.id ) ) {
						return;
					}
					save( args && args.status );
				}
			};
			window.$e.hooks.registerDataAfter( new Hook() );
		} catch ( error ) {
			// An Elementor without that hook: the older signal of a save.
			try {
				window.elementor.channels.editor.on( 'saved', function ( data ) {
					save( data && data.status );
				} );
			} catch ( second ) {
				failed( '' );
			}
		}
	}

	/* A field of the panel changed: Elementor lights its Publish or Update button, as for any change of the page. */
	function touch() {
		touched = true;
		try {
			window.$e.internal( 'document/save/set-is-modified', { status: true } );
		} catch ( error ) {
			// The button stays as it is; the panel is still saved with the next save.
		}
	}

	function start() {
		drawer = document.getElementById( 'seosonar-elementor' );
		form   = drawer ? drawer.querySelector( '[data-nxe-form]' ) : null;
		foot   = drawer ? drawer.querySelector( '[data-nxe-foot]' ) : null;
		if ( ! drawer || ! form || ! foot ) {
			return;
		}
		foot.setAttribute( 'data-nxe-text', foot.textContent );
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
		} );
		form.addEventListener( 'input', touch );
		form.addEventListener( 'change', touch );
		drawer.querySelector( '[data-nxe-close]' ).addEventListener( 'click', function () {
			open( false );
		} );
		drawer.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				event.stopPropagation();
				open( false );
			}
		} );
		window.addEventListener( 'resize', place );
	}

	button();
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}

	/* Elementor is ready, now or later; its preview is loaded again after some changes. */
	function ready() {
		hookSave();
		watch();
		try {
			window.elementor.on( 'preview:loaded', watch );
			window.elementor.on( 'document:loaded', watch );
			window.elementor.settings.page.model.on( 'change', changed );
		} catch ( error ) {
			// The panel then follows the preview only.
		}
	}
	if ( window.elementor && window.elementor.loaded ) {
		ready();
	} else if ( window.jQuery ) {
		window.jQuery( window ).on( 'elementor:loaded elementor:init', function () {
			try {
				window.elementor.on( 'preview:loaded', function once() {
					window.elementor.off( 'preview:loaded', once );
					ready();
				} );
			} catch ( error ) {
				// No editor: nothing to follow.
			}
		} );
	}
}() );
