/* Checkout and cart blocks: when no courier could price the shopper's address, Pigee's own words
   (extensions.pigee-delivery.no_rate) as a notice, instead of only WooCommerce's "No shipping options". */
( function ( wp ) {
	if ( ! wp || ! wp.data || ! wp.data.subscribe ) {
		return;
	}
	var ID = 'pigee-sp-no-rate';
	var CONTEXTS = [ 'wc/checkout', 'wc/cart' ];
	var shown = '';
	wp.data.subscribe( function () {
		var store = wp.data.select( 'wc/store/cart' );
		var notices = wp.data.dispatch( 'core/notices' );
		if ( ! store || ! store.getCartData || ! notices ) {
			return;
		}
		var cart = store.getCartData() || {};
		var ext = ( cart.extensions && cart.extensions[ 'pigee-delivery' ] ) || {};
		var packages = cart.shippingRates || [];
		var none = packages.length > 0 && packages.every( function ( p ) {
			return ! p.shipping_rates || ! p.shipping_rates.length;
		} );
		var next = none && ext.no_rate ? String( ext.no_rate ) : '';
		if ( next === shown ) {
			return;
		}
		shown = next;
		CONTEXTS.forEach( function ( context ) {
			notices.removeNotice( ID, context );
			if ( next ) {
				notices.createNotice( 'info', next, { id: ID, context: context, isDismissible: false } );
			}
		} );
	} );
} )( window.wp );
