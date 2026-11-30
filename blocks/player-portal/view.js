( function () {
	// Updates the tier badge as the player types their rounds. The thresholds come from the page (the CGC tier rules).
	var input = document.getElementById( 'cgc-pf-rounds' );
	var badge = document.querySelector( '[data-cgc-tier-badge]' );
	if ( ! input || ! badge ) {
		return;
	}
	var t1 = parseInt( badge.getAttribute( 'data-t1' ), 10 );
	var t2 = parseInt( badge.getAttribute( 'data-t2' ), 10 );
	var none = badge.getAttribute( 'data-none' ) || '';
	input.addEventListener( 'input', function () {
		var rounds = parseInt( input.value, 10 );
		if ( isNaN( rounds ) || rounds < t2 ) {
			badge.textContent = none;
		} else if ( rounds >= t1 ) {
			badge.textContent = 'T1';
		} else {
			badge.textContent = 'T2';
		}
	} );
} )();
