/* Classic checkout: a change of insurance choice refreshes the order review. */
( function ( $ ) {
	$( document.body ).on( 'change', 'input[name="pigee_insurance"], input[name="pigee_insurance_terms"]', function () {
		$( document.body ).trigger( 'update_checkout' );
	} );
} )( jQuery );
/* Classic checkout: the mobile money number is only asked for when M-Pesa or mobile money is picked. */
( function ( $ ) {
	function toggle() {
		var picked = $( 'input[name="pigee_method"]:checked' );
		$( '.pigee-sp-phone' ).toggle( ! picked.length || '1' === String( picked.data( 'phone' ) ) );
	}
	$( document.body ).on( 'change', 'input[name="pigee_method"]', toggle ).on( 'updated_checkout payment_method_selected', toggle );
	$( toggle );
} )( jQuery );
