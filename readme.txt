=== AquiEnvia ===
Contributors: aquimejor
Tags: shipping, shipping labels, pickup points, correos, gls
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Ship WooCommerce orders with AquiEnvia: compare carriers, create labels from the order, bulk and automatic shipments, and pickup points at checkout.

== Description ==

AquiEnvia (aquienvia.com) is a parcel shipping service. This plugin connects your WooCommerce store to your AquiEnvia account so you can create shipments and print labels without leaving the order screen.

**In every order**

* See every shipping option AquiEnvia offers for that parcel: carrier and service, collection (at your address or drop-off), delivery (home or pickup point), transit time, collection and delivery dates, and price with and without VAT.
* Create the shipment, download the label (and the QR code or invoice when there is one), follow the tracking and cancel it if needed. Cancelled shipments are refunded to your AquiEnvia balance.

**Rules, automatic and bulk shipments**

* Rules by WooCommerce shipping zone and weight: cheapest option, fastest option, a specific service or choose by hand.
* Automatic shipment when an order reaches the status you choose.
* Bulk shipments from WooCommerce > AquiEnvia, with all the labels in a single PDF (A4 or 10x15).

**Pickup points at checkout**

* Three shipping methods for your zones: Correos (post office or CityPaq locker), GLS ParcelShop and UPS Access Point.
* The price is AquiEnvia's price for the cart. The buyer chooses the point from a list and, optionally, a map.
* Works with the classic checkout and with the Cart and Checkout blocks. Compatible with HPOS (High-Performance Order Storage).

**Tracking**

* Shipment status is checked every 15 minutes with Action Scheduler, and the customer sees the pickup point and the tracking link in their account and in the order emails.
* Optionally, AquiEnvia can notify your store instantly through a signed webhook.

**What you need**

* An AquiEnvia account and an API token from My account > API on aquienvia.com.
* Shipments are paid from the prepaid balance of your AquiEnvia account. The plugin itself is free and has no locked features.
* With a test token (it starts with `ae_test_`) you can try everything: no real labels are created and nothing is charged.

**Optional footer credit**

* The plugin can show a small "Orders shipped by aquienvia.com" line, with a link to AquiEnvia, in your shop footer. It is **off by default** and only appears if you tick "Shop footer" in WooCommerce > AquiEnvia > Settings. You can untick it at any time.
* Stores that already used version 1.0.1 keep the setting they had.

The plugin's interface is available in Spanish, English, Portuguese, French, German and Italian.

Full guide: [WooCommerce plugin manual](https://www.aquienvia.com/en/woocommerce-plugin/).

== External services ==

This plugin relies on the following external services. It does not contact any of them until you save an AquiEnvia API token in WooCommerce > AquiEnvia > Settings, except the map tiles, which are only loaded at checkout when you have added a pickup-point method and the map option is on.

= AquiEnvia API (aquienvia.com) =

The plugin is a client of the AquiEnvia shipping service. All requests go to `https://www.aquienvia.com/v1/` over HTTPS, authenticated with your API token.

* **Quotes and options**: when you open "See shipping options" in an order, when a shipment is created automatically or in bulk, and when a buyer reaches the checkout with an AquiEnvia pickup-point method in their zone. Sent: origin and destination country and postcode, and the parcel weight and dimensions.
* **Pickup points**: when the buyer or you look for pickup points. Sent: carrier, country and postcode.
* **Creating a shipment**: when you create it from the order, in bulk, or automatically at the status you chose. Sent: order number, the sender details from the settings, the recipient's name, company, address, phone, email and order note, the parcel weight and dimensions, the description of the contents and, for pickup delivery, the chosen point.
* **Tracking, labels and cancellation**: every 15 minutes and when you open the order, the plugin asks for the status of open shipments; it also downloads labels, QR codes and invoices, and cancels shipments when you ask it to. Sent: the AquiEnvia shipment identifier.
* **Account**: on the settings page, the plugin reads your balance and, if you turn on notifications, sets the webhook URL of your store in your AquiEnvia account.

AquiEnvia [Terms and conditions](https://www.aquienvia.com/en/terms/) and [Privacy policy](https://www.aquienvia.com/en/privacy/).

= OpenStreetMap map tiles =

If the "Map" option is on (WooCommerce > AquiEnvia > Settings), the pickup-point selector at checkout shows a map. The buyer's browser then loads map images from `tile.openstreetmap.org`, which receives the buyer's IP address and the area of the map being viewed. Turn the option off to show only the list.

OpenStreetMap [Tile usage policy](https://operations.osmfoundation.org/policies/tiles/) and [Privacy policy](https://osmfoundation.org/wiki/Privacy_Policy).

== Installation ==

1. Install and activate the plugin from Plugins > Add New (search for "AquiEnvia"), or upload the zip file. WooCommerce must be active.
2. Go to WooCommerce > AquiEnvia > Settings, paste the API token from My account > API on aquienvia.com and fill in the sender details (where parcels are collected).
3. Optional: add rules, choose an order status for automatic shipments, and turn on webhook notifications.
4. For pickup points at checkout, add the AquiEnvia methods to your zones in WooCommerce > Settings > Shipping.

AquiEnvia needs the recipient's phone number. If your checkout makes the phone field optional, make it required in WooCommerce > Settings > General or in the checkout block.

== Frequently Asked Questions ==

= Do I need an AquiEnvia account? =

Yes. The plugin creates real shipments through the AquiEnvia service, so you need an account and an API token. You pay for each shipment from your AquiEnvia balance.

= Can I test it without paying? =

Yes. Use a test token (it starts with `ae_test_`). Everything works, but no real labels are created and nothing is charged. A "Test mode" notice is shown while you use it.

= Which carriers and countries are available? =

The options come from AquiEnvia for each parcel and route (carriers such as Correos, GLS, UPS and CTT). The plugin shows whatever the service offers for that shipment.

= Does the plugin add anything to my store's front end? =

Only the pickup-point selector at checkout (if you use those methods) and the pickup point and tracking in the customer's account and emails. There is an optional "Orders shipped by aquienvia.com" line for the footer. It is off by default and is only shown if you turn it on in the settings.

= What is removed when I delete the plugin? =

The settings (including the token), the scheduled task and the cached data. The shipments table and the tracking data stored in orders are kept, because they belong to existing orders that your customers can still see.

== Screenshots ==

1. Shipping options for an order: carrier and service, collection, delivery, transit time, dates and price (Spanish interface).
2. Shipment created from the order: label, tracking and cancellation (test mode).
3. WooCommerce > AquiEnvia: recent shipments, with their labels downloaded in one PDF.
4. Checkout: the buyer chooses the pickup point from a map and a list.
5. Settings: connection to your AquiEnvia account (test mode).

== Third-party libraries ==

* [Leaflet](https://leafletjs.com/) 1.9.4 (BSD 2-Clause), bundled in `assets/leaflet/` for the pickup-point map. Unminified source: https://github.com/Leaflet/Leaflet/tree/v1.9.4

== Changelog ==

= 1.0.3 =
* The "WooCommerce must be active" notice is only shown on the Plugins screen.

= 1.0.2 =
* Ready for the WordPress.org plugin directory: English readme with the external services used.
* The "Orders shipped by aquienvia.com" footer line is now off by default; turn it on in the settings if you want it.
* The pickup-point map library (Leaflet) is bundled with the plugin instead of loading from a CDN.
* Safer database queries and REST endpoints, settings script loaded as a file, and class names with a longer prefix.

= 1.0.1 =
* Optional "Orders shipped by aquienvia.com" line in the shop footer.

= 1.0.0 =
* First version.

== Upgrade Notice ==

= 1.0.3 =
Small admin change: the missing-WooCommerce notice only appears on the Plugins screen.

= 1.0.2 =
The footer credit is now off by default for new installations. If you already had it on, your setting is kept.
