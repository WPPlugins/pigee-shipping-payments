<?php
/**
 * Pigee Pay in the Checkout block.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Block payment method.
 */
final class Pigee_SP_Blocks_Payment extends AbstractPaymentMethodType {

	/**
	 * Same id as the gateway.
	 *
	 * @var string
	 */
	protected $name = 'pigeeshippingpayments_gateway';

	/**
	 * Loads the gateway's settings.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_pigeeshippingpayments_gateway_settings', array() );
	}

	/**
	 * Is the gateway switched on?
	 *
	 * @return bool
	 */
	public function is_active() {
		return ! empty( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
	}

	/**
	 * The script that shows the method.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script( 'pigee-sp-blocks-payment', PIGEE_SP_URL . 'assets/js/blocks-payment.js', array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ), PIGEE_SP_VERSION, true );
		wp_set_script_translations( 'pigee-sp-blocks-payment', 'pigee-shipping-payments', PIGEE_SP_PATH . 'languages' );
		return array( 'pigee-sp-blocks-payment' );
	}

	/**
	 * What the script needs.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$gateways  = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$gateway   = isset( $gateways[ $this->name ] ) ? $gateways[ $this->name ] : null;
		$available = $gateway && $gateway->is_available();
		return array(
			'title'       => $gateway ? $gateway->title : __( 'Pigee Pay', 'pigee-shipping-payments' ),
			'description' => $gateway ? $gateway->description : '',
			'icon'        => PIGEE_SP_URL . 'assets/img/pigee-pay.svg',
			'available'   => (bool) $available,
			'country'     => Pigee_SP_Pay_Methods::shopper_country(),
			'methods'     => $available ? Pigee_SP_Pay_Methods::methods( Pigee_SP_Pay_Methods::shopper_country() ) : Pigee_SP_Pay_Methods::card_only(),
			'methodsUrl'  => esc_url_raw( rest_url( 'pigee-sp/v1/methods' ) ),
			'supports'    => array( 'products' ),
			// 2.0.1: the lines shown while no Pigee delivery is chosen, and the delivery method's id.
			'deliveryId'  => Pigee_SP_Orders::METHOD,
			'gap'         => Pigee_SP_Gateway::gap_messages(),
		);
	}
}
