/* Demo console: the date slider, the "working" message and the confirm questions. Demo only. */
( function () {
	'use strict';

	var slider = document.querySelector( '[data-cgc-slider]' );
	if ( slider ) {
		var target = document.querySelector( '[data-cgc-slider-target]' );
		var label = document.querySelector( '[data-cgc-slider-value]' );
		var first = new Date( slider.getAttribute( 'data-first' ) + 'T00:00:00Z' );
		var update = function () {
			var day = new Date( first.getTime() + parseInt( slider.value, 10 ) * 86400000 );
			target.value = day.toISOString().slice( 0, 10 );
			label.textContent = day.toLocaleDateString( 'en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' } );
		};
		slider.addEventListener( 'input', update );
		update();
	}

	document.querySelectorAll( '[data-cgc-demo-form]' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			var question = form.getAttribute( 'data-cgc-confirm' );
			if ( question && ! window.confirm( question ) ) {
				event.preventDefault();
				return;
			}
			var note = document.querySelector( '[data-cgc-working]' );
			if ( note ) {
				note.hidden = false;
			}
			window.setTimeout( function () {
				document.querySelectorAll( '[data-cgc-demo-form] button' ).forEach( function ( button ) {
					button.disabled = true;
				} );
			}, 0 );
		} );
	} );
}() );
