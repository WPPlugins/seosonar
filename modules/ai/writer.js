/**
 * AI writer screen: lists the pages of a kind, asks for a proposal for
 * each, and saves the ones the person accepts.
 *
 * Every text that comes from the site or from the AI service is put on
 * the screen as text, never as markup.
 */
( function () {
	'use strict';

	var root = document.querySelector( '[data-nx-aiw]' );
	if ( ! root ) {
		return;
	}
	var cfg;
	try {
		cfg = JSON.parse( root.getAttribute( 'data-nx-aiw' ) );
	} catch ( e ) {
		return;
	}
	var T = cfg.text;

	var ui = {
		kind: root.querySelector( '[data-nx-aiw-kind]' ),
		which: root.querySelector( '[data-nx-aiw-which]' ),
		list: root.querySelector( '[data-nx-aiw-list]' ),
		status: root.querySelector( '[data-nx-aiw-status]' ),
		bar: root.querySelector( '[data-nx-aiw-bar]' ),
		out: root.querySelector( '[data-nx-aiw-out]' ),
		pager: root.querySelector( '[data-nx-aiw-pager]' )
	};

	var state = {
		kind: '',
		which: 'missing',
		fields: [ 'title', 'description' ],
		page: 1,
		pages: 1,
		total: 0,
		limits: { title: 60, description: 160 },
		rows: {},
		running: false,
		stop: false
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
	 * An address of this site, as the server gives it: http or https, nothing else.
	 */
	function web( url ) {
		return 'string' === typeof url && /^https?:\/\//i.test( url ) ? url : '';
	}

	function wait( ms ) {
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, ms );
		} );
	}

	function say( text ) {
		ui.status.textContent = text || '';
	}

	function post( action, data ) {
		var body = new URLSearchParams();
		body.append( 'action', cfg.actions[ action ] );
		body.append( 'nonce', cfg.nonce );
		body.append( 'kind', state.kind );
		Object.keys( data || {} ).forEach( function ( key ) {
			if ( Array.isArray( data[ key ] ) ) {
				data[ key ].forEach( function ( value ) {
					body.append( key + '[]', value );
				} );
			} else {
				body.append( key, data[ key ] );
			}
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
					var data = json && json.data ? json.data : {};
					return { ok: !! ( json && json.success ), status: response.status, data: data };
				} );
			} )
			.catch( function () {
				return { ok: false, status: 0, data: {} };
			} );
	}

	function message( answer ) {
		return answer.data && answer.data.message ? String( answer.data.message ) : T.failed;
	}

	/* ---------- One row ---------- */

	function counter( field, max ) {
		var out = el( 'span', 'nx-aiw-count' );
		function update() {
			var length = Array.from( field.value ).length;
			out.textContent = length + ' / ' + max;
			out.classList.toggle( 'is-over', length > max );
		}
		field.addEventListener( 'input', update );
		update();
		return { node: out, update: update };
	}

	function warnings( view ) {
		var list = [];
		var title = view.title.value.trim();
		var description = view.description.value.trim();
		var keyword = view.keyphrase.value.trim().toLowerCase();
		if ( Array.from( title ).length > state.limits.title ) {
			list.push( T.title + ': ' + fill( T.too_long, state.limits.title ) );
		}
		if ( Array.from( description ).length > state.limits.description ) {
			list.push( T.description + ': ' + fill( T.too_long, state.limits.description ) );
		}
		if ( '' !== keyword && '' !== title && -1 === title.toLowerCase().indexOf( keyword ) ) {
			list.push( T.no_keyword );
		}
		if ( view.sameTitle && title === view.sameTitleFor ) {
			list.push( fill( T.same_title, view.sameTitle ) );
		}
		view.warn.textContent = '';
		list.forEach( function ( text ) {
			view.warn.appendChild( el( 'li', '', text ) );
		} );
		view.warn.hidden = 0 === list.length;
	}

	function showNow( view, row ) {
		view.now.textContent = '';
		[ [ 'title', 'own_title' ], [ 'description', 'own_description' ] ].forEach( function ( pair ) {
			var line = el( 'p', 'nx-aiw-now-' + pair[ 0 ] );
			line.appendChild( el( 'span', 'nx-aiw-now-text', row.now[ pair[ 0 ] ] || '—' ) );
			line.appendChild( el( 'span', 'nx-aiw-tag' + ( row.now[ pair[ 1 ] ] ? ' is-own' : '' ), row.now[ pair[ 1 ] ] ? T.own : T.template ) );
			view.now.appendChild( line );
		} );
	}

	function showImage( view, row ) {
		view.image.textContent = '';
		if ( ! row.image ) {
			return;
		}
		if ( row.image.has ) {
			var img = el( 'img', 'nx-aiw-thumb' );
			img.src = web( row.image.thumb );
			img.alt = T.image;
			img.width = 48;
			img.height = 48;
			view.image.appendChild( img );
			return;
		}
		view.image.appendChild( el( 'span', 'nx-aiw-noimage', T.no_image ) );
		if ( row.may ) {
			var find = el( 'button', 'button-link', T.find_image );
			find.type = 'button';
			find.setAttribute( 'data-nx-aiw-find', '' );
			find.addEventListener( 'click', function () {
				findImages( view );
			} );
			view.image.appendChild( find );
		}
		view.image.appendChild( view.images );
	}

	function showImages( view, images ) {
		view.images.textContent = '';
		if ( ! images || 0 === images.length ) {
			view.images.appendChild( el( 'span', 'nx-aiw-muted', T.no_match ) );
			return;
		}
		images.forEach( function ( image ) {
			var box = el( 'span', 'nx-aiw-candidate' );
			var img = el( 'img', 'nx-aiw-thumb' );
			img.src = web( image.thumb );
			img.alt = image.name;
			img.width = 64;
			img.height = 64;
			box.appendChild( img );
			box.appendChild( el( 'span', 'nx-aiw-muted', image.name + ' (' + ( 'sku' === image.why ? T.by_sku : T.by_name ) + ')' ) );
			var use = el( 'button', 'button button-small', T.use_image );
			use.type = 'button';
			use.setAttribute( 'data-nx-aiw-use', String( image.id ) );
			use.addEventListener( 'click', function () {
				use.disabled = true;
				post( 'image', { id: view.id, image: image.id } ).then( function ( answer ) {
					if ( answer.ok && answer.data.row ) {
						view.row = answer.data.row;
						showImage( view, view.row );
						view.note.textContent = T.image_set;
					} else {
						use.disabled = false;
						view.note.textContent = message( answer );
					}
				} );
			} );
			box.appendChild( use );
			view.images.appendChild( box );
		} );
	}

	function findImages( view ) {
		view.images.textContent = T.looking;
		post( 'images', { id: view.id } ).then( function ( answer ) {
			if ( answer.ok ) {
				showImages( view, answer.data.images );
			} else {
				view.images.textContent = message( answer );
			}
		} );
	}

	function setDraft( view, draft ) {
		view.title.value = draft ? draft.title : '';
		view.description.value = draft ? draft.description : '';
		if ( draft && draft.keyphrase ) {
			view.keyphrase.value = draft.keyphrase;
		}
		view.hasDraft = !! ( draft && ( draft.title || draft.description ) );
		// The texts the page would be shared with, when the owner asked for them: shown, saved with the page.
		var social = draft ? [ draft.social_title || '', draft.social_description || '' ].filter( Boolean ) : [];
		view.social.hidden = ! social.length;
		view.social.textContent = social.length ? T.social + ' ' + social.join( ' — ' ) + ' ' + T.social_kept : '';
		view.tr.classList.toggle( 'has-draft', view.hasDraft );
		view.accept.disabled = ! view.hasDraft || ! view.row.may;
		view.skip.disabled = ! view.hasDraft || ! view.row.may;
		view.write.textContent = view.hasDraft ? T.again : T.write;
		view.titleCount.update();
		view.descriptionCount.update();
		warnings( view );
	}

	function buildRow( row ) {
		var view = { id: row.id, row: row, sameTitle: '', sameTitleFor: '' };
		var tr = el( 'tr', 'nx-aiw-row' );
		tr.setAttribute( 'data-nx-aiw-id', String( row.id ) );
		view.tr = tr;

		// Tick box.
		var pick = el( 'td', 'nx-aiw-pick' );
		view.check = el( 'input' );
		view.check.type = 'checkbox';
		view.check.disabled = ! row.may;
		view.check.setAttribute( 'aria-label', row.name );
		view.check.addEventListener( 'change', drawBar );
		pick.appendChild( view.check );
		tr.appendChild( pick );

		// The page.
		var page = el( 'td', 'nx-aiw-page' );
		var name;
		if ( web( row.edit ) ) {
			name = el( 'a', 'nx-aiw-name', row.name || '#' + row.id );
			name.href = web( row.edit );
			name.target = '_blank';
			name.rel = 'noopener';
			name.title = T.open;
		} else {
			name = el( 'strong', 'nx-aiw-name', row.name || '#' + row.id );
		}
		page.appendChild( name );
		var facts = [ row.brand, row.sku ].filter( function ( value ) {
			return !! value;
		} );
		if ( facts.length ) {
			page.appendChild( el( 'span', 'nx-aiw-muted', facts.join( ' · ' ) ) );
		}
		view.image = el( 'div', 'nx-aiw-image' );
		view.images = el( 'div', 'nx-aiw-images' );
		page.appendChild( view.image );
		tr.appendChild( page );

		// What it has now.
		view.now = el( 'td', 'nx-aiw-now' );
		tr.appendChild( view.now );

		// The proposal.
		var proposal = el( 'td', 'nx-aiw-proposal' );
		view.title = el( 'input', 'nx-aiw-title' );
		view.title.type = 'text';
		view.title.maxLength = 300;
		view.title.setAttribute( 'aria-label', T.title );
		view.title.placeholder = T.title;
		view.description = el( 'textarea', 'nx-aiw-description' );
		view.description.rows = 3;
		view.description.maxLength = 500;
		view.description.setAttribute( 'aria-label', T.description );
		view.description.placeholder = T.description;
		view.keyphrase = el( 'input', 'nx-aiw-keyphrase' );
		view.keyphrase.type = 'text';
		view.keyphrase.maxLength = 120;
		view.keyphrase.setAttribute( 'aria-label', T.keyphrase );
		view.keyphrase.placeholder = T.keyphrase_ph;
		view.keyphrase.value = row.keyphrase || '';
		view.titleCount = counter( view.title, state.limits.title );
		view.descriptionCount = counter( view.description, state.limits.description );
		view.warn = el( 'ul', 'nx-aiw-warn' );
		view.warn.hidden = true;
		view.note = el( 'p', 'nx-aiw-note' );
		view.note.setAttribute( 'aria-live', 'polite' );
		view.social = el( 'p', 'nx-aiw-social' );
		view.social.hidden = true;

		var line1 = el( 'div', 'nx-aiw-line' );
		line1.appendChild( view.title );
		line1.appendChild( view.titleCount.node );
		var line2 = el( 'div', 'nx-aiw-line' );
		line2.appendChild( view.description );
		line2.appendChild( view.descriptionCount.node );
		var line3 = el( 'div', 'nx-aiw-line' );
		line3.appendChild( view.keyphrase );
		proposal.appendChild( line1 );
		proposal.appendChild( line2 );
		proposal.appendChild( line3 );
		proposal.appendChild( view.social );
		proposal.appendChild( view.warn );
		proposal.appendChild( view.note );
		tr.appendChild( proposal );

		[ view.title, view.description, view.keyphrase ].forEach( function ( field ) {
			field.disabled = ! row.may;
			field.addEventListener( 'input', function () {
				view.hasDraft = '' !== view.title.value.trim() || '' !== view.description.value.trim();
				view.accept.disabled = ! view.hasDraft || ! view.row.may;
				warnings( view );
			} );
		} );

		// What can be done.
		var acts = el( 'td', 'nx-aiw-acts' );
		view.write = el( 'button', 'button', T.write );
		view.write.type = 'button';
		view.write.setAttribute( 'data-nx-aiw-write', '' );
		view.write.disabled = ! row.may || ! cfg.ready;
		view.write.addEventListener( 'click', function () {
			if ( ! state.running ) {
				writeOne( row.id );
			}
		} );
		view.accept = el( 'button', 'button button-primary', T.accept );
		view.accept.type = 'button';
		view.accept.setAttribute( 'data-nx-aiw-accept', '' );
		view.accept.addEventListener( 'click', function () {
			acceptOne( row.id );
		} );
		view.skip = el( 'button', 'button-link', T.skip );
		view.skip.type = 'button';
		view.skip.setAttribute( 'data-nx-aiw-skip', '' );
		view.skip.addEventListener( 'click', function () {
			skipOne( row.id );
		} );
		acts.appendChild( view.write );
		acts.appendChild( view.accept );
		acts.appendChild( view.skip );
		tr.appendChild( acts );

		showNow( view, row );
		showImage( view, row );
		setDraft( view, row.draft );
		if ( ! row.may ) {
			view.note.textContent = T.no_right;
		} else if ( row.draft ) {
			view.note.textContent = T.waiting;
		} else if ( row.thin && ! row.keyphrase ) {
			view.note.textContent = T.thin;
		}
		return view;
	}

	/* ---------- Requests for one page ---------- */

	/**
	 * Asks for a proposal for one page.
	 * Resolves with: ok, keyword, fail or halt (the run should stop).
	 */
	function writeOne( id, tries ) {
		var view = state.rows[ id ];
		var data = { id: id, fields: state.fields };
		if ( view ) {
			data.keyphrase = view.keyphrase.value.trim();
			view.write.disabled = true;
			view.note.textContent = T.writing;
		}
		return post( 'write', data ).then( function ( answer ) {
			if ( view ) {
				view.write.disabled = ! view.row.may || ! cfg.ready;
			}
			if ( answer.ok ) {
				if ( view ) {
					view.sameTitle = answer.data.same_title || '';
					view.sameTitleFor = answer.data.draft.title || '';
					setDraft( view, answer.data.draft );
					view.note.textContent = T.waiting;
					if ( answer.data.images && answer.data.images.length && view.row.image && ! view.row.image.has ) {
						showImages( view, answer.data.images );
					}
				}
				return 'ok';
			}
			if ( 429 === answer.status && ( tries || 0 ) < 4 ) {
				if ( view ) {
					view.note.textContent = T.pausing;
				}
				say( T.pausing );
				return wait( 15000 ).then( function () {
					return state.stop ? 'fail' : writeOne( id, ( tries || 0 ) + 1 );
				} );
			}
			if ( view ) {
				view.note.textContent = message( answer );
			}
			if ( 'keyword' === answer.data.code ) {
				if ( view ) {
					view.keyphrase.classList.add( 'is-wanted' );
				}
				return 'keyword';
			}
			// The screen is no longer good (signed out, module off): going on would fail the same way.
			return 400 === answer.status || 403 === answer.status || 0 === answer.status ? 'halt' : 'fail';
		} );
	}

	function acceptOne( id ) {
		var view = state.rows[ id ];
		if ( ! view || ! view.hasDraft ) {
			return Promise.resolve( false );
		}
		view.accept.disabled = true;
		view.note.textContent = T.saving;
		return post( 'apply', {
			id: id,
			title: view.title.value.trim(),
			description: view.description.value.trim(),
			keyphrase: view.keyphrase.value.trim()
		} ).then( function ( answer ) {
			if ( ! answer.ok || ! answer.data.row ) {
				view.accept.disabled = false;
				view.note.textContent = message( answer );
				return false;
			}
			view.row = answer.data.row;
			view.sameTitle = '';
			showNow( view, view.row );
			setDraft( view, null );
			view.tr.classList.add( 'is-saved' );
			view.note.textContent = T.accepted + ( answer.data.same_title ? ' ' + fill( T.same_title, answer.data.same_title ) : '' );
			return true;
		} );
	}

	function skipOne( id ) {
		var view = state.rows[ id ];
		if ( ! view ) {
			return;
		}
		view.skip.disabled = true;
		post( 'drop', { id: id } ).then( function ( answer ) {
			if ( answer.ok ) {
				view.sameTitle = '';
				setDraft( view, null );
				view.note.textContent = T.skipped;
			} else {
				view.skip.disabled = false;
				view.note.textContent = message( answer );
			}
		} );
	}

	/* ---------- Runs ---------- */

	function selected() {
		return Object.keys( state.rows ).filter( function ( id ) {
			return state.rows[ id ].check.checked;
		} ).map( Number );
	}

	function run( ids, whole ) {
		if ( state.running || 0 === ids.length ) {
			return;
		}
		state.running = true;
		state.stop = false;
		drawBar();
		var count = { ok: 0, keyword: 0, fail: 0 };
		var failsInARow = 0;
		var at = 0;

		function end( halted ) {
			state.running = false;
			drawBar();
			var text = fill( T.summary, count.ok, count.keyword, count.fail );
			if ( halted ) {
				text = T.halted + ' ' + text;
			} else if ( whole && count.ok > 0 ) {
				text += ' ' + T.review;
			}
			say( text );
		}

		function next() {
			if ( state.stop || at >= ids.length ) {
				end( false );
				return;
			}
			say( fill( T.progress, at + 1, ids.length ) );
			writeOne( ids[ at ] ).then( function ( result ) {
				at++;
				if ( 'halt' === result ) {
					count.fail++;
					end( true );
					return;
				}
				count[ result ]++;
				failsInARow = 'fail' === result ? failsInARow + 1 : 0;
				if ( failsInARow >= 3 ) {
					end( true );
					return;
				}
				next();
			} );
		}
		next();
	}

	function drawBar() {
		ui.bar.textContent = '';
		var rows = Object.keys( state.rows );
		ui.bar.hidden = 0 === rows.length;
		if ( 0 === rows.length ) {
			return;
		}
		if ( state.running ) {
			var stop = el( 'button', 'button', state.stop ? T.stopping : T.stop );
			stop.type = 'button';
			stop.disabled = state.stop;
			stop.setAttribute( 'data-nx-aiw-stop', '' );
			stop.addEventListener( 'click', function () {
				state.stop = true;
				drawBar();
			} );
			ui.bar.appendChild( stop );
			return;
		}
		var picked = selected();
		var some = el( 'button', 'button button-primary', fill( T.write_sel, picked.length ) );
		some.type = 'button';
		some.disabled = 0 === picked.length || ! cfg.ready;
		some.setAttribute( 'data-nx-aiw-run', 'selected' );
		some.addEventListener( 'click', function () {
			run( selected(), false );
		} );
		ui.bar.appendChild( some );

		if ( 'drafts' !== state.which ) {
			var all = el( 'button', 'button', fill( T.write_all, state.total ) );
			all.type = 'button';
			all.disabled = 0 === state.total || ! cfg.ready;
			all.setAttribute( 'data-nx-aiw-run', 'all' );
			all.addEventListener( 'click', function () {
				all.disabled = true;
				post( 'ids', { which: state.which, fields: state.fields } ).then( function ( answer ) {
					if ( answer.ok && answer.data.ids ) {
						run( answer.data.ids.map( Number ), true );
					} else {
						all.disabled = false;
						say( message( answer ) );
					}
				} );
			} );
			ui.bar.appendChild( all );
		}

		var waiting = rows.filter( function ( id ) {
			return state.rows[ id ].hasDraft && state.rows[ id ].row.may;
		} );
		var acceptAll = el( 'button', 'button', T.accept_all );
		acceptAll.type = 'button';
		acceptAll.disabled = 0 === waiting.length;
		acceptAll.setAttribute( 'data-nx-aiw-accept-all', '' );
		acceptAll.addEventListener( 'click', function () {
			acceptAll.disabled = true;
			var chain = Promise.resolve();
			Object.keys( state.rows ).forEach( function ( id ) {
				chain = chain.then( function () {
					return state.rows[ id ].hasDraft && state.rows[ id ].row.may ? acceptOne( Number( id ) ) : false;
				} );
			} );
			chain.then( drawBar );
		} );
		ui.bar.appendChild( acceptAll );
	}

	/* ---------- The list ---------- */

	function drawPager() {
		ui.pager.textContent = '';
		ui.pager.hidden = state.pages < 2;
		if ( state.pages < 2 ) {
			return;
		}
		var previous = el( 'button', 'button', T.previous );
		previous.type = 'button';
		previous.disabled = state.page <= 1 || state.running;
		previous.addEventListener( 'click', function () {
			list( state.page - 1 );
		} );
		var next = el( 'button', 'button', T.next );
		next.type = 'button';
		next.disabled = state.page >= state.pages || state.running;
		next.setAttribute( 'data-nx-aiw-next', '' );
		next.addEventListener( 'click', function () {
			list( state.page + 1 );
		} );
		ui.pager.appendChild( previous );
		ui.pager.appendChild( el( 'span', 'nx-aiw-muted', fill( T.of, state.page, state.pages ) ) );
		ui.pager.appendChild( next );
	}

	function draw( rows ) {
		ui.out.textContent = '';
		state.rows = {};
		if ( 0 === rows.length ) {
			ui.out.appendChild( el( 'p', 'nx-aiw-muted', T.none ) );
			drawBar();
			drawPager();
			return;
		}
		var table = el( 'table', 'widefat striped nx-aiw-table' );
		var head = el( 'tr' );
		var all = el( 'th', 'nx-aiw-pick' );
		var tick = el( 'input' );
		tick.type = 'checkbox';
		tick.setAttribute( 'aria-label', T.select_all );
		tick.setAttribute( 'data-nx-aiw-all', '' );
		tick.addEventListener( 'change', function () {
			Object.keys( state.rows ).forEach( function ( id ) {
				if ( ! state.rows[ id ].check.disabled ) {
					state.rows[ id ].check.checked = tick.checked;
				}
			} );
			drawBar();
		} );
		all.appendChild( tick );
		head.appendChild( all );
		[ T.page, T.now, T.proposal, '' ].forEach( function ( label ) {
			var th = el( 'th', '', label );
			th.scope = 'col';
			head.appendChild( th );
		} );
		var thead = el( 'thead' );
		thead.appendChild( head );
		table.appendChild( thead );
		var body = el( 'tbody' );
		rows.forEach( function ( row ) {
			var view = buildRow( row );
			state.rows[ row.id ] = view;
			body.appendChild( view.tr );
		} );
		table.appendChild( body );
		ui.out.appendChild( table );
		drawBar();
		drawPager();
	}

	function list( page ) {
		if ( state.running ) {
			return;
		}
		var fields = Array.prototype.slice.call( root.querySelectorAll( '[data-nx-aiw-field]:checked' ) ).map( function ( box ) {
			return box.value;
		} );
		state.kind = ui.kind.value;
		state.which = ui.which.value;
		state.fields = fields.length ? fields : [ 'title', 'description' ];
		ui.list.disabled = true;
		say( T.listing );
		post( 'rows', { which: state.which, fields: state.fields, page: page || 1 } ).then( function ( answer ) {
			ui.list.disabled = false;
			if ( ! answer.ok ) {
				say( message( answer ) );
				return;
			}
			state.page = answer.data.page;
			state.pages = answer.data.pages;
			state.total = answer.data.total;
			state.limits = answer.data.limits;
			say( fill( T.found, state.total ) );
			draw( answer.data.rows || [] );
		} );
	}

	ui.list.addEventListener( 'click', function () {
		list( 1 );
	} );
}() );
