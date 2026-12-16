<?php
/**
 * Which merchant a product belongs to. One small interface, so a multi-vendor plugin's
 * vendors can be used as Pigee merchants. Only the built-in adapter has been tested;
 * the others read the vendor the usual way for that plugin and are marked "not yet supported"
 * in the settings until they have been tried on a real shop.
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adapter contract.
 */
interface Pigee_SP_Vendor_Adapter {

	/**
	 * Is the plugin this adapter reads from active?
	 *
	 * @return bool
	 */
	public function is_active();

	/**
	 * A name for the settings page.
	 *
	 * @return string
	 */
	public function label();

	/**
	 * The WordPress user id of the product's merchant, or 0.
	 *
	 * @param int $product_id Product (the parent, for a variation).
	 * @return int
	 */
	public function merchant_of( $product_id );
}

/**
 * Built in: the merchant chosen on the product, or its author when the author is a merchant.
 */
class Pigee_SP_Vendor_Builtin implements Pigee_SP_Vendor_Adapter {

	/** {@inheritDoc} */
	public function is_active() {
		return true;
	}

	/** {@inheritDoc} */
	public function label() {
		return __( 'Pigee merchants (built in)', 'pigee-shipping-payments' );
	}

	/** {@inheritDoc} */
	public function merchant_of( $product_id ) {
		$chosen = (int) get_post_meta( $product_id, '_pigee_merchant', true );
		$user   = $chosen ? $chosen : (int) get_post_field( 'post_author', $product_id );
		return $user && user_can( $user, 'pigee_merchant' ) ? $user : 0;
	}
}

/**
 * Dokan, WCFM, WC Vendors and MultiVendorX keep the vendor as the product's author.
 * Not yet supported: untested, and their vendors still need a pickup address in Pigee.
 */
class Pigee_SP_Vendor_Author implements Pigee_SP_Vendor_Adapter {

	/**
	 * Plugin name.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * A class or function that exists when the plugin is active.
	 *
	 * @var string
	 */
	private $marker;

	/**
	 * Sets the adapter up.
	 *
	 * @param string $name   Plugin name.
	 * @param string $marker Class or function name.
	 */
	public function __construct( $name, $marker ) {
		$this->name   = $name;
		$this->marker = $marker;
	}

	/** {@inheritDoc} */
	public function is_active() {
		return class_exists( $this->marker ) || function_exists( $this->marker );
	}

	/** {@inheritDoc} */
	public function label() {
		/* translators: %s: name of a multi-vendor plugin */
		return sprintf( __( '%s (found, not yet supported)', 'pigee-shipping-payments' ), $this->name );
	}

	/** {@inheritDoc} */
	public function merchant_of( $product_id ) {
		return (int) get_post_field( 'post_author', $product_id );
	}
}
