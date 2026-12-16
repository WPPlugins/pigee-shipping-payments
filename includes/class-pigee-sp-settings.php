<?php
/**
 * Settings: one option, with the 1.x settings carried over on upgrade.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the plugin's settings.
 */
class Pigee_SP_Settings {

	const OPTION = 'pigee_sp_settings';

	/**
	 * Defaults. New installs are live.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'api_key'        => '',
			'mode'           => 'live',
			'signing_secret' => '',
			'debug'          => 'no',
			'origin'         => array(),
			'box'            => array(
				'length' => 30,
				'width'  => 20,
				'height' => 15,
				'weight' => 1,
			),
			'quote_salt'     => '',
			'pickup_phone'   => '',
			'marketplace'    => array(
				'enabled'            => 'no',
				'release_rule'       => 'delivery',
				'release_days'       => 0,
				'fee_payer'          => 'merchant',
				'tax_to'             => 'owner',
				'commission_percent' => 0,
				'commission_fixed'   => 0,
				'commission_basis'   => 'order',
				'category_rules'     => array(),
				'dashboard_page'     => 0,
			),
		);
	}

	/**
	 * All settings, or one of them ("marketplace.enabled").
	 *
	 * @param string|null $key      Dot path.
	 * @param mixed       $fallback Returned when the key is not set.
	 * @return mixed
	 */
	public static function get( $key = null, $fallback = null ) {
		$all = array_replace_recursive( self::defaults(), (array) get_option( self::OPTION, array() ) );
		if ( null === $key ) {
			return $all;
		}
		foreach ( explode( '.', $key ) as $part ) {
			if ( ! is_array( $all ) || ! array_key_exists( $part, $all ) ) {
				return $fallback;
			}
			$all = $all[ $part ];
		}
		return $all;
	}

	/**
	 * Saves the given keys over what is stored.
	 *
	 * @param array $values Top-level keys to replace.
	 */
	public static function update( array $values ) {
		$stored = (array) get_option( self::OPTION, array() );
		update_option( self::OPTION, array_merge( $stored, $values ), false );
	}

	/**
	 * Is marketplace mode on?
	 *
	 * @return bool
	 */
	public static function marketplace_on() {
		return 'yes' === self::get( 'marketplace.enabled' );
	}

	/**
	 * Where parcels are collected from when a product has no merchant: the saved origin,
	 * or the WooCommerce store address.
	 *
	 * @return array line1, line2, city, state, postcode, country (ISO code).
	 */
	public static function origin() {
		$origin = array_filter( (array) self::get( 'origin', array() ) );
		if ( ! empty( $origin['country'] ) && ! empty( $origin['city'] ) ) {
			return $origin + array(
				'line1'    => '',
				'line2'    => '',
				'state'    => '',
				'postcode' => '',
			);
		}
		$base = wc_get_base_location();
		return array(
			'line1'    => (string) get_option( 'woocommerce_store_address', '' ),
			'line2'    => (string) get_option( 'woocommerce_store_address_2', '' ),
			'city'     => (string) get_option( 'woocommerce_store_city', '' ),
			'state'    => isset( $base['state'] ) ? (string) $base['state'] : '',
			'postcode' => (string) get_option( 'woocommerce_store_postcode', '' ),
			'country'  => isset( $base['country'] ) ? (string) $base['country'] : '',
		);
	}

	/**
	 * Carries 1.x settings over once, and records the version.
	 * A shop that was on the staging server stays on it; a new install is live.
	 */
	public static function maybe_upgrade() {
		$from = (string) get_option( 'pigee_sp_version', '' );
		if ( PIGEE_SP_VERSION === $from ) {
			return;
		}
		$old = get_option( 'woocommerce_pigeeshippingpayments_settings', null );
		if ( '' === $from && is_array( $old ) && false === get_option( self::OPTION, false ) ) {
			self::update(
				array(
					'api_key' => isset( $old['api_key'] ) ? sanitize_text_field( $old['api_key'] ) : '',
					'mode'    => ( isset( $old['api_mode'] ) && 'live' === $old['api_mode'] ) ? 'live' : 'staging',
				)
			);
			// 1.x was one shop-wide method. Zones need an instance, so every zone gets one.
			if ( isset( $old['enabled'] ) && 'yes' === $old['enabled'] && class_exists( 'WC_Shipping_Zones' ) ) {
				$zone_ids = array_merge( array( 0 ), array_keys( WC_Shipping_Zones::get_zones() ) );
				foreach ( $zone_ids as $zone_id ) {
					$zone = WC_Shipping_Zones::get_zone( $zone_id );
					if ( $zone && ! self::zone_has_method( $zone ) ) {
						$zone->add_shipping_method( 'pigeeshippingpayments' );
					}
				}
			}
		}
		update_option( 'pigee_sp_version', PIGEE_SP_VERSION, false );
		delete_transient( 'pigee_sp_connection' );
	}

	/**
	 * Does the zone already have a Pigee method?
	 *
	 * @param WC_Shipping_Zone $zone Zone.
	 * @return bool
	 */
	public static function zone_has_method( $zone ) {
		foreach ( $zone->get_shipping_methods() as $method ) {
			if ( 'pigeeshippingpayments' === $method->id ) {
				return true;
			}
		}
		return false;
	}
}
