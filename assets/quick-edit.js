/**
 * SEOsonar in Quick Edit: fills the SEO fields from the row being edited.
 *
 * @package SEOsonar
 */
( function ( $ ) {
	if ( ! window.inlineEditPost || ! inlineEditPost.edit ) {
		return;
	}
	var edit = inlineEditPost.edit;
	inlineEditPost.edit = function ( id ) {
		var result = edit.apply( this, arguments );
		var postId = 'object' === typeof id ? parseInt( this.getId( id ), 10 ) : parseInt( id, 10 );
		if ( ! postId ) {
			return result;
		}
		var data = $( '#post-' + postId + ' .seosonar-qe-data' );
		var row  = $( '#edit-' + postId );
		row.find( '.seosonar-qe-title' ).val( data.attr( 'data-title' ) || '' );
		row.find( '.seosonar-qe-description' ).val( data.attr( 'data-description' ) || '' );
		row.find( '.seosonar-qe-keyphrase' ).val( data.attr( 'data-keyphrase' ) || '' );
		row.find( '.seosonar-qe-index' ).val( data.attr( 'data-index' ) || '' );
		return result;
	};
}( jQuery ) );
