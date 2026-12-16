/* Order received page: waits for a mobile money payment, asking the shop every 5 seconds. */
( function () {
	var cfg = window.pigeeSpMobileMoney;
	var box = document.getElementById( 'pigee-sp-mm' );
	if ( ! cfg || ! box ) {
		return;
	}
	var state = box.querySelector( '.pigee-sp-mm-state' );
	var tries = 0;
	function check() {
		tries++;
		window
			.fetch( cfg.url, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( { order: cfg.order, key: cfg.key } ),
			} )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( d ) {
				if ( d && 'paid' === d.status ) {
					window.location.reload();
					return;
				}
				if ( d && ( 'failed' === d.status || 'needs_review' === d.status ) ) {
					state.textContent = d.message || ( 'failed' === d.status ? cfg.failed : cfg.review );
					return;
				}
				next();
			} )
			.catch( next );
	}
	function next() {
		// Five seconds apart for ten minutes, then the shopper can use the button.
		if ( tries < 120 ) {
			window.setTimeout( check, 5000 );
		}
	}
	window.setTimeout( check, 5000 );
} )();
