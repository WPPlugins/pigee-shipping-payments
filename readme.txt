=== Pigee Shipping & Payments ===
Contributors: pigee
Tags: shipping, payments, delivery, marketplace, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Live delivery prices, payments and an optional marketplace mode for WooCommerce, through your Pigee account.

== Description ==

Pigee Shipping & Payments connects your WooCommerce shop to your Pigee account.

* **Live delivery prices at checkout** from the Pigee network, in your shipping zones, for the classic checkout and the Checkout block.
* **Pigee Pay**: the shopper pays the order total through Pigee. The ways to pay are shown by name: M-Pesa in Kenya and mobile money in Tanzania (M-Pesa, Airtel Money, HaloPesa, Mixx by Yas) where Pigee offers them for your shop, then card. With M-Pesa or mobile money the shopper enters their number, gets a request on their phone and enters their PIN there. With card they pay on a secure Pigee payment page and come back to your shop.
* **Local couriers and your own Pigee Courier**: show same-day and local prices from Pigee Courier businesses. If you run a Pigee Courier business, link it with your courier code and choose: your own courier where it covers the address and the Pigee network elsewhere, your own courier first, or the Pigee network only. A courier is only told about a delivery after the shopper has paid.
* **Labels and refunds from the order screen**: download the label for an order, and refund through WooCommerce. A card payment goes back to the card. A mobile money payment is sent back by Pigee support, and the order note says so.
* **Tracking**: the courier, tracking number and tracking link appear on the order in your admin, in order emails and in the shopper's account.
* **A price for every basket**: products with no weight or size are priced with your usual box, and you are told which products they are.
* **Delivery insurance** (where Pigee offers it for your shop): the shopper chooses a level and accepts the insurer's terms. Prices always come from Pigee, never from the browser.
* **Marketplace mode** (optional, off by default): sell for several merchants. See below.

You need a Pigee account (https://account.pigeepost.com/) and WooCommerce 9.0 or later.

= Marketplace mode =

For a shop that sells other people's products, without a separate multi-vendor plugin.

* Add merchants by email and approve them. Link each product to its merchant.
* Each merchant has a pickup address, used as the origin for delivery prices of their items.
* You set your fee: a percentage and/or a fixed amount per order or per item, with a different rate for a merchant or a product category. You choose who pays Pigee's payment fee: the merchant, you, or half each.
* Pigee takes the payment, keeps its payment fee, and pays your fee and each merchant's share into your Pigee wallets. You choose when a merchant's share becomes available: on payment, on delivery, or a number of days after delivery.
* Every order shows who gets what: items, delivery charged to the shopper, delivery cost, insurance, tax, your fee, Pigee's payment fee and what each party receives. Figures come from Pigee and say "estimated" until the order is paid.
* A merchant can offer free delivery in their own country. Before they can switch it on they are shown typical delivery prices from their pickup address and must accept that the real price of each order comes out of their share. They can set a limit per order and a minimum basket.
* A merchant dashboard page (shortcode `[pigee_merchant_dashboard]` or the "Pigee merchant dashboard" block) shows a merchant their orders, products, statement and delivery settings. Statements can be downloaded as CSV.

Limits in this version:

* A basket with items from several merchants is paid once. Each merchant's items are one Pigee order and one parcel, collected from that merchant's address. Several parcels for one merchant in one order are not available yet.
* A single shop's order is also one parcel.
* M-Pesa and mobile money are offered only in the countries and currencies where Pigee can collect them. Everywhere else the shopper pays by card.
* Monthly or listing fees for merchants are not part of this plugin.
* A refund made in WooCommerce reduces each party's share at Pigee. Card payments are refunded to the card automatically. Mobile money payments are sent back by Pigee support. For a basket from several merchants, refund by product line so that Pigee knows which merchant the refund belongs to.
* Dokan, WCFM Marketplace, WC Vendors and MultiVendorX are detected but not yet supported.

== External services ==

This plugin connects to the Pigee API at https://api.pigeepost.com (and https://stagingapi.pigeepost.com for shops set to the test server). Without it the plugin cannot show delivery prices or take payments. Pigee Inc. provides the service.

What is sent, and when:

* **When you save your API key, and at most every ten minutes after that**: your API key and the plugin version, to check the connection.
* **When a shopper has entered a delivery address at the basket or checkout**: your shop's address, the pickup address (yours or the merchant's), the delivery town, postcode, state and country, the weight and size of the parcel, and the names, quantities and prices of the items. No shopper name, email or phone number is sent at this step.
* **When an order uses Pigee delivery or Pigee Pay**: the order number, total, currency, items, the delivery option chosen, the insurance chosen, and the delivery name, address, email and phone number needed to deliver the parcel.
* **When the checkout shows the ways to pay**: the shopper's country and the order currency, to ask Pigee which ways of paying it offers there.
* **When a shopper pays by M-Pesa or mobile money**: the order number and the mobile money number they typed, so the payment request reaches their phone; then the order number every few seconds while the page waits for the payment.
* **When a shopper chooses a local courier**: the order number, the chosen price, and the pickup and delivery names, phone numbers and addresses the courier needs.
* **When you open the setup page or save your courier choice**: your courier code and choice, and for a merchant whose invite you resend, their id in your shop.
* **When you download a label**: the order number.
* **When a shopper returns from paying, and a few times afterwards**: the order number, to ask Pigee whether it has been paid.
* **When an order is cancelled or refunded**: the order number and the amount.
* **When a shopper accepts the insurance terms**: the reference of the insurance quote.
* **When a product is saved**: the product's id, so a shop that shares its products with Pigee stays up to date.
* **In marketplace mode, when you save the settings or a merchant saves theirs**: your fee rules, and each merchant's name, pickup country and town. A merchant's email address is only sent after that merchant has agreed to it on their dashboard.

When a shopper pays by card with Pigee Pay they leave your shop for a payment page run by Pigee and its payment processors, and return afterwards. M-Pesa and mobile money payments are collected for Pigee by its mobile money payment processor.

Terms of service: https://pigeepost.com/terms-conditions
Privacy policy: https://pigeepost.com/privacy-policy

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Open WooCommerce > Pigee. The setup page takes you through five steps.
3. Sign in at https://account.pigeepost.com/, open Connect > Store, add your shop and copy its API key into step 1.
4. Check the address your parcels are collected from and your usual box.
5. Add Pigee delivery to your shipping zones and, if you want, switch on Pigee Pay.
6. Optional: switch on marketplace mode and add your merchants.

== Frequently Asked Questions ==

= Do I need a Pigee account? =

Yes. It is free to create at https://account.pigeepost.com/.

= Does it work with the Checkout block and with High-Performance Order Storage? =

Yes, both.

= What happens when no courier can price an address? =

The shopper is told in plain words, and Pigee asks its delivery partners for a price for you.

= A product has no weight or size. What is charged? =

The delivery price of your usual box (step 3 of the setup page). WooCommerce > Pigee lists the products concerned.

= Can I use Pigee Pay without Pigee delivery? =

No. Pigee Pay is offered when the order uses a Pigee delivery option.

= I am updating from version 1.0. What changes? =

Your API key and settings are kept. Pigee delivery is added to your shipping zones so shoppers keep seeing prices. If your shop was set to the test server it stays there until you change it.

= Where do merchants get paid? =

Into their Pigee wallet, from which they ask for a payout. The setup page shows how each merchant is paid out. A merchant with no Pigee account yet is invited by email, and their share is held until they create an account with the same email address. You can send the invite again from the merchants list.

== Screenshots ==

1. The setup page: connect, pickup address and phone, usual box, delivery and payments, local couriers and your own Pigee Courier.
2. Marketplace settings and merchants, with each merchant's invite and how they are paid out.
3. Pigee Pay at the classic checkout: M-Pesa by name above card, with the mobile money number.
4. A local courier price in the list of delivery options, with the business name and when it arrives.
5. The order screen: tracking, the Download label button and refund notes.
6. The Checkout block with delivery prices and the ways to pay.
7. The merchant dashboard.

== Changelog ==

= 2.0.1 =
* Fix: Pigee Pay now stays listed at checkout before a delivery option is chosen, with a line saying what to do next, in place of "There are no payment methods available". An order still needs a Pigee delivery option to be paid.
* Fix: when delivery cannot be priced for an address, the shopper sees a clear Pigee message in the classic and block checkout.

= 2.0.0 =
* New: marketplace mode (merchants, fees, free domestic delivery paid by the merchant, who gets what on every order, statements).
* New: in marketplace mode a shopper can buy from several merchants and pay once. Each merchant's parcel is collected from their own address, and nothing is booked until the payment is confirmed.
* New: M-Pesa and mobile money shown by name above card at checkout, where Pigee offers them.
* New: local courier prices, and delivery with your own Pigee Courier business.
* New: download labels and refund through Pigee from the order screen. Merchant invites can be sent again.
* New: setup page with a connection test. New installs use the live server.
* New: shipping zones and instances, High-Performance Order Storage, and delivery insurance as part of the Checkout block.
* New: tracking number, courier and tracking link on the order, in emails and in the shopper's account.
* New: products with no weight or size are priced with your usual box instead of getting no price.
* Security: an order is only marked paid after Pigee confirms it to the shop directly. The payment callback is signed and cannot be replayed.
* Security: insurance prices always come from Pigee. The route that accepted a price from the browser is removed.
* Fixed: the shopper pays the WooCommerce order total, including tax, coupons and fees.
* Fixed: an unpaid order returns to its payment page instead of the "order received" page.
* Fixed: a wrong API key is no longer treated as valid.
* Changed: the debug log is off by default and never holds names, addresses, emails, phone numbers or keys.
* Removed: unused code and a 1.25 MB image.

= 1.0.4 =
* Clearer message when no courier can price an address.

= 1.0.2 =
* First release on WordPress.org.

== Upgrade Notice ==

= 2.0.1 =
Pigee Pay no longer disappears from the checkout before a delivery option is chosen.

= 2.0.0 =
Security fixes for payments and insurance, shipping zones, order storage (HPOS) support and an optional marketplace mode. Your settings are kept.
