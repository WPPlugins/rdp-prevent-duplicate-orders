=== RDP Prevent Duplicate Orders ===
Contributors: rawdogplugins
Tags: woocommerce, duplicate orders, checkout, order protection, order guard
Requires at least: 5.9
Tested up to: 7.2
Stable tag: 1.0.0
Requires PHP: 7.4
WC requires at least: 6.0
WC tested up to: 9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Detects possible duplicate WooCommerce orders from logged-in customers and asks them to confirm before placing another order.

== Description ==

A customer places an order. The payment gateway takes a second to respond. The thank-you page doesn't load fast enough, so the customer hits Back, sees their cart still full, and clicks Place Order again — not realising the first order went through just fine.

Now you have two identical orders, a confused customer, and a refund request on the way.

**RDP Prevent Duplicate Orders fixes this.** When a logged-in customer tries to place an order containing the same products they already ordered within the last 12 minutes (configurable), the plugin pauses checkout and shows them a clear warning — including the original order number, the items, the total, and how long ago it was placed.

If they genuinely need a second order — a gift, a top-up, a replacement — they can confirm and resubmit using the Classic Checkout checkbox or the Checkout Block confirmation link. No orders are ever hard-blocked.

= Key Features =

* **Automatic duplicate detection** — compares the current cart against recent orders by product and variation using a configurable overlap threshold
* **Configurable time window** — 5 to 60 minutes; defaults to 12 minutes
* **Informative customer warning** — shows order number (linked to their account), items, total, and a relative timestamp
* **Confirmation bypass** — customers can confirm a genuine second order from Classic Checkout or the Checkout Block
* **Logged-in customers only** — applies to registered accounts only
* **HPOS compatible** — fully supports WooCommerce High-Performance Order Storage (Custom Order Tables)
* **Self-contained plugin** — no database tables, no external dependencies

= How It Works =

1. Customer adds products to their cart and proceeds to checkout as normal
2. When they click Place Order, the plugin checks their recent orders (pending, on-hold, processing, completed) within the configured time window
3. If a matching order is found, checkout is paused and a notice appears with the original order details and a confirmation prompt
4. The customer reviews the warning and either stops (the right outcome for a genuine duplicate) or confirms and places the new order
5. If no duplicate is found, checkout proceeds with zero interference

== Compatibility ==

Tested with WordPress 7.2 on staging. The Classic Checkout and Checkout Block hooks have also been reviewed against WooCommerce 11.3.1. Test checkout with your store’s payment gateways before enabling the plugin on a live store.

== Installation ==

= Via the WordPress Admin (recommended) =

1. Download `rdp-prevent-duplicate-orders.zip`
2. In your WordPress admin, go to **Plugins > Add New Plugin**
3. Click **Upload Plugin**
4. Choose the zip file and click **Install Now**
5. Click **Activate Plugin**

= Manual Installation (FTP / cPanel) =

1. Upload the `rdp-prevent-duplicate-orders` folder to `/wp-content/plugins/` on your server
2. In your WordPress admin, go to **Plugins > Installed Plugins**
3. Find **RDP Prevent Duplicate Orders** and click **Activate**

= After Activation =

No configuration is required to start protecting your checkout. The default detection window is 12 minutes. To adjust it, go to **WooCommerce > Settings > Advanced > RDP Prevent Duplicate Orders**.

== Frequently Asked Questions ==

= Does this work for guest checkouts? =

No — the plugin applies to logged-in customers only. Guest orders are not tied to an account, so there is no reliable way to match a repeat checkout attempt to a previous order. If your store requires account registration before purchase, this covers all of your customers.

= What if a customer intentionally wants to place the same order twice? =

Customers can confirm using the checkbox in Classic Checkout or the link in the Checkout Block warning, then submit the order again.

= What exactly counts as a duplicate? =

An order is flagged when at least the configured percentage of distinct products and variations in both baskets match. The threshold defaults to 80% and can be set from 50% to 100%. Quantities are ignored.

= Which order statuses are checked? =

Pending, on-hold, processing, and completed. Cancelled and failed orders are deliberately excluded — if a previous payment failed, the customer should be able to retry without being warned.

= Will this slow down my checkout? =

At checkout, the plugin takes a per-customer database lock and looks up recent orders. If a submission is already processing for that account, a second simultaneous submission receives a message to check their orders before retrying.

= Where are the settings? =

**WooCommerce > Settings > Advanced > RDP Prevent Duplicate Orders**. There is also a **Settings** link on the Plugins page next to the plugin.

== Screenshots ==

1. Configure the detection window and product overlap threshold in WooCommerce settings.
2. Checkout Block warning showing the matching recent order, its items and total, and the link to confirm an intentional additional order.

== Changelog ==

= 1.0.0 =
* Initial release of RDP Prevent Duplicate Orders.
* Configurable detection window and product overlap threshold for recent orders, including completed orders.
* Duplicate order details and explicit confirmation in Classic Checkout and Checkout Blocks.
* Protection against overlapping checkout submissions from the same customer account.
* Resend the original order details email from Classic Checkout.
* Support for WooCommerce High-Performance Order Storage.

== Upgrade Notice ==

= 1.0.0 =
If you use WooCommerce Duplicate Order Guard or RDP Duplicate Order Guard, deactivate it before activating RDP Prevent Duplicate Orders. Your saved settings carry over.
