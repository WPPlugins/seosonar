/* SEOsonar, scores: the scan of the dashboard, one short step after the other. */
( function () {
	'use strict';

	function start() {
		var box = document.querySelector( '[data-nx-scan]' );
		var bar = document.querySelector( '[data-nx-scan-progress]' );
		var config, track, fill, text, buttons, running = false;

		if ( ! box || ! bar || ! window.fetch || ! window.FormData ) {
			return;
		}
		try {
			config = JSON.parse( box.getAttribute( 'data-nx-scan' ) );
		} catch ( error ) {
			return;
		}
		if ( ! config || ! config.url || ! config.action || ! config.text ) {
			return;
		}
		track   = bar.querySelector( '.nx-progress-track' );
		fill    = bar.querySelector( '.nx-progress-fill' );
		text    = bar.querySelector( '.nx-progress-text' );
		buttons = box.querySelectorAll( '[data-nx-scan-mode]' );
		if ( ! track || ! fill || ! text ) {
			return;
		}

		function number( value ) {
			try {
				return Number( value ).toLocaleString();
			} catch ( error ) {
				return String( value );
			}
		}

		function show( done, total ) {
			var percent = total > 0 ? Math.max( 0, Math.min( 100, Math.round( 100 * done / total ) ) ) : 100;
			fill.style.width = percent + '%';
			track.setAttribute( 'aria-valuenow', String( percent ) );
			text.textContent = config.text.progress.replace( '%1$s', number( done ) ).replace( '%2$s', number( total ) );
		}

		function busy( on ) {
			running = on;
			buttons.forEach( function ( button ) {
				button.disabled = on;
			} );
		}

		function stop() {
			bar.classList.add( 'is-error' );
			text.textContent = config.text.failed;
			busy( false );
		}

		function step( mode, first ) {
			var body = new FormData();
			body.append( 'action', config.action );
			body.append( 'nonce', config.nonce );
			if ( first ) {
				body.append( 'start', '1' );
				body.append( 'mode', mode );
			}
			window.fetch( config.url, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
				return response.text();
			} ).then( function ( raw ) {
				var json = null;
				try {
					json = JSON.parse( raw );
				} catch ( error ) {
					json = null;
				}
				if ( ! json || true !== json.success || ! json.data ) {
					stop();
					return;
				}
				show( Number( json.data.done ) || 0, Number( json.data.total ) || 0 );
				if ( json.data.finished ) {
					bar.classList.add( 'is-done' );
					fill.style.width = '100%';
					text.textContent = config.text.done;
					window.setTimeout( function () {
						window.location.reload();
					}, 900 );
					return;
				}
				step( mode, false );
			} ).catch( stop );
		}

		buttons.forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				if ( running ) {
					return;
				}
				busy( true );
				bar.hidden = false;
				bar.classList.remove( 'is-error', 'is-done' );
				show( 0, 0 );
				fill.style.width = '0%';
				text.textContent = config.text.waiting || '';
				step( 'all' === button.getAttribute( 'data-nx-scan-mode' ) ? 'all' : 'missing', true );
			} );
		} );

		// A run made ready by another screen starts by itself.
		if ( true === config.auto && buttons.length ) {
			buttons[0].click();
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
