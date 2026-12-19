/*
 * SEOsonar in the command palette of WordPress (Ctrl+K or Cmd+K), 1.1.0.
 * WordPress lists the entries of the admin menu by itself; this adds every
 * screen of SEOsonar the person may open (Global SEO, Sitemaps, Bulk
 * editor...). Only links to screens of this admin: nothing is read from the
 * page and nothing is sent.
 */
( function () {
	'use strict';

	var given = window.seosonarCommands;
	var wp    = window.wp;
	if ( ! given || ! Array.isArray( given.screens ) || ! wp || ! wp.data || ! wp.commands || ! wp.commands.store ) {
		return;
	}
	var admin = window.location.origin + window.location.pathname.replace( /[^\/]*$/, '' );
	given.screens.forEach( function ( screen ) {
		if ( ! screen || 'string' !== typeof screen.id || 'string' !== typeof screen.label || 'string' !== typeof screen.url || 0 !== screen.url.indexOf( admin ) ) {
			return;
		}
		try {
			wp.data.dispatch( wp.commands.store ).registerCommand( {
				name: 'seosonar/' + screen.id,
				label: screen.label,
				callback: function ( palette ) {
					if ( palette && 'function' === typeof palette.close ) {
						palette.close();
					}
					window.location.assign( screen.url );
				}
			} );
		} catch ( error ) {
			// A palette of another shape: the menu of SEOsonar is there all the same.
		}
	} );
}() );
