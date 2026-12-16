<?php
/**
 * Removes the plugin's own settings. Orders keep their Pigee references.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'pigee_sp_settings' );
delete_option( 'pigee_sp_version' );
delete_option( 'woocommerce_pigeeshippingpayments_settings' );
delete_option( 'woocommerce_pigeeshippingpayments_gateway_settings' );
delete_transient( 'pigee_sp_connection' );
delete_transient( 'pigee_sp_missing_dims' );
remove_role( 'pigee_merchant' );
