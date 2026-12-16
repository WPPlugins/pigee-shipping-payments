<?php
/**
 * Plugin Name: Pigee Shipping & Payments
 * Plugin URI: https://www.pigeepost.com/
 * Description: Live delivery prices, payments and an optional marketplace mode for WooCommerce, through your Pigee account.
 * Version: 2.0.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: Pigee Inc.
 * Author URI: https://www.pigeepost.com
 * Text Domain: pigee-shipping-payments
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * WC requires at least: 9.0
 * WC tested up to: 11.3
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PIGEE_SP_VERSION', '2.0.0' );
define( 'PIGEE_SP_FILE', __FILE__ );
define( 'PIGEE_SP_PATH', plugin_dir_path( __FILE__ ) );
define( 'PIGEE_SP_URL', plugin_dir_url( __FILE__ ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Loads the plugin once WooCommerce is there.
 */
function pigee_sp_load() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	foreach ( array( 'settings', 'logger', 'api', 'packer', 'shipping-method', 'gateway', 'orders', 'insurance', 'marketplace', 'courier', 'pay-methods', 'admin' ) as $pigee_sp_file ) {
		require_once PIGEE_SP_PATH . 'includes/class-pigee-sp-' . $pigee_sp_file . '.php';
	}
	// On init, so WooCommerce's shipping zones are ready when 1.x settings are carried over.
	add_action( 'init', array( 'Pigee_SP_Settings', 'maybe_upgrade' ), 5 );
	Pigee_SP_Orders::init();
	Pigee_SP_Insurance::init();
	Pigee_SP_Marketplace::init();
	Pigee_SP_Courier::init();
	Pigee_SP_Pay_Methods::init();
	Pigee_SP_Admin::init();

	add_filter(
		'woocommerce_shipping_methods',
		static function ( $methods ) {
			$methods['pigeeshippingpayments'] = 'Pigee_SP_Shipping_Method';
			return $methods;
		}
	);
	add_filter(
		'woocommerce_payment_gateways',
		static function ( $gateways ) {
			$gateways[] = 'Pigee_SP_Gateway';
			return $gateways;
		}
	);
	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		static function ( $registry ) {
			require_once PIGEE_SP_PATH . 'includes/class-pigee-sp-blocks-payment.php';
			$registry->register( new Pigee_SP_Blocks_Payment() );
		}
	);
}
add_action( 'plugins_loaded', 'pigee_sp_load', 11 );

register_activation_hook(
	__FILE__,
	static function () {
		// The setup page opens once after activation (see Pigee_SP_Admin).
		set_transient( 'pigee_sp_activated', 1, 60 );
	}
);
