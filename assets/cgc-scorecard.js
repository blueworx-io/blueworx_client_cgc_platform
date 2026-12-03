/**
 * Scorecard form: "Add another sudden-death hole" adds a row for the next hole (past hole 36 if the match needs it).
 * The new row is a copy of the row of the same hole on the course (holes wrap round after 18), so par, stroke index
 * and the strokes each player gets are right. The server accepts holes up to 100.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '[data-cgc-add-hole]' ) : null;
		if ( ! button ) {
			return;
		}
		var form = button.closest( 'form' );
		var body = form ? form.querySelector( '[data-cgc-scorecard] tbody' ) : null;
		if ( ! body || ! body.lastElementChild ) {
			return;
		}
		var next = parseInt( body.lastElementChild.getAttribute( 'data-hole' ), 10 ) + 1;
		if ( ! next || next > 100 ) {
			return;
		}
		var template = body.querySelector( 'tr[data-hole="' + ( ( ( next - 1 ) % 18 ) + 1 ) + '"]' );
		if ( ! template ) {
			return;
		}
		var row = template.cloneNode( true );
		row.setAttribute( 'data-hole', String( next ) );
		row.className = 'cgc-portal__extra';
		row.querySelector( 'th' ).textContent = next + ' (' + ( button.getAttribute( 'data-label' ) || 'sudden death' ) + ')';
		row.querySelectorAll( 'input' ).forEach( function ( input ) {
			input.value = '';
			input.name = input.name.replace( /\]\[\d+\]$/, '][' + next + ']' );
			input.setAttribute( 'aria-label', ( input.getAttribute( 'aria-label' ) || '' ).replace( /\d+$/, String( next ) ) );
		} );
		body.appendChild( row );
	} );
}() );
