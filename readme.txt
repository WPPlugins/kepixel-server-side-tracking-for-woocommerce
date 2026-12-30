=== KePixel Server-Side Tracking for WooCommerce ===
Contributors: kepixel
Tags: server-side tracking, conversion api, woocommerce, google tag manager, meta pixel
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 2.3.13
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Server-side tracking for WooCommerce. Clean ecommerce, lead and attribution events for Meta, Google, TikTok and Snapchat through KePixel.

== Description ==

KePixel Server-Side Tracking for WooCommerce connects your WordPress site or WooCommerce store to [KePixel](https://kepixel.online/), a no-code server-side tracking and Conversion API platform. WooCommerce is optional: without it the plugin tracks leads, forms, contact clicks and page views; with it, ecommerce events are added automatically.

Ad blockers, browser privacy rules and short cookie lifetimes make browser pixels miss a large share of purchases. KePixel sends your store's events through your own first-party server container, so ad platforms receive more complete, better-matched conversions.

**What the plugin does**

* Loads your KePixel Google Tag Manager web container (no separate GTM plugin needed), and keeps GTM Preview working across pages.
* Sends standard ecommerce events: page_view, view_item_list, select_item, view_item, add_to_cart, remove_from_cart, view_cart, begin_checkout, add_shipping_info, add_payment_info, purchase, refund, coupon_applied, checkout_error, payment_failed, login and sign_up.
* Sends lead and contact events: form_submit and generate_lead (Contact Form 7, Elementor Forms, WPForms, Gravity Forms, Fluent Forms, Forminator, HubSpot and generic forms), WhatsApp, phone and email clicks, file downloads, wishlist and promotion events.
* Captures first-touch and last-touch attribution (UTM parameters, gclid, fbclid, ttclid, Snapchat and LinkedIn click ids) for 90 days and shows it on each WooCommerce order.
* Gives every event a unique event_id, so browser and server sends are deduplicated by Meta, TikTok, Snapchat and Google.
* Works with full-page caches (WP Rocket, LiteSpeed Cache, Cloudflare APO, Varnish): per-visit ids are generated in the browser.

From the KePixel dashboard you then route these events to Meta Conversions API, Google Ads, GA4, TikTok Events API, Snapchat Conversions API, LinkedIn and more, with no code.

**Requirements**

* A KePixel account ([kepixel.online](https://kepixel.online/)).
* WooCommerce 8.0 or newer (installed and active).

== Installation ==

1. Install and activate the plugin from Plugins → Add New (search for "KePixel").
2. In your KePixel dashboard, open Sources → WordPress and copy your connection details.
3. In WordPress, go to Settings → KePixel Tracking, paste the Web GTM Container ID, Workspace ID, Client ID, Site ID, Source ID and Runtime Binding ID, tick "Enable KePixel" and save.
4. Back in KePixel, the source turns green as soon as the first events arrive.

Already using an older KePixel plugin copy uploaded from the dashboard? Install this one, then deactivate the old copy. Settings are carried over automatically, so nothing has to be re-entered. While both are active this copy pauses itself so events are never sent twice.

== Frequently Asked Questions ==

= Do I still need a separate Google Tag Manager plugin? =

No. This plugin loads your KePixel GTM container itself. If another plugin or your theme already loads the same container, remove that one to avoid duplicate events.

= Which customer data is collected? =

Only what ad platforms use for matching: email, phone, first and last name (from the checkout form or the logged-in customer), plus attribution ids and the order's items and value. Passwords, payment card fields, uploaded files and free-text message bodies are never collected. See "External services" below.

= Does it respect consent? =

Events go through your Google Tag Manager container, where Google Consent Mode and your consent banner decide which tags may fire. The optional server-side purchase send stays off unless your site reports granted consent through the `kepixel_wordpress_consent_state` filter (return `['analytics_storage' => 'granted']` only when your consent tool says so). The pre-2.3.3 name `kpx_wordpress_consent_state` still works but is deprecated.

= Does it work with page caching? =

Yes. Events that have no order or business key get a fresh id in the browser on every visit, so a cached page never makes visitors share one event.

== External services ==

This plugin connects to the following services. It only does so after you enter your KePixel connection details and enable it in Settings → KePixel Tracking.

**Google Tag Manager** (Google LLC) — the plugin loads your web container script from www.googletagmanager.com on every front-end page, and an iframe fallback for visitors without JavaScript. Google receives the standard request data (visitor IP address, user agent, page URL). [Terms of Service](https://marketingplatform.google.com/about/analytics/tag-manager/use-policy/) · [Privacy Policy](https://policies.google.com/privacy)

**KePixel** (Kepixel Solutions, LLC) — your GTM container forwards the store events listed above to your KePixel server-side tagging endpoint (a *.sgtm.kepixel.online address or your own first-party subdomain). Each event contains the event name and id, page URL and referrer, consent state, cart or order items and value, attribution ids and, when available, the customer's email, phone and name. If you enable the server-side purchase send, the plugin itself also sends the purchase event from your server to that endpoint when an order is paid. KePixel then delivers the events to the ad and analytics platforms you connect in your KePixel dashboard. [Terms and Conditions](https://kepixel.online/terms-and-conditions/) · [Privacy Policy](https://kepixel.online/privacy-policy/)

= I exclude scripts from JavaScript delay/combine in my cache plugin. What do I exclude? =

Exclude `googletagmanager.com`, `data-kpx`, `KEPIXEL_WC` and `dataLayer`. Before 2.3.3 the plugin's settings object was called `KPX_WC_V2`: if you already exclude `KPX_WC_V2`, also exclude `KEPIXEL_WC` (keep both while any older copy may still be installed).

== Source code ==

All JavaScript in this plugin (`assets/js/tracker.js` and the small inline scripts printed by `includes/class-kepixel-wc-plugin.php`) is hand-written, readable source. There is no build step, bundler or minification: the files you install are the source.

== Screenshots ==

1. Settings → KePixel Tracking: paste your connection details and choose which lead events to track.

== Changelog ==

= 2.3.13 =
* WhatsApp: clicks on floating chat buttons (Click to Chat, Joinchat, QL WhatsApp) are now counted, not only plain WhatsApp links.

= 2.3.12 =
* Forms: WooCommerce's own forms (update cart, coupon, shipping calculator, order tracking, account details, address, password reset) and the comment / product review form no longer count as a form lead.

= 2.3.11 =
* Purchases: a reopened order-received (thank-you) page no longer sends the purchase again. It is sent once per order, from any device. The order is marked only after the KePixel server confirmed it received the purchase, so a blocked page, a consent refusal or a failed request never loses a real one. (Older KePixel server setups that give no confirmation keep the old behaviour.)

= 2.3.10 =
* Checkout: a shopper who gives only a mobile number typed without the leading 0 (9 digits, such as 7XXXXXXXX in Jordan) is now recognised as soon as they leave the field. 2.3.8 waited for 10 digits.

= 2.3.9 =
* Forms: a WPForms form sent with AJAX (the WPForms default) now records the lead. Before, the lead was missed because WPForms reports success on the form itself.
* Forms: email and phone fields are recognised by their field type (email / tel), so builders whose field names don't say "email" or "phone" (such as WPForms) still pass them on.

= 2.3.8 =
* Checkout: the identity ping (customer_identified) now waits until the shopper has finished the email or phone field, and a phone counts only with 10 or more digits. Before, it could be sent with a half-typed email or the first digits of a phone number.

= 2.3.7 =
* Visits and sources: on sites where a speed plugin (for example LiteSpeed Cache "JS combine") moves the tracker script after the page's own events, page views now still carry the visit (session) and the campaign source. Before, those page views had no session, so Visits showed 0.

= 2.3.6 =
* WooCommerce is optional (as in the wordpress.org 2.3.4 release): the plugin activates and tracks leads, forms, contact clicks and page views on any WordPress site, and adds ecommerce events when WooCommerce is active. The `Requires Plugins: woocommerce` header stays removed.
* Update fix: when upgrading from a version before 2.3.3, lead tracking switches (forms, WhatsApp/phone/email clicks, downloads, wishlist, promotions, business events) that were never saved on the site now stay on, as they were before the upgrade.

= 2.3.5 =
* Attribution: a shopper coming back from a payment page (Tap, Tabby, PayPal, Paymob and others), a sign-in page or another subdomain of the store no longer replaces the campaign that brought them, so the purchase keeps its real source.

= 2.3.4 =
* Attribution: optional support for the Microsoft (msclkid), X (twclid), Pinterest (epik) and Reddit (rdt_cid) click ids and the Snapchat (_scid), Reddit (_rdt_uuid), Pinterest (_epik) and Microsoft (_uetmsclkid) cookies. It is off by default; while it is off, nothing the plugin stores or sends changes. KePixel turns it on per site.

= 2.3.3 =
* WordPress.org review: the plugin now declares that it requires WooCommerce (Requires Plugins header).
* WordPress.org review: every plugin name now uses the `kepixel` prefix instead of `kpx` (settings option `kepixel_wc_settings`, order and user meta `_kepixel_*`, settings page `kepixel-wc`, consent filter `kepixel_wordpress_consent_state`, script handle `kepixel-wc-tracker`, browser objects `KEPIXEL_WC*`). Existing settings are copied over automatically on the first load and existing order data is copied in the background, so nothing has to be re-entered and order attribution is kept. The old consent filter name keeps working (deprecated).
* assets/js/tracker.js is now formatted as readable multi-line source (no behaviour change).
* Caching plugins: if you exclude `KPX_WC_V2` from JavaScript delay/combine (LiteSpeed Cache, WP Rocket, Jetpack Boost), also exclude `KEPIXEL_WC`.

= 2.3.2 =
* One-click connect: the plugin's settings are now also available through WordPress's own REST settings route (administrators only), so the KePixel dashboard can fill them in after you approve the connection. Nothing changes for sites that keep entering the values by hand.

= 2.3.1 =
* Plugin header: removed the duplicate Plugin URI (wordpress.org requires it to differ from the Author URI). No code change.

= 2.3.0 =
* First wordpress.org release.
* All inline scripts are now printed with WordPress's own wp_print_inline_script_tag(), and inline JSON can no longer be broken by a product or customer name containing "</script>".
* The GTM loader no longer prints internal HTML comments into the page source.
* Two copies of the plugin can no longer run at the same time: the wordpress.org copy pauses itself (and says so) while an older KePixel copy is active.
* Includes every 2.2.0 fix: checkout email/phone capture for abandoned-cart emails, cash-on-delivery and bank-transfer purchases always tracked, unique event ids per visit with page caching, and GA4 client id capture.

== Upgrade Notice ==

= 2.3.13 =
Clicks on floating WhatsApp buttons are now counted. No settings change.

= 2.3.12 =
Cart, coupon and account forms are no longer counted as leads. No settings change.

= 2.3.11 =
Each order's purchase is sent once, even when the thank-you page is reopened. No settings change.

= 2.3.10 =
Checkout recognises 9-digit mobile numbers. No settings change.

= 2.3.9 =
WPForms AJAX forms now record leads. No settings change.

= 2.3.8 =
Checkout email and phone are sent only once the field is complete. No settings change.

= 2.3.7 =
Page views keep their visit and campaign source on sites that combine or delay JavaScript. No settings change.

= 2.3.6 =
Keeps lead tracking on for sites upgrading from a version before 2.3.3. No settings change.

= 2.3.5 =
Purchases keep their real campaign when the shopper returns from a payment page. No settings change.

= 2.3.4 =
Adds optional support for more ad click ids (Microsoft, X, Pinterest, Reddit, Snapchat), off by default. No settings change.

= 2.3.3 =
WordPress.org review update. Settings and order data move to the new kepixel names automatically. If your cache plugin excludes KPX_WC_V2 from JavaScript delay/combine, also exclude KEPIXEL_WC.

= 2.3.2 =
Lets the KePixel dashboard set up the plugin for you after you approve the connection.

= 2.3.1 =
Header-only update, no behaviour change.

= 2.3.0 =
First wordpress.org release. If an older KePixel copy is installed from the dashboard, deactivate it after installing this one.
