<?php
/**
 * The merchant dashboard: orders with what the merchant receives, products, a statement,
 * and the merchant's own delivery settings. Included by Pigee_SP_Marketplace::dashboard().
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$pigee_sp_user     = get_current_user_id();
$pigee_sp_merchant = Pigee_SP_Marketplace::merchant( $pigee_sp_user );
$pigee_sp_pickup   = Pigee_SP_Marketplace::origin_of( (string) $pigee_sp_user );
$pigee_sp_orders   = wc_get_orders(
	array(
		'limit'      => 30,
		'orderby'    => 'date',
		'order'      => 'DESC',
		'meta_key'   => '_pigee_merchant', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one merchant's own orders, 30 at most.
		'meta_value' => (string) $pigee_sp_user, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	)
);
$pigee_sp_query    = array(
	'post_type'   => 'product',
	'post_status' => array( 'publish', 'draft', 'pending' ),
	'numberposts' => 50,
	'fields'      => 'ids',
);
// Products the marketplace linked to this merchant, and products the merchant wrote.
$pigee_sp_ids      = array_unique(
	array_merge(
		get_posts( $pigee_sp_query + array( 'meta_key' => '_pigee_merchant', 'meta_value' => (string) $pigee_sp_user ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- 50 at most.
		get_posts( $pigee_sp_query + array( 'author' => $pigee_sp_user ) )
	)
);
$pigee_sp_products = array_filter( array_map( 'wc_get_product', $pigee_sp_ids ) );
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only date filter.
$pigee_sp_from = isset( $_GET['pigee_from'] ) ? sanitize_text_field( wp_unslash( $_GET['pigee_from'] ) ) : gmdate( 'Y-m-01' );
$pigee_sp_to   = isset( $_GET['pigee_to'] ) ? sanitize_text_field( wp_unslash( $_GET['pigee_to'] ) ) : gmdate( 'Y-m-d' );
// phpcs:enable
$pigee_sp_csv = wp_nonce_url( admin_url( 'admin-post.php?action=pigee_sp_statement_csv&from=' . rawurlencode( $pigee_sp_from ) . '&to=' . rawurlencode( $pigee_sp_to ) ), 'pigee_sp_statement' );
?>
<div class="pigee-sp-dashboard">
	<?php if ( 'approved' !== $pigee_sp_merchant['status'] ) : ?>
		<p><strong><?php esc_html_e( 'Your merchant account is waiting for the marketplace to approve it.', 'pigee-shipping-payments' ); ?></strong></p>
	<?php endif; ?>

	<h3><?php esc_html_e( 'Your orders', 'pigee-shipping-payments' ); ?></h3>
	<?php if ( ! $pigee_sp_orders ) : ?>
		<p><?php esc_html_e( 'No orders yet.', 'pigee-shipping-payments' ); ?></p>
	<?php else : ?>
		<div style="overflow-x:auto"><table class="pigee-sp-money shop_table">
			<thead><tr>
				<th><?php esc_html_e( 'Order', 'pigee-shipping-payments' ); ?></th>
				<th><?php esc_html_e( 'Items', 'pigee-shipping-payments' ); ?></th>
				<th><?php esc_html_e( 'Delivery paid by shopper', 'pigee-shipping-payments' ); ?></th>
				<th><?php esc_html_e( 'Delivery cost', 'pigee-shipping-payments' ); ?></th>
				<th><?php esc_html_e( 'Delivery paid by you', 'pigee-shipping-payments' ); ?></th>
				<th><?php esc_html_e( 'Marketplace fee', 'pigee-shipping-payments' ); ?></th>
				<th><?php esc_html_e( 'Pigee payment fee', 'pigee-shipping-payments' ); ?></th>
				<th><?php esc_html_e( 'You receive', 'pigee-shipping-payments' ); ?></th>
				<th><?php esc_html_e( 'When', 'pigee-shipping-payments' ); ?></th>
			</tr></thead>
			<tbody>
			<?php
			foreach ( $pigee_sp_orders as $pigee_sp_order ) :
				$pigee_sp_rows = Pigee_SP_Marketplace::rows( $pigee_sp_order, (string) $pigee_sp_user );
				$pigee_sp_row  = $pigee_sp_rows ? $pigee_sp_rows[0] : array( 'status' => 'estimated' );
				$pigee_sp_args = array( 'currency' => $pigee_sp_order->get_currency() );
				$pigee_sp_paid = max( 0, (float) ( isset( $pigee_sp_row['shipping_cost'] ) ? $pigee_sp_row['shipping_cost'] : 0 ) - (float) ( isset( $pigee_sp_row['shipping_charged'] ) ? $pigee_sp_row['shipping_charged'] : 0 ) );
				?>
				<tr>
					<td>#<?php echo esc_html( $pigee_sp_order->get_order_number() ); ?><br><small><?php echo esc_html( wc_format_datetime( $pigee_sp_order->get_date_created() ) ); ?></small></td>
					<?php foreach ( array( 'items', 'shipping_charged', 'shipping_cost' ) as $pigee_sp_key ) : ?>
						<td><?php echo wp_kses_post( wc_price( isset( $pigee_sp_row[ $pigee_sp_key ] ) ? (float) $pigee_sp_row[ $pigee_sp_key ] : 0, $pigee_sp_args ) ); ?></td>
					<?php endforeach; ?>
					<td><?php echo wp_kses_post( wc_price( $pigee_sp_paid, $pigee_sp_args ) ); ?></td>
					<?php foreach ( array( 'marketplace_fee', 'payment_fee', 'net' ) as $pigee_sp_key ) : ?>
						<td><?php echo wp_kses_post( wc_price( isset( $pigee_sp_row[ $pigee_sp_key ] ) ? (float) $pigee_sp_row[ $pigee_sp_key ] : 0, $pigee_sp_args ) ); ?></td>
					<?php endforeach; ?>
					<td><?php echo esc_html( Pigee_SP_Marketplace::state_label( $pigee_sp_row ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table></div>
	<?php endif; ?>

	<h3><?php esc_html_e( 'Statement', 'pigee-shipping-payments' ); ?></h3>
	<form method="get">
		<label><?php esc_html_e( 'From', 'pigee-shipping-payments' ); ?> <input type="date" name="pigee_from" value="<?php echo esc_attr( $pigee_sp_from ); ?>"></label>
		<label><?php esc_html_e( 'To', 'pigee-shipping-payments' ); ?> <input type="date" name="pigee_to" value="<?php echo esc_attr( $pigee_sp_to ); ?>"></label>
		<button type="submit" class="button"><?php esc_html_e( 'Show', 'pigee-shipping-payments' ); ?></button>
		<a class="button" href="<?php echo esc_url( $pigee_sp_csv ); ?>"><?php esc_html_e( 'Download as CSV', 'pigee-shipping-payments' ); ?></a>
	</form>
	<?php
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
	if ( isset( $_GET['pigee_from'] ) ) {
		$pigee_sp_statement = Pigee_SP_Marketplace::statement( (string) $pigee_sp_user, $pigee_sp_from, $pigee_sp_to );
		if ( $pigee_sp_statement['rows'] ) {
			echo '<div style="overflow-x:auto">' . wp_kses_post( Pigee_SP_Marketplace::table( $pigee_sp_statement['rows'], get_woocommerce_currency() ) ) . '</div>';
		} else {
			echo '<p>' . esc_html__( 'Nothing was paid in this period.', 'pigee-shipping-payments' ) . '</p>';
		}
	}
	?>

	<h3><?php esc_html_e( 'Your products', 'pigee-shipping-payments' ); ?></h3>
	<?php if ( ! $pigee_sp_products ) : ?>
		<p><?php esc_html_e( 'No products are linked to you yet. The marketplace links products to merchants.', 'pigee-shipping-payments' ); ?></p>
	<?php else : ?>
		<ul>
		<?php foreach ( $pigee_sp_products as $pigee_sp_product ) : ?>
			<li>
				<a href="<?php echo esc_url( $pigee_sp_product->get_permalink() ); ?>"><?php echo esc_html( $pigee_sp_product->get_name() ); ?></a>
				<?php echo wp_kses_post( $pigee_sp_product->get_price_html() ); ?>
				<?php if ( $pigee_sp_product->needs_shipping() && ( ! $pigee_sp_product->has_weight() || ! $pigee_sp_product->has_dimensions() ) ) : ?>
					<em><?php esc_html_e( '(no weight or size: the default box is used for delivery prices)', 'pigee-shipping-payments' ); ?></em>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<h3><?php esc_html_e( 'Your delivery settings', 'pigee-shipping-payments' ); ?></h3>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pigee-sp-merchant-form">
		<input type="hidden" name="action" value="pigee_sp_merchant_save">
		<?php wp_nonce_field( 'pigee_sp_merchant' ); ?>
		<p><strong><?php esc_html_e( 'Pickup address (where couriers collect your parcels)', 'pigee-shipping-payments' ); ?></strong></p>
		<?php
		$pigee_sp_fields = array(
			'line1'    => __( 'Address line 1', 'pigee-shipping-payments' ),
			'line2'    => __( 'Address line 2', 'pigee-shipping-payments' ),
			'city'     => __( 'Town or city', 'pigee-shipping-payments' ),
			'state'    => __( 'State or province code', 'pigee-shipping-payments' ),
			'postcode' => __( 'Postcode', 'pigee-shipping-payments' ),
			'country'  => __( 'Country code (2 letters, for example ZA)', 'pigee-shipping-payments' ),
		);
		foreach ( $pigee_sp_fields as $pigee_sp_key => $pigee_sp_label ) :
			?>
			<p><label><?php echo esc_html( $pigee_sp_label ); ?><br><input type="text" name="pickup_<?php echo esc_attr( $pigee_sp_key ); ?>" value="<?php echo esc_attr( isset( $pigee_sp_pickup[ $pigee_sp_key ] ) ? $pigee_sp_pickup[ $pigee_sp_key ] : '' ); ?>"></label></p>
		<?php endforeach; ?>
		<p><label><?php esc_html_e( 'Pickup phone number (a local courier rings it when collecting)', 'pigee-shipping-payments' ); ?><br><input type="tel" name="pickup_phone" value="<?php echo esc_attr( $pigee_sp_merchant['phone'] ); ?>"></label></p>

		<p><label><input type="checkbox" name="consent" value="1" <?php checked( 'yes', $pigee_sp_merchant['consent'] ); ?> <?php disabled( 'yes', $pigee_sp_merchant['consent'] ); ?>>
			<?php esc_html_e( 'I agree that my name and email address are shared with Pigee, so Pigee can pay my share of each sale into my Pigee wallet. If I have no Pigee account yet, I will create one with this email address.', 'pigee-shipping-payments' ); ?></label></p>

		<p><strong><?php esc_html_e( 'Free delivery in your own country', 'pigee-shipping-payments' ); ?></strong><br>
			<?php esc_html_e( 'If you switch this on, shoppers in your country pay nothing for delivery and the delivery price is taken out of your share of each sale. Every order shows you the exact amount.', 'pigee-shipping-payments' ); ?></p>
		<p><button type="button" class="button" id="pigee-sp-preview" data-nonce="<?php echo esc_attr( wp_create_nonce( 'pigee_sp_merchant' ) ); ?>" data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"><?php esc_html_e( 'Show me typical delivery prices from my pickup address', 'pigee-shipping-payments' ); ?></button>
			<span id="pigee-sp-preview-result" role="status"><?php echo esc_html( $pigee_sp_merchant['preview'] ); ?></span></p>
		<p><label><input type="checkbox" name="pays_shipping" value="1" <?php checked( 'yes', $pigee_sp_merchant['pays_shipping'] ); ?>> <?php esc_html_e( 'I pay domestic delivery for my shoppers', 'pigee-shipping-payments' ); ?></label></p>
		<p><label><input type="checkbox" name="accept_cost" value="1" <?php checked( $pigee_sp_merchant['shipping_accepted'] > 0 ); ?>> <?php esc_html_e( 'I have seen the typical prices above and accept that the real delivery price of each order is taken out of my share.', 'pigee-shipping-payments' ); ?></label></p>
		<p><label><?php esc_html_e( 'The most I will pay per order (0 for no limit; above it the shopper pays the difference)', 'pigee-shipping-payments' ); ?><br><input type="number" min="0" step="0.01" name="shipping_cap" value="<?php echo esc_attr( $pigee_sp_merchant['shipping_cap'] ); ?>"></label></p>
		<p><label><?php esc_html_e( 'Only for baskets of at least (0 for any basket)', 'pigee-shipping-payments' ); ?><br><input type="number" min="0" step="0.01" name="shipping_min" value="<?php echo esc_attr( $pigee_sp_merchant['shipping_min'] ); ?>"></label></p>
		<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'pigee-shipping-payments' ); ?></button></p>
	</form>
</div>
<?php
wp_enqueue_script( 'pigee-sp-merchant', PIGEE_SP_URL . 'assets/js/merchant.js', array(), PIGEE_SP_VERSION, true );
