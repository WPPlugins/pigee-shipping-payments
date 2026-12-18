/* Pigee Pay in the Checkout block: the ways to pay by name (M-Pesa or mobile money, then card). */
( function ( wc, wp ) {
	var settings = wc.wcSettings.getSetting( 'pigeeshippingpayments_gateway_data', {} );
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var decode = wp.htmlEntities.decodeEntities;
	var __ = wp.i18n.__;
	var title = decode( settings.title || __( 'Pigee Pay', 'pigee-shipping-payments' ) );

	var Content = function ( props ) {
		var billing = props.billing && props.billing.billingAddress ? props.billing.billingAddress.country : '';
		var shipping = props.shippingData && props.shippingData.shippingAddress ? props.shippingData.shippingAddress.country : '';
		var country = billing || shipping || settings.country || '';
		var m = useState( settings.methods || [] );
		var methods = m[ 0 ];
		var setMethods = m[ 1 ];
		var c = useState( '' );
		var chosen = c[ 0 ];
		var setChosen = c[ 1 ];
		var p = useState( '' );
		var phone = p[ 0 ];
		var setPhone = p[ 1 ];
		// 2.0.1: what is missing before Pigee Pay can be used ('' when a Pigee delivery is chosen).
		var gap = '';
		var sd = props.shippingData || null;
		var gaps = settings.gap || {};
		if ( sd && sd.needsShipping ) {
			var addr = sd.shippingAddress || {};
			var packages = sd.shippingRates || [];
			var offered = false;
			var chosenAll = packages.length > 0;
			packages.forEach( function ( pack ) {
				var picked = false;
				( pack.shipping_rates || [] ).forEach( function ( rate ) {
					if ( rate.method_id === settings.deliveryId ) {
						offered = true;
						picked = picked || !! rate.selected;
					}
				} );
				chosenAll = chosenAll && picked;
			} );
			if ( ! chosenAll ) {
				if ( ! addr.country || ( ! addr.postcode && ! addr.city ) ) {
					gap = gaps.address || '';
				} else {
					gap = ( offered ? gaps.choose : gaps.none ) || '';
				}
			}
		}
		var current = null;
		methods.forEach( function ( method ) {
			if ( method.id === chosen ) {
				current = method;
			}
		} );
		if ( ! current && methods.length ) {
			current = methods[ 0 ];
		}

		useEffect(
			function () {
				if ( ! country || ! settings.methodsUrl || country === settings.country ) {
					return;
				}
				var live = true;
				window
					.fetch( settings.methodsUrl + ( settings.methodsUrl.indexOf( '?' ) > -1 ? '&' : '?' ) + 'country=' + encodeURIComponent( country ) )
					.then( function ( r ) {
						return r.json();
					} )
					.then( function ( d ) {
						if ( live && d && d.methods && d.methods.length ) {
							setMethods( d.methods );
						}
					} )
					.catch( function () {} );
				return function () {
					live = false;
				};
			},
			[ country ]
		);

		useEffect(
			function () {
				if ( ! props.eventRegistration || ! props.eventRegistration.onPaymentSetup ) {
					return;
				}
				return props.eventRegistration.onPaymentSetup( function () {
					var types = props.emitResponse ? props.emitResponse.responseTypes : { SUCCESS: 'success', ERROR: 'error' };
					if ( gap ) {
						return { type: types.ERROR, message: gap };
					}
					if ( current && current.needs_phone && ! phone.replace( /\D/g, '' ) ) {
						return { type: types.ERROR, message: __( 'Please enter the mobile money number to pay from.', 'pigee-shipping-payments' ) };
					}
					return {
						type: types.SUCCESS,
						meta: { paymentMethodData: { pigee_method: current ? current.id : 'card', pigee_phone: current && current.needs_phone ? phone : '' } },
					};
				} );
			},
			[ current ? current.id : '', phone, gap ]
		);

		var rows = methods.map( function ( method ) {
			return el(
				'label',
				{ key: method.id, className: 'pigee-sp-method', style: { display: 'block', margin: '4px 0' } },
				el( 'input', {
					type: 'radio',
					name: 'pigee_method_choice',
					value: method.id,
					checked: !! current && current.id === method.id,
					onChange: function () {
						setChosen( method.id );
					},
				} ),
				' ',
				decode( method.label ),
				method.networks && method.networks.length ? el( 'small', null, ' (' + method.networks.join( ', ' ) + ')' ) : null
			);
		} );
		return el(
			'div',
			{ className: 'pigee-sp-methods' },
			gap ? el( 'p', { className: 'pigee-sp-gap', role: 'status' }, el( 'strong', null, gap ) ) : null,
			settings.description ? el( 'p', null, decode( settings.description ) ) : null,
			methods.length > 1 ? rows : null,
			current && current.needs_phone
				? el(
						'p',
						null,
						el(
							'label',
							null,
							__( 'Mobile money number', 'pigee-shipping-payments' ),
							el( 'br' ),
							el( 'input', {
								type: 'tel',
								inputMode: 'tel',
								autoComplete: 'tel',
								value: phone,
								onChange: function ( e ) {
									setPhone( e.target.value );
								},
							} )
						),
						el( 'br' ),
						el( 'small', null, __( 'We send a request to this phone. You enter your PIN there to pay.', 'pigee-shipping-payments' ) )
				  )
				: null
		);
	};
	wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'pigeeshippingpayments_gateway',
		label: el( 'span', { className: 'pigee-sp-label' }, settings.icon ? el( 'img', { src: settings.icon, alt: '', width: 28, height: 28, style: { verticalAlign: 'middle', marginInlineEnd: '8px' } } ) : null, title ),
		ariaLabel: title,
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function () {
			return !! settings.available;
		},
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )( window.wc, window.wp );
