<?php
/**
 * Delivery insurance at checkout. The choices and their prices come from Pigee with the
 * delivery prices and are kept in the shopper's session: the browser only says which one.
 * A choice only counts once the shopper has accepted the insurer's terms and Pigee has
 * recorded that. Nothing is shown unless the server says this shop may sell insurance.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Insurance.
 */
class Pigee_SP_Insurance {

	const FEE_ID = 'pigee-insurance';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'add_fee' ) );
		add_action( 'woocommerce_review_order_after_shipping', array( __CLASS__, 'classic_fields' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'classic_update' ) );
		add_action( 'woocommerce_checkout_create_order_fee_item', array( __CLASS__, 'mark_fee' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_on_order' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'save_on_order' ) );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::store_api();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'store_api' ) );
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'scripts' ) );
	}

	/**
	 * May this shop sell insurance?
	 *
	 * @return bool
	 */
	public static function on() {
		return Pigee_SP_API::can( 'insurance' );
	}

	/**
	 * Keeps the choices that came with a delivery quote.
	 *
	 * @param string $merchant Merchant key, '' for the shop.
	 * @param array  $result   Pigee_SP_Shipping_Method::quote() result.
	 */
	public static function remember( $merchant, array $result ) {
		if ( ! WC()->session ) {
			return;
		}
		$options = array();
		foreach ( self::on() ? $result['insurances'] : array() as $o ) {
			if ( empty( $o['request_id'] ) || empty( $o['key'] ) || 'no_cover' === $o['key'] || (float) ( isset( $o['cost'] ) ? $o['cost'] : 0 ) <= 0 ) {
				continue;
			}
			$options[ (string) $o['request_id'] ] = array(
				'request_id' => (string) $o['request_id'],
				'key'        => sanitize_key( $o['key'] ),
				'label'      => sanitize_text_field( isset( $o['label'] ) ? $o['label'] : '' ),
				'cover'      => sanitize_text_field( isset( $o['cover_text'] ) ? $o['cover_text'] : '' ),
				'cost'       => round( (float) $o['cost'], 2 ),
				'terms_url'  => esc_url_raw( isset( $o['terms']['url'] ) ? (string) $o['terms']['url'] : '' ),
			);
		}
		WC()->session->set( 'pigee_sp_ins_options', $options );
		$choice = WC()->session->get( 'pigee_sp_ins_choice' );
		if ( is_array( $choice ) && ! isset( $options[ $choice['request_id'] ] ) ) {
			WC()->session->set( 'pigee_sp_ins_choice', null );
		}
	}

	/**
	 * The choices for this basket.
	 *
	 * @return array
	 */
	public static function options() {
		$options = WC()->session ? WC()->session->get( 'pigee_sp_ins_options', array() ) : array();
		return is_array( $options ) ? $options : array();
	}

	/**
	 * The accepted choice, or null.
	 *
	 * @return array|null
	 */
	public static function choice() {
		$choice  = WC()->session ? WC()->session->get( 'pigee_sp_ins_choice' ) : null;
		$options = self::options();
		return is_array( $choice ) && isset( $options[ $choice['request_id'] ] ) && Pigee_SP_Orders::cart_uses_pigee_delivery() ? $options[ $choice['request_id'] ] : null;
	}

	/**
	 * The shopper picks a choice (or none). Returns an error message, or ''.
	 *
	 * @param string $request_id One of the offered ids, or '' for no cover.
	 * @param bool   $terms      They ticked the insurer's terms.
	 * @return string
	 */
	public static function choose( $request_id, $terms ) {
		if ( ! WC()->session ) {
			return '';
		}
		$options = self::options();
		$current = WC()->session->get( 'pigee_sp_ins_choice' );
		if ( '' === $request_id || ! isset( $options[ $request_id ] ) ) {
			WC()->session->set( 'pigee_sp_ins_choice', null );
			return '';
		}
		if ( is_array( $current ) && $current['request_id'] === $request_id ) {
			return '';
		}
		WC()->session->set( 'pigee_sp_ins_choice', null );
		if ( ! $terms ) {
			return __( 'Please accept the insurance terms to add insurance.', 'pigee-shipping-payments' );
		}
		$result = Pigee_SP_API::post(
			'store/v2/insurance/accept',
			array(
				'request_id'     => $request_id,
				'terms_accepted' => true,
			),
			15
		);
		if ( ! $result['ok'] ) {
			return $result['message'] ? $result['message'] : __( 'Insurance could not be added. You can still order without it.', 'pigee-shipping-payments' );
		}
		WC()->session->set( 'pigee_sp_ins_choice', array( 'request_id' => $request_id ) );
		return '';
	}

	/**
	 * Adds the fee, at the price Pigee gave.
	 *
	 * @param WC_Cart $cart Cart.
	 */
	public static function add_fee( $cart ) {
		$choice = self::choice();
		if ( $choice ) {
			$cart->fees_api()->add_fee(
				array(
					'id'      => self::FEE_ID,
					/* translators: %s: insurance level name */
					'name'    => sprintf( __( 'Delivery insurance (%s)', 'pigee-shipping-payments' ), $choice['label'] ),
					'amount'  => $choice['cost'],
					'taxable' => false,
				)
			);
		}
	}

	/**
	 * Marks the order's fee line as the insurance (it is never found by its name).
	 *
	 * @param WC_Order_Item_Fee $item    Fee line.
	 * @param string            $fee_key Fee id.
	 */
	public static function mark_fee( $item, $fee_key ) {
		if ( self::FEE_ID === $fee_key ) {
			$item->add_meta_data( '_pigee_insurance', 'yes', true );
		}
	}

	/**
	 * Keeps the accepted offer on the order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function save_on_order( $order ) {
		$choice = self::choice();
		$order->update_meta_data( '_pigee_insurance_request_id', $choice ? $choice['request_id'] : '' );
		$order->update_meta_data( '_pigee_insurance_code', $choice ? $choice['key'] : '' );
	}

	/**
	 * Classic checkout: the choices, inside the order review so they refresh with it.
	 */
	public static function classic_fields() {
		$options = self::options();
		if ( ! $options || ! Pigee_SP_Orders::cart_uses_pigee_delivery() ) {
			return;
		}
		$choice = self::choice();
		$terms  = '';
		echo '<tr class="pigee-sp-insurance"><th>' . esc_html__( 'Delivery insurance', 'pigee-shipping-payments' ) . '</th><td>';
		echo '<label><input type="radio" name="pigee_insurance" value="" ' . checked( null === $choice, true, false ) . '> ' . esc_html__( 'No cover', 'pigee-shipping-payments' ) . '</label><br>';
		foreach ( $options as $o ) {
			$terms = $o['terms_url'] ? $o['terms_url'] : $terms;
			echo '<label><input type="radio" name="pigee_insurance" value="' . esc_attr( $o['request_id'] ) . '" ' . checked( $choice && $choice['request_id'] === $o['request_id'], true, false ) . '> ';
			echo esc_html( $o['label'] . ( $o['cover'] ? ' (' . $o['cover'] . ')' : '' ) ) . ' ' . wp_kses_post( wc_price( $o['cost'] ) ) . '</label><br>';
		}
		echo '<label><input type="checkbox" name="pigee_insurance_terms" value="1" ' . checked( null !== $choice, true, false ) . '> ';
		if ( $terms ) {
			/* translators: %s: link to the insurance terms */
			echo wp_kses_post( sprintf( __( 'I accept the <a href="%s" target="_blank" rel="noopener noreferrer">insurance terms</a>', 'pigee-shipping-payments' ), esc_url( $terms ) ) );
		} else {
			esc_html_e( 'I accept the insurance terms', 'pigee-shipping-payments' );
		}
		echo '</label></td></tr>';
	}

	/**
	 * Classic checkout: the form was changed.
	 *
	 * @param string $post_data Serialised checkout form.
	 */
	public static function classic_update( $post_data ) {
		$form = array();
		parse_str( (string) $post_data, $form );
		$error = self::choose( isset( $form['pigee_insurance'] ) ? sanitize_text_field( wp_unslash( $form['pigee_insurance'] ) ) : '', ! empty( $form['pigee_insurance_terms'] ) );
		if ( $error ) {
			wc_add_notice( $error, 'notice' );
		}
	}

	/**
	 * Checkout block: the choices travel with the cart, and a choice is an update to it.
	 */
	public static function store_api() {
		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'      => 'cart',
					'namespace'     => 'pigee-insurance',
					'data_callback' => static function () {
						$choice = self::choice();
						return array(
							'options' => array_values( self::options() ),
							'chosen'  => $choice ? $choice['request_id'] : '',
							'error'   => WC()->session ? (string) WC()->session->get( 'pigee_sp_ins_error', '' ) : '',
						);
					},
					'schema_type'   => ARRAY_A,
				)
			);
		}
		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			woocommerce_store_api_register_update_callback(
				array(
					'namespace' => 'pigee-insurance',
					'callback'  => static function ( $data ) {
						$error = self::choose( isset( $data['request_id'] ) ? sanitize_text_field( (string) $data['request_id'] ) : '', ! empty( $data['terms'] ) );
						if ( WC()->session ) {
							WC()->session->set( 'pigee_sp_ins_error', $error );
						}
					},
				)
			);
		}
	}

	/**
	 * Scripts for the checkout page.
	 */
	public static function scripts() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! self::on() ) {
			return;
		}
		if ( has_block( 'woocommerce/checkout' ) ) {
			wp_enqueue_script( 'pigee-sp-blocks-insurance', PIGEE_SP_URL . 'assets/js/blocks-insurance.js', array( 'wp-plugins', 'wp-element', 'wp-i18n', 'wp-data', 'wc-blocks-checkout' ), PIGEE_SP_VERSION, true );
			wp_set_script_translations( 'pigee-sp-blocks-insurance', 'pigee-shipping-payments', PIGEE_SP_PATH . 'languages' );
		} else {
			wp_enqueue_script( 'pigee-sp-checkout', PIGEE_SP_URL . 'assets/js/checkout.js', array( 'jquery' ), PIGEE_SP_VERSION, true );
		}
	}
}
