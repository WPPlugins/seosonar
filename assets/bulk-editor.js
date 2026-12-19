/**
 * Bulk editor: the SEO title, meta description, focus keyphrase and index
 * rule of many pages, typed in one grid.
 *
 * Nothing is saved while the person types. The cells they changed are
 * marked, and one button sends them all, in small groups. A line that
 * cannot be saved keeps what was typed and says why.
 *
 * Every text that comes from the site is put on the screen as text, never
 * as markup. No library: the grid is this file.
 */
( function () {
	'use strict';

	var root = document.querySelector( '[data-nx-bulk]' );
	if ( ! root ) {
		return;
	}
	var cfg;
	try {
		cfg = JSON.parse( root.getAttribute( 'data-nx-bulk' ) );
	} catch ( e ) {
		return;
	}
	var T = cfg.text;
	var FIELDS = [ 'title', 'description', 'keyphrase', 'index' ];

	var ui = {
		kind: root.querySelector( '[data-nx-bulk-kind]' ),
		which: root.querySelector( '[data-nx-bulk-which]' ),
		search: root.querySelector( '[data-nx-bulk-search]' ),
		per: root.querySelector( '[data-nx-bulk-per]' ),
		show: root.querySelector( '[data-nx-bulk-show]' ),
		status: root.querySelector( '[data-nx-bulk-status]' ),
		list: root.querySelector( '[data-nx-bulk-list]' ),
		pager: root.querySelector( '[data-nx-bulk-pager]' ),
		bar: root.querySelector( '[data-nx-bulk-bar]' )
	};

	var state = {
		// What the grid on the screen was asked with.
		kind: '',
		which: 'all',
		search: '',
		per: 25,
		page: 1,
		pages: 1,
		total: 0,
		limits: { title: 60, description: 160, added: 0 },
		views: [],
		busy: false
	};

	/* ---------- Small helpers ---------- */

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( undefined !== text && null !== text ) {
			node.textContent = String( text );
		}
		return node;
	}

	function fill( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var plain = 0;
		return String( template ).replace( /%(?:(\d+)\$)?[sd]/g, function ( match, index ) {
			var at = index ? parseInt( index, 10 ) - 1 : plain++;
			return undefined === args[ at ] ? '' : String( args[ at ] );
		} );
	}

	/**
	 * An address as the server gives it: http or https, nothing else.
	 */
	function web( url ) {
		return 'string' === typeof url && /^https?:\/\//i.test( url ) ? url : '';
	}

	function say( text, tone ) {
		ui.status.textContent = text || '';
		ui.status.classList.toggle( 'is-bad', 'bad' === tone );
		ui.status.classList.toggle( 'is-good', 'good' === tone );
	}

	function size( text ) {
		return Array.from( String( text ) ).length;
	}

	function post( action, kind, data ) {
		var body = new URLSearchParams();
		body.append( 'action', cfg.actions[ action ] );
		body.append( 'nonce', cfg.nonce );
		body.append( 'kind', kind );
		Object.keys( data || {} ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );
		return fetch( cfg.url, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.text().then( function ( text ) {
					var json = null;
					try {
						json = JSON.parse( text );
					} catch ( e ) {
						json = null;
					}
					return { ok: !! ( json && json.success ), status: response.status, data: json && json.data ? json.data : {} };
				} );
			} )
			.catch( function () {
				return { ok: false, status: 0, data: {} };
			} );
	}

	/* ---------- One line ---------- */

	/**
	 * What a cell holds as the person left it, the way the server keeps
	 * it: spaces at both ends do not count.
	 */
	function typed( view, field ) {
		var value = view.cells[ field ].value;
		return 'index' === field ? value : value.replace( /\s+/g, ' ' ).trim();
	}

	function changedFields( view ) {
		return FIELDS.filter( function ( field ) {
			return typed( view, field ) !== String( view.row[ field ] );
		} );
	}

	/**
	 * The counter of a title or a description.
	 *
	 * A cell left as it is stored shows the length of what search engines
	 * get, worked out by the server. A cell being typed shows the length
	 * of the typed text, plus the site name a title gets, unless the page
	 * leaves that name out. A text with variables cannot be counted before
	 * it is saved.
	 */
	function count( view, field ) {
		var out = view.counts[ field ];
		var limit = state.limits[ field ];
		var value = typed( view, field );
		var length;

		out.classList.remove( 'is-over', 'is-note' );
		if ( value === String( view.row[ field ] ) ) {
			length = size( view.row.now[ field ] );
		} else if ( '' === value ) {
			length = size( view.row.auto[ field ] );
		} else if ( /%[a-z0-9_]+%/i.test( value ) ) {
			out.textContent = T.variables;
			out.classList.add( 'is-note' );
			return;
		} else {
			length = size( value ) + ( 'title' === field && ! view.row.plain ? state.limits.added : 0 );
		}
		out.textContent = fill( T.count, length, limit );
		out.classList.toggle( 'is-over', length > limit );
	}

	function mark( view ) {
		var changed = changedFields( view );
		FIELDS.forEach( function ( field ) {
			view.cells[ field ].classList.toggle( 'is-changed', -1 !== changed.indexOf( field ) );
		} );
		view.tr.classList.toggle( 'is-changed', changed.length > 0 );
		if ( changed.length > 0 ) {
			view.tr.classList.remove( 'is-saved' );
		}
		count( view, 'title' );
		count( view, 'description' );
		bar();
	}

	/**
	 * Puts what is stored in the cells of a line, and what the templates
	 * give in grey behind the empty ones.
	 */
	function fillCells( view ) {
		var row = view.row;
		view.cells.title.value = row.title;
		view.cells.description.value = row.description;
		view.cells.keyphrase.value = row.keyphrase;
		view.cells.title.placeholder = row.auto.title;
		view.cells.description.placeholder = row.auto.description;
		view.cells.index.options[ 0 ].textContent = row.auto.index ? T.default_in : T.default_out;
		view.cells.index.value = row.index;
	}

	function showScore( view ) {
		var score = view.row.score;
		view.score.textContent = '';
		view.score.className = 'nx-bulk-score';
		if ( ! score ) {
			return;
		}
		var state_ = [ 0, 1, 2, 3 ].indexOf( score.state ) > -1 ? score.state : 0;
		view.score.classList.add( 'nx-badge', [ 'nx-badge-idle', 'nx-badge-bad', 'nx-badge-warn', 'nx-badge-good' ][ state_ ] );
		view.score.textContent = 0 === state_ ? T.state_0 : fill( T.score, score.good, score.total );
		view.score.title = T[ 'state_' + state_ ];
	}

	function note( view, text, tone ) {
		view.note.textContent = text || '';
		view.note.className = 'nx-bulk-note' + ( tone ? ' is-' + tone : '' );
	}

	/**
	 * Under a cell: what is stored now, when someone else changed it
	 * while the person was typing.
	 */
	function showStored( view, row ) {
		[ 'title', 'description', 'keyphrase' ].forEach( function ( field ) {
			var differs = row && String( row[ field ] ) !== typed( view, field ) && -1 !== view.clash.indexOf( field );
			view.stored[ field ].textContent = differs ? ( '' === row[ field ] ? T.stored_empty : fill( T.stored_now, row[ field ] ) ) : '';
		} );
	}

	function line( row ) {
		var view = { row: row, cells: {}, counts: {}, stored: {}, clash: [] };
		var tr = el( 'tr', 'nx-bulk-row' );
		tr.setAttribute( 'data-nx-bulk-id', String( row.id ) );
		view.tr = tr;

		// The page.
		var page = el( 'td', 'nx-bulk-page' );
		page.setAttribute( 'data-label', T.page );
		page.appendChild( el( 'strong', 'nx-bulk-name', row.name || '#' + row.id ) );
		var links = el( 'span', 'nx-bulk-links' );
		[ [ row.edit, T.edit ], [ row.view, T.view ] ].forEach( function ( pair ) {
			var href = web( pair[ 0 ] );
			if ( '' === href ) {
				return;
			}
			var a = el( 'a', '', pair[ 1 ] );
			a.href = href;
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			links.appendChild( a );
		} );
		page.appendChild( links );
		view.score = el( 'span', 'nx-bulk-score' );
		page.appendChild( view.score );
		view.note = el( 'p', 'nx-bulk-note' );
		view.note.setAttribute( 'role', 'status' );
		page.appendChild( view.note );
		tr.appendChild( page );

		// The four cells.
		var makers = {
			title: function () {
				var input = el( 'input', 'nx-bulk-cell' );
				input.type = 'text';
				input.maxLength = 300;
				return input;
			},
			description: function () {
				var area = el( 'textarea', 'nx-bulk-cell' );
				area.rows = 2;
				area.maxLength = 1000;
				return area;
			},
			keyphrase: function () {
				var input = el( 'input', 'nx-bulk-cell' );
				input.type = 'text';
				input.maxLength = 120;
				return input;
			},
			index: function () {
				var select = el( 'select', 'nx-bulk-cell' );
				[ [ '', '' ], [ '1', T.show ], [ '0', T.hide ] ].forEach( function ( pair ) {
					var option = el( 'option', '', pair[ 1 ] );
					option.value = pair[ 0 ];
					select.appendChild( option );
				} );
				return select;
			}
		};
		var labels = { title: T.title_of, description: T.desc_of, keyphrase: T.key_of, index: T.index_of };
		var heads = { title: T.title, description: T.description, keyphrase: T.keyphrase, index: T.index };

		FIELDS.forEach( function ( field ) {
			var td = el( 'td', 'nx-bulk-' + field );
			td.setAttribute( 'data-label', heads[ field ] );
			var cell = makers[ field ]();
			cell.setAttribute( 'data-nx-bulk-cell', field );
			cell.setAttribute( 'aria-label', fill( labels[ field ], row.name || '#' + row.id ) );
			cell.disabled = ! row.may;
			cell.autocomplete = 'off';
			view.cells[ field ] = cell;
			td.appendChild( cell );

			if ( 'title' === field || 'description' === field ) {
				view.counts[ field ] = el( 'span', 'nx-bulk-count' );
				td.appendChild( view.counts[ field ] );
			}
			if ( 'index' !== field ) {
				view.stored[ field ] = el( 'span', 'nx-bulk-stored' );
				td.appendChild( view.stored[ field ] );
			}

			cell.addEventListener( 'index' === field ? 'change' : 'input', function () {
				mark( view );
			} );
			if ( 'title' === field || 'keyphrase' === field ) {
				// Enter goes down one line, as in a spreadsheet.
				cell.addEventListener( 'keydown', function ( event ) {
					if ( 'Enter' !== event.key || event.isComposing ) {
						return;
					}
					event.preventDefault();
					var at = state.views.indexOf( view );
					var next = state.views[ event.shiftKey ? at - 1 : at + 1 ];
					if ( next && ! next.cells[ field ].disabled ) {
						next.cells[ field ].focus();
					}
				} );
			}
			tr.appendChild( td );
		} );

		fillCells( view );
		showScore( view );
		if ( ! row.may ) {
			tr.classList.add( 'is-locked' );
			note( view, T.no_right, 'muted' );
		}
		count( view, 'title' );
		count( view, 'description' );
		return view;
	}

	/* ---------- The grid ---------- */

	function dirty() {
		return state.views.filter( function ( view ) {
			return changedFields( view ).length > 0;
		} );
	}

	function bar() {
		var changed = dirty().length;
		ui.bar.hidden = 0 === state.views.length;
		if ( ui.bar.hidden ) {
			return;
		}
		ui.barText.textContent = changed > 0 ? fill( T.changed, changed ) : T.nothing;
		ui.bar.classList.toggle( 'has-changes', changed > 0 );
		ui.save.disabled = state.busy || 0 === changed;
		ui.discard.disabled = state.busy || 0 === changed;
	}

	function buildBar() {
		ui.barText = el( 'span', 'nx-bulk-bar-text' );
		ui.barText.setAttribute( 'role', 'status' );
		ui.barText.setAttribute( 'aria-live', 'polite' );
		ui.discard = el( 'button', 'button', T.discard );
		ui.discard.type = 'button';
		ui.discard.setAttribute( 'data-nx-bulk-discard', '' );
		ui.save = el( 'button', 'button button-primary', T.save );
		ui.save.type = 'button';
		ui.save.setAttribute( 'data-nx-bulk-save', '' );
		ui.bar.appendChild( ui.barText );
		ui.bar.appendChild( ui.discard );
		ui.bar.appendChild( ui.save );

		ui.discard.addEventListener( 'click', function () {
			dirty().forEach( function ( view ) {
				view.clash = [];
				fillCells( view );
				showStored( view, null );
				if ( view.row.may ) {
					note( view, '' );
				}
				mark( view );
			} );
			say( '' );
		} );
		ui.save.addEventListener( 'click', save );
	}

	function pager() {
		ui.pager.textContent = '';
		ui.pager.hidden = state.pages < 2;
		if ( ui.pager.hidden ) {
			return;
		}
		var previous = el( 'button', 'button', T.previous );
		previous.type = 'button';
		previous.disabled = state.page <= 1;
		previous.setAttribute( 'data-nx-bulk-previous', '' );
		previous.addEventListener( 'click', function () {
			load( state.page - 1, false );
		} );
		var next = el( 'button', 'button', T.next );
		next.type = 'button';
		next.disabled = state.page >= state.pages;
		next.setAttribute( 'data-nx-bulk-next', '' );
		next.addEventListener( 'click', function () {
			load( state.page + 1, false );
		} );
		ui.pager.appendChild( previous );
		ui.pager.appendChild( el( 'span', 'nx-bulk-screen', fill( T.screen, state.page, state.pages ) ) );
		ui.pager.appendChild( next );
	}

	function draw( rows ) {
		ui.list.textContent = '';
		state.views = [];
		if ( 0 === rows.length ) {
			ui.list.appendChild( el( 'p', 'nx-bulk-empty', T.none ) );
			bar();
			return;
		}
		var table = el( 'table', 'widefat striped nx-bulk-table' );
		var head = el( 'tr' );
		[ T.page, T.title, T.description, T.keyphrase, T.index ].forEach( function ( text ) {
			var th = el( 'th', '', text );
			th.scope = 'col';
			head.appendChild( th );
		} );
		var thead = el( 'thead' );
		thead.appendChild( head );
		table.appendChild( thead );
		var tbody = el( 'tbody' );
		rows.forEach( function ( row ) {
			var view = line( row );
			state.views.push( view );
			tbody.appendChild( view.tr );
		} );
		table.appendChild( tbody );
		ui.list.appendChild( table );
		bar();
	}

	/**
	 * Asks for one screen of lines.
	 *
	 * @param {number}  page  Screen wanted.
	 * @param {boolean} fresh True when the choices above the grid are read
	 *                        again; false to keep the ones the grid was asked with.
	 */
	function load( page, fresh ) {
		if ( state.busy ) {
			return;
		}
		if ( dirty().length > 0 ) {
			say( T.leave, 'bad' );
			return;
		}
		if ( fresh ) {
			state.kind = ui.kind.value;
			state.which = ui.which.value;
			state.search = ui.search.value.trim();
			state.per = parseInt( ui.per.value, 10 ) || 25;
		}
		state.busy = true;
		ui.show.disabled = true;
		say( T.listing );

		post( 'rows', state.kind, { which: state.which, search: state.search, per: state.per, page: page } ).then( function ( answer ) {
			state.busy = false;
			ui.show.disabled = false;
			if ( ! answer.ok ) {
				say( answer.data.message ? String( answer.data.message ) : T.failed, 'bad' );
				return;
			}
			var data = answer.data;
			state.page = parseInt( data.page, 10 ) || 1;
			state.pages = parseInt( data.pages, 10 ) || 1;
			state.total = parseInt( data.total, 10 ) || 0;
			if ( data.limits ) {
				state.limits = {
					title: parseInt( data.limits.title, 10 ) || 60,
					description: parseInt( data.limits.description, 10 ) || 160,
					added: parseInt( data.limits.added, 10 ) || 0
				};
			}
			// From how many pages kept out of search engines this kind of pages asks for a proof: fewer on a small site.
			if ( data.guard && parseInt( data.guard, 10 ) > 0 ) {
				guard.limit = parseInt( data.guard, 10 );
			}
			draw( Array.isArray( data.rows ) ? data.rows : [] );
			pager();
			say( fill( T.found, state.total ) );
		} );
	}

	/* ---------- Saving ---------- */

	var guard = cfg.guard && 'object' === typeof cfg.guard ? cfg.guard : { limit: 0, proof: 'word', word: '' };

	/**
	 * Asks for the proof of a mass "noindex": the word to type, or the password
	 * of the lock. Calls back with what was typed, or null when given up.
	 */
	function askProof( pages, wrong, rules, back ) {
		if ( ui.confirm ) {
			ui.confirm.remove();
		}
		var byPass = 'password' === rules.proof;
		var box = el( 'div', 'nx-bulk-confirm' );
		box.setAttribute( 'role', 'alertdialog' );
		box.setAttribute( 'aria-live', 'assertive' );
		box.setAttribute( 'data-nx-bulk-confirm', '' );
		box.appendChild( el( 'p', 'nx-bulk-confirm-text', fill( T.hide_ask, pages ) ) );
		if ( wrong ) {
			box.appendChild( el( 'p', 'nx-bulk-confirm-wrong', T.hide_wrong ) );
		}
		var label = el( 'label', 'nx-bulk-confirm-label' );
		label.appendChild( el( 'span', '', byPass ? T.hide_pass : fill( T.hide_word, String( rules.word || '' ) ) ) );
		var input = el( 'input' );
		input.type = byPass ? 'password' : 'text';
		input.autocomplete = byPass ? 'current-password' : 'off';
		input.setAttribute( 'data-nx-bulk-proof', '' );
		label.appendChild( input );
		box.appendChild( label );
		var go = el( 'button', 'button button-primary', T.hide_go );
		go.type = 'button';
		go.setAttribute( 'data-nx-bulk-confirm-go', '' );
		var no = el( 'button', 'button', T.hide_cancel );
		no.type = 'button';
		no.setAttribute( 'data-nx-bulk-confirm-cancel', '' );
		box.appendChild( go );
		box.appendChild( no );

		function close( value ) {
			box.remove();
			ui.confirm = null;
			back( value );
		}
		go.addEventListener( 'click', function () {
			if ( '' !== input.value ) {
				close( input.value );
			} else {
				input.focus();
			}
		} );
		no.addEventListener( 'click', function () {
			close( null );
		} );
		input.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				go.click();
			} else if ( 'Escape' === event.key ) {
				event.preventDefault();
				close( null );
			}
		} );
		ui.confirm = box;
		ui.bar.parentNode.insertBefore( box, ui.bar );
		input.focus();
	}

	function save() {
		var views = dirty();
		if ( state.busy || 0 === views.length ) {
			return;
		}
		state.busy = true;
		ui.show.disabled = true;
		bar();

		// Pages this save would newly keep out of search engines.
		var hiding = views.filter( function ( view ) {
			return '0' === typed( view, 'index' ) && '0' !== String( view.row.index );
		} ).length;
		var proof = null;

		function proven( value, rules ) {
			proof = { name: 'password' === rules.proof ? 'seosonar_confirm_pass' : 'seosonar_confirm_word', value: value };
		}

		if ( guard.limit > 0 && hiding >= guard.limit ) {
			// Asked before anything is sent, so that nothing is half saved.
			say( '' );
			askProof( hiding, false, guard, function ( value ) {
				if ( null === value ) {
					state.busy = false;
					ui.show.disabled = false;
					bar();
					say( T.hide_stopped, 'bad' );
					return;
				}
				proven( value, guard );
				send();
			} );
			return;
		}
		send();

		function send() {
		say( T.saving );

		var groups = [];
		var size_ = Math.max( 1, Math.min( 50, parseInt( cfg.chunk, 10 ) || 25 ) );
		for ( var at = 0; at < views.length; at += size_ ) {
			groups.push( views.slice( at, at + size_ ) );
		}
		var done = 0;
		var failed = 0;
		var halted = '';
		// What was not saved, page by page, for the report in the corner of the screen.
		var why = [];
		function report( title, ok, lines ) {
			if ( 'function' === typeof window.seosonarReport ) {
				window.seosonarReport( title, ok ? 'ok' : 'error', lines, 'bulk' );
			}
		}

		function finish() {
			state.busy = false;
			ui.show.disabled = false;
			bar();
			if ( '' !== halted ) {
				say( halted, 'bad' );
				report( halted, false, [] );
				return;
			}
			say( fill( T.done, done, failed ), failed > 0 ? 'bad' : 'good' );
			report( fill( T.done, done, failed ), 0 === failed, why );
		}

		function next() {
			var group = groups.shift();
			if ( ! group ) {
				finish();
				return;
			}
			// What each line of the group sends, kept to compare with the answer.
			var sent = group.map( function ( view ) {
				var set = {};
				var was = {};
				changedFields( view ).forEach( function ( field ) {
					set[ field ] = typed( view, field );
					was[ field ] = String( view.row[ field ] );
				} );
				return { id: view.row.id, set: set, was: was };
			} );

			// "<" and ">" are written as \u003c and \u003e: the JSON text then holds no angle bracket, and the
			// server, which removes tags from what it reads, gets it as it was sent.
			var data = { changes: JSON.stringify( sent ).replace( /</g, '\\u003c' ).replace( />/g, '\\u003e' ) };
			if ( proof ) {
				data[ proof.name ] = proof.value;
			}
			post( 'save', state.kind, data ).then( function ( answer ) {
				if ( ! answer.ok && 409 === answer.status && 'confirm' === answer.data.code ) {
					// The server asks for the proof (many pages hidden, in this save or over the last minutes), or refused the one sent.
					say( '' );
					askProof( parseInt( answer.data.pages, 10 ) || hiding, !! answer.data.wrong, answer.data, function ( value ) {
						if ( null === value ) {
							halted = T.hide_stopped;
							finish();
							return;
						}
						proven( value, answer.data );
						groups.unshift( group );
						say( T.saving );
						next();
					} );
					return;
				}
				if ( ! answer.ok ) {
					// The whole request was refused: nothing more is sent, what was typed stays.
					halted = 429 === answer.status ? T.wait : ( answer.data.message ? String( answer.data.message ) : T.failed );
					finish();
					return;
				}
				var saved = answer.data.saved || {};
				var errors = answer.data.errors || {};
				group.forEach( function ( view ) {
					var id = String( view.row.id );
					if ( saved[ id ] ) {
						view.row = saved[ id ];
						view.clash = [];
						fillCells( view );
						showStored( view, null );
						showScore( view );
						note( view, T.saved, 'good' );
						mark( view );
						view.tr.classList.add( 'is-saved' );
						done++;
						return;
					}
					failed++;
					var error = errors[ id ];
					if ( error && error.row ) {
						// Someone else changed the page: what was typed stays in the
						// cells, and what is stored now becomes what it is compared with.
						view.clash = changedFields( view );
						view.row = error.row;
						view.cells.title.placeholder = error.row.auto.title;
						view.cells.description.placeholder = error.row.auto.description;
						showStored( view, error.row );
						showScore( view );
						mark( view );
					}
					note( view, error && error.message ? String( error.message ) : T.failed, 'bad' );
					why.push( String( view.row.name || view.row.id ) + ': ' + ( error && error.message ? String( error.message ) : T.failed ) );
				} );
				next();
			} );
		}
		next();
		}
	}

	/* ---------- Start ---------- */

	buildBar();

	ui.show.addEventListener( 'click', function () {
		load( 1, true );
	} );
	ui.search.addEventListener( 'keydown', function ( event ) {
		if ( 'Enter' === event.key ) {
			event.preventDefault();
			load( 1, true );
		}
	} );
	[ ui.kind, ui.which, ui.per ].forEach( function ( select ) {
		select.addEventListener( 'change', function () {
			if ( dirty().length > 0 ) {
				// The grid on the screen stays the one the choices describe.
				ui.kind.value = state.kind;
				ui.which.value = state.which;
				ui.per.value = String( state.per );
				say( T.leave, 'bad' );
				return;
			}
			load( 1, true );
		} );
	} );

	// Ctrl + S, or Cmd + S: saves the changed lines.
	document.addEventListener( 'keydown', function ( event ) {
		if ( ( event.ctrlKey || event.metaKey ) && ! event.altKey && 's' === String( event.key ).toLowerCase() && state.views.length > 0 ) {
			event.preventDefault();
			save();
		}
	} );

	// Leaving the screen with changed lines: the browser asks first.
	window.addEventListener( 'beforeunload', function ( event ) {
		if ( dirty().length > 0 ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	load( 1, true );
}() );
