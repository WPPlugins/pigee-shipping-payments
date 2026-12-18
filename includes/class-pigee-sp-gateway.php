<?php
/**
 * "Pay with Pigee": the shopper pays on a secure Pigee payment page and comes back.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Payment gateway.
 */
class Pigee_SP_Gateway extends WC_Payment_Gateway {

	/**
	 * Sets the gateway up.
	 */
	public function __construct() {
		$this->id                 = 'pigeeshippingpayments_gateway';
		$this->icon               = PIGEE_SP_URL . 'assets/img/pigee-pay.svg';
		$this->has_fields         = true;
		$this->method_title       = __( 'Pigee Pay', 'pigee-shipping-payments' );
		$this->method_description = __( 'Shoppers pay on a secure Pigee payment page. Pigee chooses the best way to take the payment for the currency and country.', 'pigee-shipping-payments' );
		$this->supports           = array( 'products' );
		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'payment_title', __( 'Pigee Pay', 'pigee-shipping-payments' ) );
		$this->description = $this->get_option( 'description' );
		// 1.x installs saved "Stripe" in the description. The shopper is not told who processes it.
		if ( false !== stripos( (string) $this->description, 'stripe' ) ) {
			$this->description = __( 'Pay securely with Pigee.', 'pigee-shipping-payments' );
		}
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'update_option_woocommerce_' . $this->id . '_settings', array( $this, 'tell_pigee' ), 10, 2 );
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'       => array(
				'title'   => __( 'Enable/Disable', 'pigee-shipping-payments' ),
				'label'   => __( 'Enable Pigee Pay', 'pigee-shipping-payments' ),
				'type'    => 'checkbox',
				'default' => 'no',
			),
			'payment_title' => array(
				'title'   => __( 'Title', 'pigee-shipping-payments' ),
				'type'    => 'text',
				'default' => __( 'Pigee Pay', 'pigee-shipping-payments' ),
			),
			'description'   => array(
				'title'   => __( 'Description', 'pigee-shipping-payments' ),
				'type'    => 'textarea',
				'default' => __( 'Pay securely with Pigee.', 'pigee-shipping-payments' ),
			),
		);
	}

	/**
	 * Can this gateway take a payment now? Uses the remembered connection, not a new request.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled || '' === (string) Pigee_SP_Settings::get( 'api_key' ) ) {
			return false;
		}
		// Nothing to deliver: there is no Pigee delivery for the payment to cover.
		if ( WC()->cart && ! is_admin() && ! is_wc_endpoint_url( 'order-pay' ) && ! WC()->cart->needs_shipping() ) {
			return false;
		}
		// 2.0.1: Pigee Pay stays listed before a Pigee delivery is chosen (delivery_gap() says what is
		// missing and the order is refused until it is there). Hiding it left the checkout saying
		// "There are no payment methods available" before an address was even typed.
		// Payments need the server to confirm them to this plugin (signed_callbacks).
		return Pigee_SP_API::can( 'signed_callbacks' ) && parent::is_available();
	}

	/**
	 * What is missing before Pigee Pay can take this basket: '' when a Pigee delivery is chosen.
	 *
	 * @return string
	 */
	public static function delivery_gap() {
		if ( ! WC()->cart || is_wc_endpoint_url( 'order-pay' ) || ! WC()->cart->needs_shipping() || Pigee_SP_Orders::cart_uses_pigee_delivery() ) {
			return '';
		}
		$messages = self::gap_messages();
		$customer = WC()->customer;
		if ( ! $customer || ! $customer->get_shipping_country() || ( ! $customer->get_shipping_postcode() && ! $customer->get_shipping_city() ) ) {
			return $messages['address'];
		}
		$packages = WC()->shipping() ? (array) WC()->shipping()->get_packages() : array();
		foreach ( $packages as $package ) {
			foreach ( isset( $package['rates'] ) ? (array) $package['rates'] : array() as $rate ) {
				if ( is_object( $rate ) && Pigee_SP_Orders::METHOD === $rate->get_method_id() ) {
					return $messages['choose'];
				}
			}
		}
		return $messages['none'];
	}

	/**
	 * The three lines shown under Pigee Pay while no Pigee delivery is chosen.
	 *
	 * @return array
	 */
	public static function gap_messages() {
		return array(
			'address' => __( 'Enter your delivery address to see delivery options.', 'pigee-shipping-payments' ),
			'choose'  => __( 'Choose a Pigee delivery option above to pay with Pigee Pay.', 'pigee-shipping-payments' ),
			'none'    => __( 'There is no Pigee delivery option for this address yet, so Pigee Pay cannot be used. Please check the address or contact us.', 'pigee-shipping-payments' ),
		);
	}

	/**
	 * The ways to pay, by name: M-Pesa or mobile money where Pigee offers it, then card.
	 */
	public function payment_fields() {
		$gap = self::delivery_gap();
		if ( '' !== $gap ) {
			echo '<p class="pigee-sp-gap" role="status"><strong>' . esc_html( $gap ) . '</strong></p>';
		}
		if ( $this->description ) {
			echo '<p>' . wp_kses_post( $this->description ) . '</p>';
		}
		$methods = Pigee_SP_Pay_Methods::methods( Pigee_SP_Pay_Methods::shopper_country() );
		if ( count( $methods ) < 2 ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- display only; WooCommerce checks the nonce when the order is placed.
		$chosen = isset( $_POST['pigee_method'] ) ? sanitize_key( wp_unslash( $_POST['pigee_method'] ) ) : $methods[0]['id'];
		$phone  = false;
		echo '<fieldset class="pigee-sp-methods"><legend class="screen-reader-text">' . esc_html__( 'How would you like to pay?', 'pigee-shipping-payments' ) . '</legend>';
		foreach ( $methods as $method ) {
			$phone = $phone || $method['needs_phone'];
			echo '<label class="pigee-sp-method" style="display:block;margin:4px 0"><input type="radio" name="pigee_method" value="' . esc_attr( $method['id'] ) . '" data-phone="' . esc_attr( $method['needs_phone'] ? '1' : '0' ) . '" ' . checked( $chosen, $method['id'], false ) . '> ' . esc_html( $method['label'] );
			if ( $method['networks'] ) {
				echo ' <small>(' . esc_html( implode( ', ', $method['networks'] ) ) . ')</small>';
			}
			echo '</label>';
		}
		if ( $phone ) {
			echo '<p class="form-row form-row-wide pigee-sp-phone"><label for="pigee_phone">' . esc_html__( 'Mobile money number', 'pigee-shipping-payments' ) . '</label><input type="tel" inputmode="tel" autocomplete="tel" class="input-text" id="pigee_phone" name="pigee_phone" value=""><small>' . esc_html__( 'We send a request to this phone. You enter your PIN there to pay.', 'pigee-shipping-payments' ) . '</small></p>';
		}
		echo '</fieldset>';
	}

	/**
	 * The method the shopper picked and their phone, from the checkout (classic or block).
	 *
	 * @return array [ method row, phone ].
	 */
	private function picked() {
		$methods = Pigee_SP_Pay_Methods::methods( Pigee_SP_Pay_Methods::shopper_country() );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce has checked the checkout nonce before a gateway runs.
		$id    = isset( $_POST['pigee_method'] ) ? sanitize_key( wp_unslash( $_POST['pigee_method'] ) ) : '';
		$phone = isset( $_POST['pigee_phone'] ) ? preg_replace( '/[^0-9+]/', '', sanitize_text_field( wp_unslash( $_POST['pigee_phone'] ) ) ) : '';
		// phpcs:enable
		$method = Pigee_SP_Pay_Methods::find( $methods, $id );
		if ( ! $method ) {
			// Nothing picked: card, which is always there.
			$method = Pigee_SP_Pay_Methods::find( $methods, 'card' );
			$method = $method ? $method : Pigee_SP_Pay_Methods::card_only()[0];
		}
		return array( $method, $phone );
	}

	/**
	 * A Pigee delivery must be chosen, and a mobile money payment needs the number to send the request to.
	 *
	 * @return bool
	 */
	public function validate_fields() {
		// No Pigee delivery chosen: the order is refused with the line the shopper already saw.
		$gap = self::delivery_gap();
		if ( '' !== $gap ) {
			wc_add_notice( $gap, 'error' );
			return false;
		}
		list( $method, $phone ) = $this->picked();
		if ( $method['needs_phone'] && strlen( preg_replace( '/\D/', '', $phone ) ) < 9 ) {
			wc_add_notice( __( 'Please enter the mobile money number to pay from.', 'pigee-shipping-payments' ), 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Tells Pigee when payments are switched on or off, as 1.x did.
	 *
	 * @param array $old Old settings.
	 * @param array $new New settings.
	 */
	public function tell_pigee( $old, $new ) {
		$was = isset( $old['enabled'] ) ? $old['enabled'] : 'no';
		$now = isset( $new['enabled'] ) ? $new['enabled'] : 'no';
		if ( $was !== $now ) {
			Pigee_SP_API::post(
				'store/plugin/status',
				array(
					'store_type'    => 1,
					'api_key'       => (string) Pigee_SP_Settings::get( 'api_key' ),
					'plugin_type'   => 2,
					'plugin_status' => 'yes' === $now ? 1 : 0,
				)
			);
		}
	}

	/**
	 * Sends the shopper to pay.
	 *
	 * @param int $order_id Order.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}
		// Already paid (a second click, or a return after paying): nothing more to pay.
		if ( $order->is_paid() || Pigee_SP_Orders::confirm( $order ) ) {
			return array(
				'result'   => 'success',
				'redirect' => $order->get_checkout_order_received_url(),
			);
		}
		list( $method, $phone ) = $this->picked();
		// An unpaid order that already has a payment page for the same amount goes back to it.
		$url   = (string) $order->get_meta( '_pigee_pay_url' );
		$fresh = (int) $order->get_meta( '_pigee_pay_at' ) > time() - 20 * HOUR_IN_SECONDS;
		if ( '' === $url || ! $fresh || Pigee_SP_Orders::fingerprint( $order ) !== (string) $order->get_meta( '_pigee_pay_for' ) ) {
			$created = Pigee_SP_Orders::create( $order, true );
			if ( is_wp_error( $created ) ) {
				wc_add_notice( $created->get_error_message(), 'error' );
				return array( 'result' => 'failure' );
			}
			$url = $created;
		}
		if ( 'mobile_money' === $method['kind'] ) {
			// M-Pesa or mobile money: the request goes to the shopper's phone, and the next page waits for it.
			$sent = Pigee_SP_Pay_Methods::start( wc_get_order( $order_id ), $method['id'], $phone );
			if ( is_wp_error( $sent ) ) {
				wc_add_notice( $sent->get_error_message(), 'error' );
				return array( 'result' => 'failure' );
			}
			return array(
				'result'   => 'success',
				'redirect' => $order->get_checkout_order_received_url(),
			);
		}
		$paid_by = wc_get_order( $order_id );
		if ( $paid_by->get_meta( '_pigee_mm' ) ) {
			$paid_by->delete_meta_data( '_pigee_mm' );
			$paid_by->save();
		}
		return array(
			'result'   => 'success',
			'redirect' => $url,
		);
	}
}
