( function () {
	'use strict';
	var KEY = 'seosonarInspectorOpen';
	function ready( fn ) {
		if ( 'loading' !== document.readyState ) { fn(); return; }
		document.addEventListener( 'DOMContentLoaded', fn );
	}
	ready( function () {
		var panel = document.getElementById( 'seosonar-inspector' );
		var open  = document.getElementById( 'seosonar-inspector-open' );
		if ( ! panel || ! open ) {
			return;
		}
		// Collapsed by default, to the small pill; it remembers for the session once opened.
		var expanded = false;
		try { expanded = '1' === window.sessionStorage.getItem( KEY ); } catch ( e ) {}
		function show( on ) {
			panel.hidden = ! on;
			open.hidden = on;
			try { window.sessionStorage.setItem( KEY, on ? '1' : '0' ); } catch ( e ) {}
		}
		show( expanded );
		open.addEventListener( 'click', function () { show( true ); } );
		var cross = panel.querySelector( '[data-nxi-close]' );
		if ( cross ) {
			cross.addEventListener( 'click', function () { show( false ); } );
		}
	} );
}() );
