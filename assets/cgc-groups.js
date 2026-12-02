/**
 * Groups screen: drag a team row onto another group to move it.
 * The "Move to" drop-down on every row does the same without dragging.
 */
( function () {
	'use strict';

	var form = document.getElementById( 'cgc-drag-form' );
	if ( ! form ) {
		return;
	}
	var dragged = null;

	document.querySelectorAll( '[data-cgc-team][draggable="true"]' ).forEach( function ( row ) {
		row.addEventListener( 'dragstart', function ( event ) {
			dragged = row;
			row.style.opacity = 'var(--bw-disabled-opacity)'; // The design system's own dimmed state.
			event.dataTransfer.effectAllowed = 'move';
			event.dataTransfer.setData( 'text/plain', row.getAttribute( 'data-cgc-team' ) );
		} );
		row.addEventListener( 'dragend', function () {
			row.style.opacity = '';
			document.querySelectorAll( '.is-drop-target' ).forEach( function ( zone ) {
				zone.classList.remove( 'is-drop-target' );
			} );
			dragged = null;
		} );
	} );

	document.querySelectorAll( '[data-cgc-group]' ).forEach( function ( zone ) {
		zone.addEventListener( 'dragover', function ( event ) {
			if ( ! dragged || dragged.closest( '[data-cgc-group]' ) === zone ) {
				return;
			}
			event.preventDefault();
			zone.classList.add( 'is-drop-target' );
		} );
		zone.addEventListener( 'dragleave', function ( event ) {
			if ( ! zone.contains( event.relatedTarget ) ) {
				zone.classList.remove( 'is-drop-target' );
			}
		} );
		zone.addEventListener( 'drop', function ( event ) {
			if ( ! dragged || dragged.closest( '[data-cgc-group]' ) === zone ) {
				return;
			}
			event.preventDefault();
			zone.classList.remove( 'is-drop-target' );
			form.elements.team_id.value = dragged.getAttribute( 'data-cgc-team' );
			form.elements.to_group.value = zone.getAttribute( 'data-cgc-group' );
			form.submit();
		} );
	} );
}() );
