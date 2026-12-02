( function () {
	// Polls the match chat every 30 seconds and adds new messages. The server draws (and escapes) each message.
	var box = document.querySelector( '[data-cgc-chat]' );
	if ( ! box ) {
		return;
	}
	var list = box.querySelector( '[data-cgc-chat-messages]' );
	var marker = box.querySelector( '[data-cgc-chat-last]' );
	var last = parseInt( marker ? marker.getAttribute( 'data-cgc-chat-last' ) : '0', 10 ) || 0;
	var interval = parseInt( box.getAttribute( 'data-interval' ), 10 ) || 30000;

	function poll() {
		var url = box.getAttribute( 'data-ajax' ) +
			'?action=cgc_chat_poll&match=' + encodeURIComponent( box.getAttribute( 'data-match' ) ) +
			'&after=' + last + '&nonce=' + encodeURIComponent( box.getAttribute( 'data-nonce' ) );
		fetch( url, { credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( body ) {
				if ( body && body.success && body.data.html ) {
					list.insertAdjacentHTML( 'beforeend', body.data.html );
					last = body.data.last;
					list.scrollTop = list.scrollHeight;
				}
			} )
			.catch( function () {
				// A failed poll is tried again at the next interval.
			} );
	}

	window.setInterval( poll, interval );
	list.scrollTop = list.scrollHeight;
}() );
