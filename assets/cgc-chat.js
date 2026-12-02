( function () {
	// Polls the match chat every 30 seconds and redraws it, so a message an organiser hid or a player flagged
	// changes on screen too. The server draws (and escapes) every message.
	var box = document.querySelector( '[data-cgc-chat]' );
	if ( ! box ) {
		return;
	}
	var list = box.querySelector( '[data-cgc-chat-messages]' );
	var interval = parseInt( box.getAttribute( 'data-interval' ), 10 ) || 30000;
	var shown = list.innerHTML;

	function poll() {
		var url = box.getAttribute( 'data-ajax' ) +
			'?action=cgc_chat_poll&match=' + encodeURIComponent( box.getAttribute( 'data-match' ) ) +
			'&nonce=' + encodeURIComponent( box.getAttribute( 'data-nonce' ) );
		fetch( url, { credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( body ) {
				if ( body && body.success && body.data.html !== shown ) {
					var atBottom = list.scrollTop + list.clientHeight >= list.scrollHeight - 20;
					list.innerHTML = body.data.html;
					shown = body.data.html;
					if ( atBottom ) {
						list.scrollTop = list.scrollHeight;
					}
				}
			} )
			.catch( function () {
				// A failed poll is tried again at the next interval.
			} );
	}

	window.setInterval( poll, interval );
	list.scrollTop = list.scrollHeight;
}() );
