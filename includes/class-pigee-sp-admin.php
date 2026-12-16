<?php
/**
 * The setup page (WooCommerce > Pigee), notices and the product and order boxes.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin screens.
 */
class Pigee_SP_Admin {

	/**
	 * Hooks.
	 */
	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'first_run' ) );
		add_action( 'admin_post_pigee_sp_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PIGEE_SP_FILE ), array( __CLASS__, 'links' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'boxes' ) );
		add_action( 'woocommerce_product_options_shipping', array( __CLASS__, 'product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'product_save' ) );
	}

	/**
	 * The page's address.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=pigee-sp' );
	}

	/**
	 * Menu entry under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Pigee', 'pigee-shipping-payments' ), __( 'Pigee', 'pigee-shipping-payments' ), 'manage_woocommerce', 'pigee-sp', array( __CLASS__, 'page' ) );
	}

	/**
	 * Opens the setup page once, right after the plugin is switched on.
	 */
	public static function first_run() {
		if ( get_transient( 'pigee_sp_activated' ) && current_user_can( 'manage_woocommerce' ) && ! wp_doing_ajax() && ! isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			delete_transient( 'pigee_sp_activated' );
			if ( '' === (string) Pigee_SP_Settings::get( 'api_key' ) ) {
				wp_safe_redirect( self::url() );
				exit;
			}
		}
	}

	/**
	 * Styles for the page and the order boxes.
	 */
	public static function styles() {
		wp_enqueue_style( 'pigee-sp-admin', PIGEE_SP_URL . 'assets/css/admin.css', array(), PIGEE_SP_VERSION );
	}

	/**
	 * "Settings" on the Plugins page.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'pigee-shipping-payments' ) . '</a>' );
		return $links;
	}

	/**
	 * Products that will be priced with the default box, because they have no weight or size.
	 *
	 * @return array [ count, [ id => name ] (up to 10) ]
	 */
	public static function missing_dims() {
		$cached = get_transient( 'pigee_sp_missing_dims' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$found = array();
		$count = 0;
		foreach ( wc_get_products( array( 'limit' => 300, 'status' => 'publish', 'virtual' => false ) ) as $product ) {
			if ( $product->needs_shipping() && ! $product->is_type( 'variable' ) && ( ! $product->has_weight() || ! $product->has_dimensions() ) ) {
				++$count;
				if ( count( $found ) < 10 ) {
					$found[ $product->get_id() ] = $product->get_name();
				}
			}
		}
		$out = array( $count, $found );
		set_transient( 'pigee_sp_missing_dims', $out, 6 * HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Notices on WooCommerce screens.
	 */
	public static function notices() {
		$screen = get_current_screen();
		if ( ! $screen || ! current_user_can( 'manage_woocommerce' ) || false === strpos( (string) $screen->id, 'woocommerce' ) && 'product' !== $screen->post_type ) {
			return;
		}
		if ( '' === (string) Pigee_SP_Settings::get( 'api_key' ) ) {
			echo '<div class="notice notice-warning"><p>' . wp_kses_post( sprintf( /* translators: %s: link to the setup page */ __( 'Pigee Shipping & Payments is not connected yet. <a href="%s">Finish the setup</a>.', 'pigee-shipping-payments' ), esc_url( self::url() ) ) ) . '</p></div>';
			return;
		}
		list( $count, $found ) = self::missing_dims();
		if ( $count > 0 ) {
			$links = array();
			foreach ( $found as $id => $name ) {
				$links[] = '<a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( $name ) . '</a>';
			}
			echo '<div class="notice notice-info is-dismissible"><p>';
			/* translators: %d: number of products */
			echo esc_html( sprintf( _n( '%d product has no weight or size, so Pigee prices its delivery with your default box:', '%d products have no weight or size, so Pigee prices their delivery with your default box:', $count, 'pigee-shipping-payments' ), $count ) );
			echo ' ' . wp_kses_post( implode( ', ', $links ) ) . ( $count > count( $links ) ? ' &hellip;' : '' ) . '</p></div>';
		}
	}

	/**
	 * The "Who gets what" box on the order screen (marketplace mode).
	 */
	public static function boxes() {
		if ( ! Pigee_SP_Settings::marketplace_on() ) {
			return;
		}
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box(
			'pigee-sp-breakdown',
			__( 'Pigee: who gets what', 'pigee-shipping-payments' ),
			static function ( $post_or_order ) {
				$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
				if ( $order ) {
					Pigee_SP_Marketplace::admin_breakdown( $order );
				}
			},
			$screen,
			'normal'
		);
	}

	/**
	 * Product > Shipping: the merchant, and the free delivery override.
	 */
	public static function product_fields() {
		if ( ! Pigee_SP_Settings::marketplace_on() ) {
			return;
		}
		$options = array( '' => __( 'The shop itself', 'pigee-shipping-payments' ) );
		foreach ( get_users( array( 'role' => Pigee_SP_Marketplace::ROLE, 'number' => 500 ) ) as $user ) {
			$options[ $user->ID ] = $user->display_name;
		}
		woocommerce_wp_select(
			array(
				'id'      => '_pigee_merchant',
				'label'   => __( 'Pigee merchant', 'pigee-shipping-payments' ),
				'options' => $options,
			)
		);
		woocommerce_wp_select(
			array(
				'id'      => '_pigee_free_delivery',
				'label'   => __( 'Free domestic delivery', 'pigee-shipping-payments' ),
				'options' => array(
					''   => __( 'As the merchant has set', 'pigee-shipping-payments' ),
					'no' => __( 'Never for this product', 'pigee-shipping-payments' ),
				),
			)
		);
	}

	/**
	 * Saves the product fields.
	 *
	 * @param WC_Product $product Product.
	 */
	public static function product_save( $product ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checks the product nonce before this hook.
		if ( isset( $_POST['_pigee_merchant'] ) ) {
			$product->update_meta_data( '_pigee_merchant', absint( wp_unslash( $_POST['_pigee_merchant'] ) ) );
		}
		if ( isset( $_POST['_pigee_free_delivery'] ) ) {
			$product->update_meta_data( '_pigee_free_delivery', 'no' === sanitize_key( wp_unslash( $_POST['_pigee_free_delivery'] ) ) ? 'no' : '' );
		}
		// phpcs:enable
	}

	/**
	 * A posted text field.
	 *
	 * @param string $name Field name.
	 * @return string
	 */
	private static function field( $name ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in save().
		return isset( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) : '';
	}

	/**
	 * Saves the setup page.
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'pigee-shipping-payments' ), 403 );
		}
		check_admin_referer( 'pigee_sp_save' );
		$values = array(
			'mode'   => 'staging' === self::field( 'mode' ) ? 'staging' : 'live',
			'debug'  => self::field( 'debug' ) ? 'yes' : 'no',
			'origin' => array(),
			'box'    => array(),
		);
		// An empty key field keeps the saved key (the field never shows it).
		if ( '' !== self::field( 'api_key' ) ) {
			$values['api_key']        = self::field( 'api_key' );
			$values['signing_secret'] = '';
		}
		foreach ( array( 'line1', 'line2', 'city', 'state', 'postcode', 'country' ) as $key ) {
			$values['origin'][ $key ] = self::field( 'origin_' . $key );
		}
		$values['origin']['country'] = strtoupper( substr( $values['origin']['country'], 0, 2 ) );
		foreach ( array( 'length', 'width', 'height', 'weight' ) as $key ) {
			$values['box'][ $key ] = max( 0.05, (float) wc_format_decimal( self::field( 'box_' . $key ) ) );
		}
		$values['pickup_phone'] = preg_replace( '/[^0-9+ ]/', '', self::field( 'pickup_phone' ) );
		$courier_error          = '';
		if ( self::field( 'own_courier_form' ) && '' !== (string) Pigee_SP_Settings::get( 'api_key' ) ) {
			$courier_error = Pigee_SP_Courier::save(
				array(
					'mode'                 => self::field( 'own_courier_mode' ),
					'local_courier_quotes' => (bool) self::field( 'local_courier_quotes' ),
					'courier_code'         => self::field( 'own_courier_code' ),
					'remove_own_courier'   => (bool) self::field( 'remove_own_courier' ),
				)
			);
		}

		$mp    = (array) Pigee_SP_Settings::get( 'marketplace' );
		$rules = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked above; each value is cast below.
		foreach ( isset( $_POST['category_rule'] ) ? (array) wp_unslash( $_POST['category_rule'] ) : array() as $term_id => $percent ) {
			if ( '' !== trim( (string) $percent ) ) {
				$rules[ absint( $term_id ) ] = min( 100, max( 0, (float) wc_format_decimal( sanitize_text_field( (string) $percent ) ) ) );
			}
		}
		$values['marketplace'] = array(
			'enabled'            => self::field( 'mp_enabled' ) ? 'yes' : 'no',
			'release_rule'       => in_array( self::field( 'mp_release_rule' ), array( 'payment', 'delivery', 'days_after_delivery' ), true ) ? self::field( 'mp_release_rule' ) : 'delivery',
			'release_days'       => min( 90, absint( self::field( 'mp_release_days' ) ) ),
			'fee_payer'          => in_array( self::field( 'mp_fee_payer' ), array( 'merchant', 'owner', 'split' ), true ) ? self::field( 'mp_fee_payer' ) : 'merchant',
			'tax_to'             => 'merchant' === self::field( 'mp_tax_to' ) ? 'merchant' : 'owner',
			'commission_percent' => min( 100, max( 0, (float) wc_format_decimal( self::field( 'mp_commission_percent' ) ) ) ),
			'commission_fixed'   => max( 0, (float) wc_format_decimal( self::field( 'mp_commission_fixed' ) ) ),
			'commission_basis'   => 'item' === self::field( 'mp_commission_basis' ) ? 'item' : 'order',
			'category_rules'     => $rules,
			'dashboard_page'     => isset( $mp['dashboard_page'] ) ? absint( $mp['dashboard_page'] ) : 0,
		);
		// The marketplace fields are only on the page while marketplace mode is on.
		if ( ! isset( $_POST['mp_release_rule'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
			$values['marketplace'] = array_merge( Pigee_SP_Settings::defaults()['marketplace'], $mp, array( 'enabled' => self::field( 'mp_enabled' ) ? 'yes' : 'no' ) );
		}
		Pigee_SP_Settings::update( $values );

		// Shipping: one instance in every zone that has none, when asked.
		if ( self::field( 'add_to_zones' ) && class_exists( 'WC_Shipping_Zones' ) ) {
			foreach ( array_merge( array( 0 ), array_keys( WC_Shipping_Zones::get_zones() ) ) as $zone_id ) {
				$zone = WC_Shipping_Zones::get_zone( $zone_id );
				if ( $zone && ! Pigee_SP_Settings::zone_has_method( $zone ) ) {
					$zone->add_shipping_method( 'pigeeshippingpayments' );
				}
			}
		}
		// Payments on or off.
		$gateway            = (array) get_option( 'woocommerce_pigeeshippingpayments_gateway_settings', array() );
		$gateway['enabled'] = self::field( 'pay_enabled' ) ? 'yes' : 'no';
		update_option( 'woocommerce_pigeeshippingpayments_gateway_settings', $gateway );

		if ( 'yes' === $values['marketplace']['enabled'] ) {
			self::save_merchants();
			if ( self::field( 'make_dashboard' ) && ! $values['marketplace']['dashboard_page'] ) {
				$page = wp_insert_post(
					array(
						'post_type'    => 'page',
						'post_status'  => 'publish',
						'post_title'   => __( 'Merchant dashboard', 'pigee-shipping-payments' ),
						'post_content' => '[pigee_merchant_dashboard]',
					)
				);
				if ( $page && ! is_wp_error( $page ) ) {
					$values['marketplace']['dashboard_page'] = (int) $page;
					Pigee_SP_Settings::update( array( 'marketplace' => $values['marketplace'] ) );
				}
			}
		}
		$connection = Pigee_SP_API::connection( true );
		if ( $connection['ok'] && ( 'yes' === $values['marketplace']['enabled'] || 'yes' === ( isset( $mp['enabled'] ) ? $mp['enabled'] : 'no' ) ) ) {
			Pigee_SP_Marketplace::sync();
		}
		if ( '' !== $courier_error ) {
			set_transient( 'pigee_sp_notice_' . get_current_user_id(), array( 'error', $courier_error ), MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( add_query_arg( 'saved', $connection['ok'] ? '1' : '0', self::url() ) );
		exit;
	}

	/**
	 * Merchants: approve, suspend, their own fee, and adding one by email.
	 */
	private static function save_merchants() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in save(); values sanitised below.
		foreach ( isset( $_POST['merchant'] ) ? (array) wp_unslash( $_POST['merchant'] ) : array() as $user_id => $row ) {
			$user_id = absint( $user_id );
			if ( ! $user_id || ! user_can( $user_id, 'pigee_merchant' ) || ! is_array( $row ) ) {
				continue;
			}
			$m                       = Pigee_SP_Marketplace::merchant( $user_id );
			$status                  = isset( $row['status'] ) ? sanitize_key( $row['status'] ) : $m['status'];
			$m['status']             = in_array( $status, array( 'pending', 'approved', 'suspended' ), true ) ? $status : 'pending';
			$m['commission_percent'] = isset( $row['percent'] ) && '' !== trim( (string) $row['percent'] ) ? min( 100, max( 0, (float) wc_format_decimal( sanitize_text_field( (string) $row['percent'] ) ) ) ) : '';
			$m['commission_fixed']   = isset( $row['fixed'] ) && '' !== trim( (string) $row['fixed'] ) ? max( 0, (float) wc_format_decimal( sanitize_text_field( (string) $row['fixed'] ) ) ) : '';
			update_user_meta( $user_id, Pigee_SP_Marketplace::META, $m );
		}
		// phpcs:enable
		$email = sanitize_email( self::field( 'new_merchant_email' ) );
		if ( $email && is_email( $email ) ) {
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				$user->add_role( Pigee_SP_Marketplace::ROLE );
				$user_id = $user->ID;
			} else {
				// A normal WordPress account: WordPress emails them a link to choose their own password.
				$user_id = wp_insert_user(
					array(
						'user_login' => $email,
						'user_email' => $email,
						'user_pass'  => wp_generate_password( 32 ),
						'role'       => Pigee_SP_Marketplace::ROLE,
					)
				);
				if ( ! is_wp_error( $user_id ) ) {
					wp_new_user_notification( $user_id, null, 'user' );
				}
			}
			if ( ! is_wp_error( $user_id ) && $user_id ) {
				update_user_meta( $user_id, Pigee_SP_Marketplace::META, array_merge( Pigee_SP_Marketplace::merchant( $user_id ), array( 'status' => 'approved' ) ) );
			}
		}
	}

	/**
	 * The setup page.
	 */
	public static function page() {
		include PIGEE_SP_PATH . 'includes/view-admin-page.php';
	}
}
