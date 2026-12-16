/* Merchant dashboard: "show me typical delivery prices". */
( function () {
	var button = document.getElementById( 'pigee-sp-preview' );
	var result = document.getElementById( 'pigee-sp-preview-result' );
	if ( ! button || ! result ) {
		return;
	}
	button.addEventListener( 'click', function () {
		var body = new URLSearchParams();
		body.append( 'action', 'pigee_sp_shipping_preview' );
		body.append( 'nonce', button.getAttribute( 'data-nonce' ) );
		button.disabled = true;
		result.textContent = '…';
		window.fetch( button.getAttribute( 'data-url' ), { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				result.textContent = json && json.data && json.data.text ? json.data.text : '';
			} )
			.catch( function () {
				result.textContent = '';
			} )
			.then( function () {
				button.disabled = false;
			} );
	} );
} )();
