<?php
/**
 * The setup page: connect, where parcels come from, the default box, switching delivery and
 * payments on, and (optional) marketplace mode. Included by Pigee_SP_Admin::page().
 *
 * @package PigeeShippingPayments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$pigee_sp_s       = Pigee_SP_Settings::get();
$pigee_sp_has_key = '' !== (string) $pigee_sp_s['api_key'];
$pigee_sp_conn    = $pigee_sp_has_key ? Pigee_SP_API::connection() : array( 'ok' => false, 'message' => '', 'capabilities' => array() );
$pigee_sp_origin  = Pigee_SP_Settings::origin();
$pigee_sp_mp      = $pigee_sp_s['marketplace'];
$pigee_sp_gateway = (array) get_option( 'woocommerce_pigeeshippingpayments_gateway_settings', array() );
$pigee_sp_zones   = 0;
$pigee_sp_courier = $pigee_sp_has_key && $pigee_sp_conn['ok'] ? Pigee_SP_Courier::settings() : null;
$pigee_sp_about   = isset( $pigee_sp_s['marketplace_about'] ) ? (array) $pigee_sp_s['marketplace_about'] : array();
$pigee_sp_notice  = get_transient( 'pigee_sp_notice_' . get_current_user_id() );
if ( $pigee_sp_notice ) {
	delete_transient( 'pigee_sp_notice_' . get_current_user_id() );
}
foreach ( array_merge( array( 0 ), array_keys( WC_Shipping_Zones::get_zones() ) ) as $pigee_sp_zone_id ) {
	$pigee_sp_zone   = WC_Shipping_Zones::get_zone( $pigee_sp_zone_id );
	$pigee_sp_zones += $pigee_sp_zone && Pigee_SP_Settings::zone_has_method( $pigee_sp_zone ) ? 1 : 0;
}
$pigee_sp_labels = array(
	'line1'    => __( 'Address line 1', 'pigee-shipping-payments' ),
	'line2'    => __( 'Address line 2', 'pigee-shipping-payments' ),
	'city'     => __( 'Town or city', 'pigee-shipping-payments' ),
	'state'    => __( 'State or province code', 'pigee-shipping-payments' ),
	'postcode' => __( 'Postcode', 'pigee-shipping-payments' ),
	'country'  => __( 'Country code (2 letters)', 'pigee-shipping-payments' ),
);
?>
<div class="wrap pigee-sp-wrap">
	<h1><?php esc_html_e( 'Pigee Shipping & Payments', 'pigee-shipping-payments' ); ?></h1>
	<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
		<div class="notice notice-<?php echo $pigee_sp_conn['ok'] ? 'success' : 'warning'; ?>"><p><?php echo esc_html( $pigee_sp_conn['ok'] ? __( 'Saved. The connection to Pigee works.', 'pigee-shipping-payments' ) : __( 'Saved, but Pigee did not accept the API key. Please check it.', 'pigee-shipping-payments' ) ); ?></p></div>
	<?php endif; ?>
	<?php if ( is_array( $pigee_sp_notice ) ) : ?>
		<div class="notice notice-<?php echo 'success' === $pigee_sp_notice[0] ? 'success' : 'error'; ?>"><p><?php echo esc_html( $pigee_sp_notice[1] ); ?></p></div>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="pigee_sp_save">
		<?php wp_nonce_field( 'pigee_sp_save' ); ?>

		<div class="pigee-sp-step">
			<h2><?php esc_html_e( '1. Connect your Pigee account', 'pigee-shipping-payments' ); ?></h2>
			<p><?php echo wp_kses_post( __( 'Sign in at <a href="https://account.pigeepost.com/" target="_blank" rel="noopener noreferrer">account.pigeepost.com</a>, open Connect, then Store, add this shop and copy its API key here.', 'pigee-shipping-payments' ) ); ?></p>
			<p><label for="pigee-sp-key"><?php esc_html_e( 'API key', 'pigee-shipping-payments' ); ?></label><br>
				<input type="password" id="pigee-sp-key" name="api_key" class="regular-text" autocomplete="new-password" value="" placeholder="<?php echo esc_attr( $pigee_sp_has_key ? __( 'Saved. Type a new key to replace it.', 'pigee-shipping-payments' ) : '' ); ?>"></p>
			<?php if ( 'staging' === $pigee_sp_s['mode'] || ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ) : ?>
				<p><label for="pigee-sp-mode"><?php esc_html_e( 'Pigee server', 'pigee-shipping-payments' ); ?></label><br>
					<select id="pigee-sp-mode" name="mode">
						<option value="live" <?php selected( 'live', $pigee_sp_s['mode'] ); ?>><?php esc_html_e( 'Live', 'pigee-shipping-payments' ); ?></option>
						<option value="staging" <?php selected( 'staging', $pigee_sp_s['mode'] ); ?>><?php esc_html_e( 'Test server (no real deliveries or payments)', 'pigee-shipping-payments' ); ?></option>
					</select></p>
			<?php else : ?>
				<input type="hidden" name="mode" value="live">
			<?php endif; ?>
			<p>
				<?php if ( ! $pigee_sp_has_key ) : ?>
					<span class="pigee-sp-bad"><?php esc_html_e( 'Not connected yet.', 'pigee-shipping-payments' ); ?></span>
				<?php elseif ( $pigee_sp_conn['ok'] ) : ?>
					<span class="pigee-sp-ok"><?php esc_html_e( 'Connected.', 'pigee-shipping-payments' ); ?></span>
				<?php else : ?>
					<span class="pigee-sp-bad"><?php esc_html_e( 'Pigee did not accept this key.', 'pigee-shipping-payments' ); ?></span> <?php echo esc_html( $pigee_sp_conn['message'] ); ?>
				<?php endif; ?>
			</p>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save and test the connection', 'pigee-shipping-payments' ); ?></button></p>
		</div>

		<div class="pigee-sp-step">
			<h2><?php esc_html_e( '2. Where your parcels are collected from', 'pigee-shipping-payments' ); ?></h2>
			<?php foreach ( $pigee_sp_labels as $pigee_sp_key => $pigee_sp_label ) : ?>
				<p><label><?php echo esc_html( $pigee_sp_label ); ?><br><input type="text" class="regular-text" name="origin_<?php echo esc_attr( $pigee_sp_key ); ?>" value="<?php echo esc_attr( $pigee_sp_origin[ $pigee_sp_key ] ); ?>"></label></p>
			<?php endforeach; ?>
			<p><label><?php esc_html_e( 'Pickup phone number (a local courier rings it when collecting)', 'pigee-shipping-payments' ); ?><br><input type="tel" class="regular-text" name="pickup_phone" value="<?php echo esc_attr( Pigee_SP_Courier::pickup_phone() ); ?>"></label></p>
		</div>

		<div class="pigee-sp-step">
			<h2><?php esc_html_e( '3. Your usual box', 'pigee-shipping-payments' ); ?></h2>
			<p><?php esc_html_e( 'Used for products that have no weight or size, so shoppers always get a delivery price.', 'pigee-shipping-payments' ); ?></p>
			<p>
				<label><?php esc_html_e( 'Length (cm)', 'pigee-shipping-payments' ); ?> <input type="number" min="1" step="0.1" name="box_length" value="<?php echo esc_attr( $pigee_sp_s['box']['length'] ); ?>" class="small-text"></label>
				<label><?php esc_html_e( 'Width (cm)', 'pigee-shipping-payments' ); ?> <input type="number" min="1" step="0.1" name="box_width" value="<?php echo esc_attr( $pigee_sp_s['box']['width'] ); ?>" class="small-text"></label>
				<label><?php esc_html_e( 'Height (cm)', 'pigee-shipping-payments' ); ?> <input type="number" min="1" step="0.1" name="box_height" value="<?php echo esc_attr( $pigee_sp_s['box']['height'] ); ?>" class="small-text"></label>
				<label><?php esc_html_e( 'Weight (kg)', 'pigee-shipping-payments' ); ?> <input type="number" min="0.05" step="0.01" name="box_weight" value="<?php echo esc_attr( $pigee_sp_s['box']['weight'] ); ?>" class="small-text"></label>
			</p>
		</div>

		<div class="pigee-sp-step">
			<h2><?php esc_html_e( '4. Switch on delivery and payments', 'pigee-shipping-payments' ); ?></h2>
			<p>
				<?php
				/* translators: %d: number of shipping zones */
				echo esc_html( sprintf( _n( 'Pigee delivery is in %d shipping zone.', 'Pigee delivery is in %d shipping zones.', $pigee_sp_zones, 'pigee-shipping-payments' ), $pigee_sp_zones ) );
				?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ); ?>"><?php esc_html_e( 'Shipping zones', 'pigee-shipping-payments' ); ?></a>
			</p>
			<p><label><input type="checkbox" name="add_to_zones" value="1" <?php checked( 0 === $pigee_sp_zones ); ?>> <?php esc_html_e( 'Add Pigee delivery to every shipping zone that does not have it', 'pigee-shipping-payments' ); ?></label></p>
			<p><label><input type="checkbox" name="pay_enabled" value="1" <?php checked( isset( $pigee_sp_gateway['enabled'] ) && 'yes' === $pigee_sp_gateway['enabled'] ); ?>> <?php esc_html_e( 'Take payments with Pigee Pay (for orders that use Pigee delivery)', 'pigee-shipping-payments' ); ?></label></p>
			<?php if ( $pigee_sp_has_key && $pigee_sp_conn['ok'] && empty( $pigee_sp_conn['capabilities']['signed_callbacks'] ) ) : ?>
				<p class="pigee-sp-bad"><?php esc_html_e( 'Pigee Pay is not available for this shop on the Pigee server yet. Delivery prices work.', 'pigee-shipping-payments' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="pigee-sp-step">
			<h2><?php esc_html_e( 'Local couriers', 'pigee-shipping-payments' ); ?></h2>
			<?php if ( ! $pigee_sp_courier ) : ?>
				<p><?php esc_html_e( 'Local courier settings appear here once your Pigee account is connected and Pigee offers local couriers for your shop.', 'pigee-shipping-payments' ); ?></p>
			<?php else : ?>
				<input type="hidden" name="own_courier_form" value="1">
				<p><label><input type="checkbox" name="local_courier_quotes" value="1" <?php checked( ! empty( $pigee_sp_courier['local_courier_quotes'] ) ); ?>> <?php esc_html_e( 'Show local courier prices at checkout (same-day and local delivery by Pigee Courier businesses)', 'pigee-shipping-payments' ); ?></label></p>
				<h3><?php esc_html_e( 'Deliver with my own Pigee Courier', 'pigee-shipping-payments' ); ?></h3>
				<?php if ( ! empty( $pigee_sp_courier['own_courier']['business_name'] ) ) : ?>
					<p class="pigee-sp-ok">
						<?php
						/* translators: %s: courier business name */
						echo esc_html( sprintf( __( 'Linked to: %s', 'pigee-shipping-payments' ), $pigee_sp_courier['own_courier']['business_name'] ) );
						?>
					</p>
					<p><label><input type="checkbox" name="remove_own_courier" value="1"> <?php esc_html_e( 'Unlink this courier', 'pigee-shipping-payments' ); ?></label></p>
				<?php else : ?>
					<p><?php esc_html_e( 'No courier linked yet. Your courier code is on the Store Connect page of your Pigee Courier account.', 'pigee-shipping-payments' ); ?></p>
				<?php endif; ?>
				<p><label><?php esc_html_e( 'Courier code', 'pigee-shipping-payments' ); ?><br><input type="text" name="own_courier_code" value="" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr( ! empty( $pigee_sp_courier['own_courier'] ) ? __( 'Leave empty to keep the linked courier', 'pigee-shipping-payments' ) : 'PCB-' ); ?>"></label></p>
				<p><label><?php esc_html_e( 'When a shopper\'s address can be reached by a local courier', 'pigee-shipping-payments' ); ?><br>
					<select name="own_courier_mode">
						<?php foreach ( Pigee_SP_Courier::modes() as $pigee_sp_mode => $pigee_sp_mode_label ) : ?>
							<option value="<?php echo esc_attr( $pigee_sp_mode ); ?>" <?php selected( $pigee_sp_mode, isset( $pigee_sp_courier['mode'] ) ? $pigee_sp_courier['mode'] : 'network_only' ); ?>><?php echo esc_html( $pigee_sp_mode_label ); ?></option>
						<?php endforeach; ?>
					</select></label></p>
				<p class="description"><?php esc_html_e( 'A courier is only told about a delivery after the shopper has paid.', 'pigee-shipping-payments' ); ?></p>
			<?php endif; ?>
		</div>

		<div class="pigee-sp-step">
			<h2><?php esc_html_e( '5. Marketplace mode (optional)', 'pigee-shipping-payments' ); ?></h2>
			<p><?php esc_html_e( 'For a shop that sells for several merchants. Pigee takes the payment, keeps its payment fee, and pays your fee and each merchant\'s share into their Pigee wallets. Leave this off for a single shop.', 'pigee-shipping-payments' ); ?></p>
			<p><label><input type="checkbox" name="mp_enabled" value="1" <?php checked( 'yes', $pigee_sp_mp['enabled'] ); ?>> <?php esc_html_e( 'This shop is a marketplace', 'pigee-shipping-payments' ); ?></label></p>
			<?php if ( 'yes' === $pigee_sp_mp['enabled'] ) : ?>
				<?php
				$pigee_sp_fee    = isset( $pigee_sp_s['marketplace_fee'] ) ? (array) $pigee_sp_s['marketplace_fee'] : array();
				$pigee_sp_linked = isset( $pigee_sp_s['marketplace_linked'] ) ? (array) $pigee_sp_s['marketplace_linked'] : array();
				?>
				<?php if ( $pigee_sp_fee ) : ?>
					<p>
					<?php
					/* translators: 1: percent, 2: fixed amount, 3: currency code */
					echo esc_html( sprintf( __( 'Pigee\'s payment fee on each order: %1$s%% of the amount paid plus %2$s %3$s.', 'pigee-shipping-payments' ), $pigee_sp_fee['percent'], wc_format_decimal( $pigee_sp_fee['fixed'], 2 ), isset( $pigee_sp_fee['currency'] ) ? $pigee_sp_fee['currency'] : '' ) );
					?>
					</p>
				<?php endif; ?>
				<?php if ( empty( $pigee_sp_s['marketplace_caps']['multi_origin_orders'] ) ) : ?>
					<p><em><?php esc_html_e( 'For now a shopper checks out one merchant\'s items at a time.', 'pigee-shipping-payments' ); ?></em></p>
				<?php endif; ?>
				<p><label><?php esc_html_e( 'Your fee on each merchant\'s items (%)', 'pigee-shipping-payments' ); ?> <input type="number" min="0" max="100" step="0.01" name="mp_commission_percent" value="<?php echo esc_attr( $pigee_sp_mp['commission_percent'] ); ?>" class="small-text"></label>
					<label><?php esc_html_e( 'plus a fixed amount', 'pigee-shipping-payments' ); ?> <input type="number" min="0" step="0.01" name="mp_commission_fixed" value="<?php echo esc_attr( $pigee_sp_mp['commission_fixed'] ); ?>" class="small-text"></label>
					<select name="mp_commission_basis">
						<option value="order" <?php selected( 'order', $pigee_sp_mp['commission_basis'] ); ?>><?php esc_html_e( 'per order', 'pigee-shipping-payments' ); ?></option>
						<option value="item" <?php selected( 'item', $pigee_sp_mp['commission_basis'] ); ?>><?php esc_html_e( 'per item', 'pigee-shipping-payments' ); ?></option>
					</select></p>
				<p><label><?php esc_html_e( 'Who pays Pigee\'s payment fee', 'pigee-shipping-payments' ); ?>
					<select name="mp_fee_payer">
						<option value="merchant" <?php selected( 'merchant', $pigee_sp_mp['fee_payer'] ); ?>><?php esc_html_e( 'The merchant', 'pigee-shipping-payments' ); ?></option>
						<option value="owner" <?php selected( 'owner', $pigee_sp_mp['fee_payer'] ); ?>><?php esc_html_e( 'The marketplace (you)', 'pigee-shipping-payments' ); ?></option>
						<option value="split" <?php selected( 'split', $pigee_sp_mp['fee_payer'] ); ?>><?php esc_html_e( 'Half each', 'pigee-shipping-payments' ); ?></option>
					</select></label></p>
				<p><label><?php esc_html_e( 'Tax on the order goes to', 'pigee-shipping-payments' ); ?>
					<select name="mp_tax_to">
						<option value="owner" <?php selected( 'owner', $pigee_sp_mp['tax_to'] ); ?>><?php esc_html_e( 'The marketplace (you)', 'pigee-shipping-payments' ); ?></option>
						<option value="merchant" <?php selected( 'merchant', $pigee_sp_mp['tax_to'] ); ?>><?php esc_html_e( 'The merchant', 'pigee-shipping-payments' ); ?></option>
					</select></label></p>
				<p><label><?php esc_html_e( 'A merchant\'s share becomes available', 'pigee-shipping-payments' ); ?>
					<select name="mp_release_rule">
						<option value="payment" <?php selected( 'payment', $pigee_sp_mp['release_rule'] ); ?>><?php esc_html_e( 'When the shopper pays', 'pigee-shipping-payments' ); ?></option>
						<option value="delivery" <?php selected( 'delivery', $pigee_sp_mp['release_rule'] ); ?>><?php esc_html_e( 'When the order is delivered', 'pigee-shipping-payments' ); ?></option>
						<option value="days_after_delivery" <?php selected( 'days_after_delivery', $pigee_sp_mp['release_rule'] ); ?>><?php esc_html_e( 'A number of days after delivery', 'pigee-shipping-payments' ); ?></option>
					</select></label>
					<label><?php esc_html_e( 'Days', 'pigee-shipping-payments' ); ?> <input type="number" min="0" max="90" name="mp_release_days" value="<?php echo esc_attr( $pigee_sp_mp['release_days'] ); ?>" class="small-text"></label></p>

				<h3><?php esc_html_e( 'A different fee for a product category', 'pigee-shipping-payments' ); ?></h3>
				<p>
				<?php foreach ( get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 60 ) ) as $pigee_sp_term ) : ?>
					<label style="display:inline-block;margin:0 12px 6px 0"><?php echo esc_html( $pigee_sp_term->name ); ?> <input type="number" min="0" max="100" step="0.01" class="small-text" name="category_rule[<?php echo esc_attr( $pigee_sp_term->term_id ); ?>]" value="<?php echo esc_attr( isset( $pigee_sp_mp['category_rules'][ $pigee_sp_term->term_id ] ) ? $pigee_sp_mp['category_rules'][ $pigee_sp_term->term_id ] : '' ); ?>">%</label>
				<?php endforeach; ?>
				</p>

				<h3><?php esc_html_e( 'Merchants', 'pigee-shipping-payments' ); ?></h3>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Merchant', 'pigee-shipping-payments' ); ?></th><th><?php esc_html_e( 'Status', 'pigee-shipping-payments' ); ?></th><th><?php esc_html_e( 'Own fee % (blank for yours)', 'pigee-shipping-payments' ); ?></th><th><?php esc_html_e( 'Own fixed fee', 'pigee-shipping-payments' ); ?></th><th><?php esc_html_e( 'Pigee wallet', 'pigee-shipping-payments' ); ?></th><th><?php esc_html_e( 'Paid out by', 'pigee-shipping-payments' ); ?></th><th><?php esc_html_e( 'Pays domestic delivery', 'pigee-shipping-payments' ); ?></th></tr></thead>
					<tbody>
					<?php
					foreach ( get_users( array( 'role' => Pigee_SP_Marketplace::ROLE, 'number' => 500 ) ) as $pigee_sp_user ) :
						$pigee_sp_m     = Pigee_SP_Marketplace::merchant( $pigee_sp_user->ID );
						$pigee_sp_state = isset( $pigee_sp_linked[ (string) $pigee_sp_user->ID ] ) ? $pigee_sp_linked[ (string) $pigee_sp_user->ID ] : '';
						?>
						<tr>
							<td><?php echo esc_html( $pigee_sp_user->display_name ); ?><br><small><?php echo esc_html( $pigee_sp_user->user_email ); ?></small></td>
							<td><select name="merchant[<?php echo esc_attr( $pigee_sp_user->ID ); ?>][status]">
								<option value="pending" <?php selected( 'pending', $pigee_sp_m['status'] ); ?>><?php esc_html_e( 'Waiting for approval', 'pigee-shipping-payments' ); ?></option>
								<option value="approved" <?php selected( 'approved', $pigee_sp_m['status'] ); ?>><?php esc_html_e( 'Approved', 'pigee-shipping-payments' ); ?></option>
								<option value="suspended" <?php selected( 'suspended', $pigee_sp_m['status'] ); ?>><?php esc_html_e( 'Suspended', 'pigee-shipping-payments' ); ?></option>
							</select></td>
							<td><input type="number" min="0" max="100" step="0.01" class="small-text" name="merchant[<?php echo esc_attr( $pigee_sp_user->ID ); ?>][percent]" value="<?php echo esc_attr( $pigee_sp_m['commission_percent'] ); ?>"></td>
							<td><input type="number" min="0" step="0.01" class="small-text" name="merchant[<?php echo esc_attr( $pigee_sp_user->ID ); ?>][fixed]" value="<?php echo esc_attr( $pigee_sp_m['commission_fixed'] ); ?>"></td>
							<td>
								<?php
								if ( 'linked' === $pigee_sp_state ) {
									esc_html_e( 'Linked', 'pigee-shipping-payments' );
								} elseif ( 'yes' !== $pigee_sp_m['consent'] ) {
									esc_html_e( 'The merchant has not agreed yet (they do this on their dashboard)', 'pigee-shipping-payments' );
								} else {
									$pigee_sp_inv = isset( $pigee_sp_about[ (string) $pigee_sp_user->ID ] ) ? $pigee_sp_about[ (string) $pigee_sp_user->ID ] : array();
									if ( ! empty( $pigee_sp_inv['invite_count'] ) ) {
										/* translators: 1: how many times the invite was sent, 2: date it was last sent */
										echo esc_html( sprintf( _n( 'Invited %1$d time, last on %2$s. Their share is held until they sign up.', 'Invited %1$d times, last on %2$s. Their share is held until they sign up.', (int) $pigee_sp_inv['invite_count'], 'pigee-shipping-payments' ), (int) $pigee_sp_inv['invite_count'], $pigee_sp_inv['invite_sent_at'] ? date_i18n( get_option( 'date_format' ), strtotime( $pigee_sp_inv['invite_sent_at'] ) ) : '' ) );
									} else {
										esc_html_e( 'No Pigee account with this email yet: their share is held until they sign up at account.pigeepost.com', 'pigee-shipping-payments' );
									}
									echo ' <a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=pigee_sp_invite&merchant=' . $pigee_sp_user->ID ), 'pigee_sp_invite_' . $pigee_sp_user->ID ) ) . '">' . esc_html__( 'Resend invite', 'pigee-shipping-payments' ) . '</a>';
								}
								?>
							</td>
							<td><?php echo esc_html( isset( $pigee_sp_about[ (string) $pigee_sp_user->ID ]['payout_rail'] ) ? Pigee_SP_Courier::rail_label( $pigee_sp_about[ (string) $pigee_sp_user->ID ]['payout_rail'] ) : '' ); ?></td>
							<td><?php echo esc_html( 'yes' === $pigee_sp_m['pays_shipping'] ? __( 'Yes', 'pigee-shipping-payments' ) : __( 'No', 'pigee-shipping-payments' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p><label><?php esc_html_e( 'Add a merchant by email (they get a WordPress account and choose their own password)', 'pigee-shipping-payments' ); ?><br><input type="email" name="new_merchant_email" class="regular-text" value=""></label></p>
				<p>
					<?php if ( $pigee_sp_mp['dashboard_page'] && get_post( $pigee_sp_mp['dashboard_page'] ) ) : ?>
						<a href="<?php echo esc_url( (string) get_permalink( $pigee_sp_mp['dashboard_page'] ) ); ?>"><?php esc_html_e( 'Open the merchant dashboard page', 'pigee-shipping-payments' ); ?></a>
					<?php else : ?>
						<label><input type="checkbox" name="make_dashboard" value="1"> <?php esc_html_e( 'Create the merchant dashboard page', 'pigee-shipping-payments' ); ?></label>
					<?php endif; ?>
					| <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=pigee_sp_statement_csv&from=' . gmdate( 'Y-m-01' ) . '&to=' . gmdate( 'Y-m-d' ) ), 'pigee_sp_statement' ) ); ?>"><?php esc_html_e( 'Download this month\'s statement for all merchants (CSV)', 'pigee-shipping-payments' ); ?></a>
				</p>
				<?php
				$pigee_sp_found = array();
				foreach ( Pigee_SP_Marketplace::adapters() as $pigee_sp_adapter ) {
					$pigee_sp_found[] = $pigee_sp_adapter->label();
				}
				?>
				<p><small><?php echo esc_html( __( 'Merchants come from: ', 'pigee-shipping-payments' ) . implode( ', ', $pigee_sp_found ) ); ?></small></p>
			<?php endif; ?>
		</div>

		<div class="pigee-sp-step">
			<p><label><input type="checkbox" name="debug" value="1" <?php checked( 'yes', $pigee_sp_s['debug'] ); ?>> <?php esc_html_e( 'Write a debug log (WooCommerce > Status > Logs). Names, addresses, emails, phone numbers and keys are never written.', 'pigee-shipping-payments' ); ?></label></p>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'pigee-shipping-payments' ); ?></button></p>
		</div>
	</form>
</div>
