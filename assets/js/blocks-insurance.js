/* Delivery insurance in the Checkout block. The choices and prices come with the cart from the server. */
( function ( wc, wp ) {
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var checkout = wc.blocksCheckout;
	if ( ! checkout || ! checkout.ExperimentalOrderShippingPackages || ! checkout.extensionCartUpdate ) {
		return;
	}
	var Insurance = function ( props ) {
		var data = ( props.extensions && props.extensions[ 'pigee-insurance' ] ) || {};
		var options = data.options || [];
		var state = wp.element.useState( { id: data.chosen || '', terms: !! data.chosen } );
		var choice = state[ 0 ];
		var setChoice = state[ 1 ];
		if ( ! options.length ) {
			return null;
		}
		var send = function ( next ) {
			setChoice( next );
			checkout.extensionCartUpdate( { namespace: 'pigee-insurance', data: { request_id: next.id, terms: next.terms } } );
		};
		var termsUrl = '';
		var rows = [
			el( 'label', { key: 'none', style: { display: 'block' } }, el( 'input', { type: 'radio', name: 'pigee_insurance', checked: ! choice.id, onChange: function () { send( { id: '', terms: false } ); } } ), ' ', __( 'No cover', 'pigee-shipping-payments' ) ),
		];
		options.forEach( function ( o ) {
			termsUrl = o.terms_url || termsUrl;
			rows.push( el( 'label', { key: o.request_id, style: { display: 'block' } }, el( 'input', { type: 'radio', name: 'pigee_insurance', checked: choice.id === o.request_id, onChange: function () { send( { id: o.request_id, terms: choice.terms } ); } } ), ' ', o.label + ( o.cover ? ' (' + o.cover + ')' : '' ) + ': ' + Number( o.cost ).toFixed( 2 ) ) );
		} );
		rows.push( el( 'label', { key: 'terms', style: { display: 'block', marginTop: '6px' } }, el( 'input', { type: 'checkbox', checked: choice.terms, onChange: function ( e ) { send( { id: choice.id, terms: e.target.checked } ); } } ), ' ', termsUrl ? el( 'a', { href: termsUrl, target: '_blank', rel: 'noopener noreferrer' }, __( 'I accept the insurance terms', 'pigee-shipping-payments' ) ) : __( 'I accept the insurance terms', 'pigee-shipping-payments' ) ) );
		if ( data.error ) {
			rows.push( el( 'p', { key: 'error', role: 'alert' }, data.error ) );
		}
		return el( 'div', { className: 'pigee-sp-insurance' }, el( 'strong', null, __( 'Delivery insurance', 'pigee-shipping-payments' ) ), rows );
	};
	wp.plugins.registerPlugin( 'pigee-sp-insurance', {
		scope: 'woocommerce-checkout',
		render: function () {
			return el( checkout.ExperimentalOrderShippingPackages, null, el( Insurance ) );
		},
	} );
} )( window.wc, window.wp );
