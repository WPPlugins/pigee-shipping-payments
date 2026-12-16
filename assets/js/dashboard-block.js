/* The "Pigee merchant dashboard" block: shown on the page by the server, a label in the editor. */
( function ( wp ) {
	wp.blocks.registerBlockType( 'pigee/merchant-dashboard', {
		apiVersion: 2,
		title: wp.i18n.__( 'Pigee merchant dashboard', 'pigee-shipping-payments' ),
		category: 'widgets',
		icon: 'store',
		edit: function () {
			return wp.element.createElement( 'p', null, wp.i18n.__( 'Pigee merchant dashboard: signed-in merchants see their orders, products, statement and delivery settings here.', 'pigee-shipping-payments' ) );
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
