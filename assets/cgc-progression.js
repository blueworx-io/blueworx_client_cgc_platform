( function () {
	// Opens the override drawer for a match. The server draws every row and the form; this only fills in the
	// match name and the two teams, and hides the winner when the method has none (a double forfeit).
	var wrap = document.querySelector( '[data-cgc-drawer-wrap]' );
	var drawer = document.querySelector( '[data-cgc-drawer]' );
	var scrim = document.querySelector( '[data-cgc-scrim]' );
	var matchField = document.querySelector( '[data-cgc-drawer-match]' );
	if ( ! wrap || ! drawer || ! scrim || ! matchField ) {
		return;
	}
	var title = drawer.querySelector( '[data-cgc-drawer-title]' );
	var winner = drawer.querySelector( '[data-cgc-drawer-winner]' );
	var winnerField = drawer.querySelector( '[data-cgc-drawer-winner-field]' );
	var method = drawer.querySelector( '[data-cgc-drawer-method]' );
	var opener = null;

	function option( value, text ) {
		var el = document.createElement( 'option' );
		el.value = value;
		el.textContent = text;
		return el;
	}

	function syncWinner() {
		var none = method.value === 'double_forfeit';
		winnerField.hidden = none;
		winner.disabled = none;
	}

	function open( button ) {
		opener = button;
		matchField.value = button.getAttribute( 'data-match' );
		title.textContent = button.getAttribute( 'data-code' ) + ': ' + button.getAttribute( 'data-name-a' ) + ' v ' + button.getAttribute( 'data-name-b' );
		winner.innerHTML = '';
		winner.appendChild( option( button.getAttribute( 'data-team-a' ), button.getAttribute( 'data-name-a' ) ) );
		winner.appendChild( option( button.getAttribute( 'data-team-b' ), button.getAttribute( 'data-name-b' ) ) );
		syncWinner();
		wrap.hidden = false;
		method.focus();
	}

	function close() {
		wrap.hidden = true;
		if ( opener ) {
			opener.focus();
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-cgc-override]' );
		if ( button ) {
			open( button );
		}
	} );
	method.addEventListener( 'change', syncWinner );
	// The drawer is inside the scrim: only a press on the scrim itself closes it.
	scrim.addEventListener( 'click', function ( event ) {
		if ( event.target === scrim ) {
			close();
		}
	} );
	drawer.querySelectorAll( '[data-cgc-drawer-close]' ).forEach( function ( el ) {
		el.addEventListener( 'click', close );
	} );
	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Escape' && ! wrap.hidden ) {
			close();
		}
	} );
} )();
