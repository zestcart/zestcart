=== ZestCart – Ecommerce Store & Checkout ===
Contributors: zestcart
Tags: ecommerce, shop, store, cart, checkout
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.23
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A fast, clean ecommerce plugin for WordPress: products, cart, checkout, payments and subscriptions, built in and free.

== Description ==

ZestCart is an ecommerce plugin that turns WordPress into an online store and stays fast and simple. Its data lives in its own tables, the storefront loads almost no JavaScript, and nothing loads on pages that aren't part of your shop.

[Website](https://zestcart.io/) | [Documentation](https://zestcart.io/docs/) | [Add-ons](https://zestcart.io/add-ons/) | [Themes](https://zestcart.io/themes/)

What a store needs is built in, free, including features often sold as paid add-ons, such as subscriptions, multi-currency, PDF invoices and abandoned cart emails:

* **Products** – simple, variable (sizes, colours, with their own SKU, price and stock; options you set up once and reuse), digital downloads with expiring links, and external products. Categories, tags, reviews with star ratings, images and galleries, descriptions written in the WordPress editor, and quantity limits (minimum, maximum per order, sold in packs) with a minimum or maximum order for the store.
* **Cart and checkout** – a slide-out cart, one-page checkout, guest checkout, your own checkout fields.
* **Payments** – Cash on Delivery, Bank Transfer, Stripe, PayPal and Razorpay.
* **Subscriptions** – trials, sign-up fees, renewals by saved card or emailed pay link, pause and cancel from My account.
* **Shipping and tax** – zones by country, state and postcode; flat rate (with extra cost per item or shipping class), free over an amount and local pickup; tax rate tables.
* **Coupons** – percentage, fixed cart and fixed product, with limits and expiry.
* **Multi-currency** – show and charge in several currencies, with daily exchange rates.
* **PDF invoices and packing slips**, attached to emails and in My account.
* **Abandoned cart emails**, with a recovery report.
* **Reports** – sales, products, customers and tax, exportable to CSV.
* **Emails** – one clean design for every store email, each one editable.
* **Customer accounts** – orders, downloads, subscriptions and addresses.
* **Languages** – follows the WordPress language. Ships in English, Arabic (right to left), French, Spanish and Russian; translatable into any other.

Setup takes a few minutes: a short guided start (every step can be skipped), then a checklist on your dashboard.

= Built for developers =

Actions and filters at every step of cart, checkout, orders and stock; a REST API; payment and shipping provider interfaces; and add-ons that use the same admin components, so they look like part of ZestCart. See the [developer documentation](https://zestcart.io/docs/developers/).

= Add-ons and themes =

Add-ons and themes for ZestCart, free and paid, are on [zestcart.io](https://zestcart.io/add-ons/): payment providers, imports, wishlists, size guides, marketing and more. Download one as a zip and upload it under Plugins → Add New Plugin. Or install the free ZestCart Add-on Manager from zestcart.io, and ZestCart → Plugins and Themes install and update them in one click with your zestcart.io licence key.

ZestCart itself works fully without any add-on.

= Source code =

The admin's JavaScript is built from the readable source in `assets/src`, included in this plugin with `package.json` and `webpack.config.js`. To rebuild it: `npm install && npm run build`.

== Installation ==

1. Install and activate ZestCart from Plugins → Add New, or upload the zip.
2. Choose **Guide me** or **I'll set it up myself** on the welcome screen.
3. Add a product and place a test order.

ZestCart creates its Shop, Cart, Checkout and My account pages for you. They work with any block theme, and with classic themes through simple templates you can override in your theme's `zestcart` folder.

== Frequently Asked Questions ==

= Can I move my WooCommerce store? =

Yes. Install the free Import from WooCommerce add-on from [zestcart.io](https://zestcart.io/add-ons/) on your WooCommerce site. It copies products, customers, orders, coupons and reviews, keeps your old links working, and leaves WooCommerce's data untouched.

= Does ZestCart contact other servers? =

Only for features you switch on: see External services below. ZestCart has no tracking and no ads, and never downloads or installs code.

= Does it work with classic themes and page builders? =

Yes. Every store block is also a shortcode, such as [zestcart_cart], [zestcart_checkout], [zestcart_my_account], [zestcart_products category="shirts"] and [zestcart_add_to_cart sku="MUG-01"]. The full list is in the [documentation](https://zestcart.io/docs/design/shortcodes/).

= My server runs Nginx. Are private files protected? =

ZestCart keeps download files and invoice PDFs in one folder inside uploads, uploads/zestcart, that it protects with an .htaccess file. Apache and LiteSpeed obey that file, but Nginx ignores it. On Nginx the random folder names still keep the files hard to find, and you can block the folder completely by adding this to your site's server block (the other two names are folders versions before 0.1.15 used):

`location ~* /wp-content/uploads/(zestcart|zestcart_uploads|zestcart-documents)/ { deny all; }`

Downloads still work, because ZestCart sends the files itself.

= What happens to my data if I delete ZestCart? =

It stays, so reinstalling brings everything back. To remove it all, turn on "Delete all store data when ZestCart is deleted" in Settings → General first.

== External services ==

ZestCart contacts an outside service only for a feature you switch on. Nothing is sent before that: activating ZestCart, its setup screens and its daily tasks make no outside requests until you turn one of these on, and none of it is used for tracking. Everything below can be turned off again in the same place.

= Stripe (card payments) =
Used when you enable Stripe in Settings → Payments and add your Stripe keys. When a shopper pays, ZestCart sends Stripe the order number and total, the currency, the shopper's email, your store name and your site's return address, to create a Stripe Checkout payment; the shopper pays on Stripe's page. For subscriptions it also sends the shopper's name, to save their card for renewals. When the shopper comes back from Stripe, ZestCart asks Stripe for that payment's status. Refunds and renewals are sent the same way. Stripe also calls your site's ZestCart webhook address about payments; ZestCart checks Stripe's signature on each call and sends nothing back but a receipt. Stripe's [Services Agreement](https://stripe.com/legal/ssa) and [Privacy Policy](https://stripe.com/privacy).

= PayPal =
Used when you enable PayPal in Settings → Payments and add your PayPal credentials. When a shopper pays, ZestCart sends PayPal the order number and total, the currency, your store name and your site's return address, to create a PayPal order; the shopper approves it on PayPal's page. When the shopper approves the payment, ZestCart asks PayPal to capture it. Refunds you make are sent the same way, and when PayPal calls your site's ZestCart webhook address, ZestCart asks PayPal to confirm the notification is genuine. PayPal's [User Agreement](https://www.paypal.com/us/legalhub/paypal/useragreement-full) and [Privacy Statement](https://www.paypal.com/us/legalhub/paypal/privacy-full).

= Razorpay =
Used when you enable Razorpay in Settings → Payments and add your Razorpay keys. When a shopper pays, ZestCart sends Razorpay the order number and total, the currency, your store name, the shopper's name, email and phone, and your site's return address, to create a payment link; the shopper pays on Razorpay's page. Refunds and subscription renewals are sent the same way, and for a saved card ZestCart reads its details (the card's network and last four digits) from Razorpay. Razorpay's [Terms](https://razorpay.com/terms/) and [Privacy Policy](https://razorpay.com/privacy/).

= ExchangeRate-API (open.er-api.com) =
Used only when you sell in more than one currency and choose automatic exchange rates (Settings → General → Other currencies). Once a day, and when you save those settings, ZestCart asks open.er-api.com for the latest rates from your store currency; the request names only that currency. Nothing about your store or customers is sent. The daily task exists only while a currency uses automatic rates. ExchangeRate-API's [Terms](https://www.exchangerate-api.com/terms) and [Privacy Policy](https://www.exchangerate-api.com/privacy).

= Webhooks =
Used only when you add a webhook in Settings → Webhooks. ZestCart sends the events you choose (orders, customers, products, stock, subscriptions) to the address you enter, signed with your secret, as they happen. Payloads never include payment credentials, saved cards, order keys or other secret links. The address is your own service, so its terms and privacy policy are between you and its provider.

= zestcart.io add-on catalog =
Used only when you click "Show the zestcart.io catalog" on ZestCart → Plugins or Themes (you can hide it again there). ZestCart then asks zestcart.io for its list of add-ons and themes (names, summaries, prices and icons) about twice a day, sending only ZestCart's version number so the list leaves out items that need a newer one. Nothing about your store, customers or orders is sent. Icons load from zestcart.io in your browser while you view the page. **ZestCart never downloads or installs anything from zestcart.io**: each item links to its page there. zestcart.io's [Terms](https://zestcart.io/terms/) and [Privacy Policy](https://zestcart.io/privacy/).

= Carrier tracking links =
When you or a shop manager adds a tracking number to a shipment, the order page in My account and the shipment email show a link to that carrier's own tracking page, with the tracking number in the link. **ZestCart never contacts the carrier and sends it nothing.** The carrier's site only opens if you or the shopper clicks the link, and its terms and privacy policy then apply:

* Australia Post: [Terms](https://auspost.com.au/terms-conditions), [Privacy](https://auspost.com.au/privacy)
* Aramex: [Terms](https://www.aramex.com/us/en/terms-of-use), [Privacy](https://www.aramex.com/us/en/legal-details/privacy-policy)
* Blue Dart: [Terms](https://www.bluedart.com/webterms), [Privacy](https://www.bluedart.com/privacy-policy)
* Canada Post: [Terms](https://www.canadapost-postescanada.ca/cpc/en/support/kb/company-policies/terms-conditions/legal-terms-of-use-and-conditions.page), [Privacy](https://www.canadapost-postescanada.ca/cpc/en/our-company/transparency-and-trust/privacy-centre/privacy-policy.page)
* Delhivery: [Terms](https://www.delhivery.com/terms-and-conditions), [Privacy](https://www.delhivery.com/privacy-policy)
* DHL: [Terms](https://www.dhl.com/global-en/footer/terms-of-use.html), [Privacy](https://www.dhl.com/global-en/footer/privacy-notice.html)
* DTDC: [Terms](https://www.dtdc.com/terms/), [Privacy](https://www.dtdc.com/privacy/)
* Ecom Express (now part of Delhivery): [Terms](https://www.delhivery.com/terms-and-conditions), [Privacy](https://www.delhivery.com/privacy-policy)
* FedEx: [Terms](https://www.fedex.com/en-us/terms-of-use.html), [Privacy](https://www.fedex.com/en-us/trust-center/privacy.html)
* India Post (tracking page on indiapost.gov.in): [Website policy, including terms and privacy](https://www.indiapost.gov.in/website-policy)
* Royal Mail: [Terms](https://www.royalmail.com/terms-website), [Privacy](https://www.royalmail.com/privacy-notice)
* Shiprocket: [Terms](https://www.shiprocket.in/terms-conditions/), [Privacy](https://www.shiprocket.in/privacy-policy/)
* UPS: [Terms](https://www.ups.com/us/en/support/shipping-support/legal-terms-conditions/website-terms-of-use.page), [Privacy](https://www.ups.com/us/en/support/shipping-support/legal-terms-conditions/privacy-notice.page)
* USPS: [Terms](https://about.usps.com/who/legal/terms-of-use.htm), [Privacy](https://about.usps.com/who/legal/privacy-policy/welcome.htm)
* Xpressbees: [Terms](https://www.xpressbees.com/terms-and-conditions), [Privacy](https://www.xpressbees.com/privacy-policy)

For any other carrier you can type the tracking link yourself when you add the shipment; it works the same way.

= Social sharing links =
Product pages can show share buttons (you choose which in ZestCart → Settings). Each is a plain link to the network's own share page with the product's public URL and name in the link; Pinterest's also includes the URL of the product's main image. **Nothing is sent to a network unless a shopper clicks its button**, and nothing about your store's orders or customers is ever included. The network's terms and privacy policy then apply:

* Facebook: [Terms](https://www.facebook.com/legal/terms), [Privacy](https://www.facebook.com/privacy/policy/)
* X: [Terms](https://x.com/en/tos), [Privacy](https://x.com/en/privacy)
* LinkedIn: [User Agreement](https://www.linkedin.com/legal/user-agreement), [Privacy](https://www.linkedin.com/legal/privacy-policy)
* Pinterest: [Terms](https://policy.pinterest.com/terms-of-service), [Privacy](https://policy.pinterest.com/privacy-policy)
* WhatsApp: [Terms](https://www.whatsapp.com/legal/terms-of-service), [Privacy](https://www.whatsapp.com/legal/privacy-policy)
* Telegram: [Terms](https://telegram.org/tos), [Privacy](https://telegram.org/privacy)

== Screenshots ==

1. The dashboard: sales, orders to send and low stock at a glance.
2. The shop page, in your own theme.
3. A product page with stock, quantity and share links.
4. One-page checkout with the order summary beside it.
5. Orders, with their payment method and status.
6. Products, with stock levels and categories.

== Changelog ==

= 0.1.23 =
* Shop search: a WordPress search on the shop page (/shop/?s=mug), which some themes and page builders send, now shows the matching products instead of a "page not found" error.
* Readme: links to the website, documentation, add-ons and themes, and a corrected list of shipping methods.

= 0.1.22 =
* Database: every list of IDs or statuses in a query (product filters, tags, categories, reports, subscriptions, order labels, reviews) is now passed to $wpdb->prepare() with one placeholder per value.
* Ecom Express (now part of Delhivery): tracking links and the privacy link point to Delhivery, as the old Ecom Express site is gone.
* The Stripe gateway class is now StripeCheckout (it uses Stripe's hosted Checkout page; no Stripe library is bundled). Its ID and settings are unchanged.

= 0.1.21 =
* Downloadable files: documents with active content are refused: Office files with macros (macro-enabled types, VBA projects, ActiveX, embedded objects, Excel 4 macro sheets), OpenDocument Basic or scripts, older .doc/.xls/.ppt files holding a VBA project, PDFs with JavaScript, launch actions or attachments, and RTF files with embedded objects. Files inside a ZIP are checked the same way.
* Courier labels are checked the same way before they are saved. Invoice PDFs are made with JavaScript off.
* My account: until a new account confirms its email address, it can't save addresses or change the details of a customer record that already used that address, and it sees nothing of that record.
* Store URLs: when WooCommerce is active (or another plugin uses the same address), products, categories, tags and brands use /item/, /item-category/, /item-tag/ and /item-brand/ instead of /product/, /product-category/, /product-tag/ and /brand/, so WooCommerce's pages keep working. Other stores keep their addresses. The `zestcart_url_bases` filter changes them.

= 0.1.20 =
* Downloadable files: a file that is code (JavaScript, HTML, SVG, PHP, a program or script) is refused, and so is a ZIP with any such file inside. EPUB and Office files may still hold their own pages, as long as nothing in them runs.
* Files saved by versions before 0.1.15 are no longer moved: they stay where they are and are still found.
* Database: every index now fits 767 bytes in utf8mb4, so the tables are created on older MySQL and MariaDB set-ups too. Existing stores are updated automatically.

= 0.1.19 =
* Other currencies: a new setting, "Show visitors their own currency", shows each visitor prices in their country's currency on their first visit, when it's one of yours. They can still switch, and their choice is kept. The country comes from your CDN's country header (such as Cloudflare's) or a free GeoLite2 country database on your server; nothing is sent to another service.
* Other currencies: automatic rates can have a fallback rate, used until a rate has been fetched.
* Other currencies: a new price rounding, "Whole number ending in 9" (₹6,715.40 becomes ₹6,719).
* Other currencies: pages in another currency than the store's are never kept by page caches, and pages from a cache switch to the visitor's currency.
* India GST: a GSTIN field in Settings → Tax. Once a store in India enters its GSTIN, customers billed in India pay 18% GST on top (CGST + SGST in the store's state, IGST elsewhere), shown as separate lines at checkout, on orders, invoices and renewals. Visitors from India see "+18% GST at checkout" by prices. Without a GSTIN nothing changes.
* Developers: new filters zestcart_gateway_supports_currency (hide a payment method for a currency), zestcart_visitor_country, zestcart_country_currencies and zestcart_currency_cache_cookie.

= 0.1.18 =
* Developers: a new filter, zestcart_cart_item_count, sets the count shown on the mini cart. A store that sells by weight can count a line of 9 × 100 g as one item.

= 0.1.17 =
* Orders the customer collects (Local pickup) no longer say "Delivering to" with their address. The order confirmation and the emails say "Collect from" with the pickup address and hours set on the method, or "Pickup" when none is set.

= 0.1.16 =
* Accounts: changing your email in My account now sends a link to the new address, and the email changes only when you open it. Until then the account keeps the address you confirmed. An email changed by an administrator or on WordPress's profile screen has to be confirmed again before past orders show.
* Accounts: log in, create an account, reset password, account details and addresses also work without JavaScript, as normal forms sent by POST (passwords never go in a URL). Log out is WordPress's own log-out link. Checkout and the pay page say when JavaScript is needed.
* Security: files added as downloads are checked by their content, whatever they're called: a ZIP (also .docx or .epub) is opened and refused if it holds code or another archive, other archive types are refused, and so is a file that is PHP.
* Moving files into uploads/zestcart (0.1.15) skips any folder that holds code, and add-on drafts are no longer moved.
* Every URL argument is now named zestcart_… (such as ?zestcart_download=); links with the earlier zc_… names keep working. Shipping rate caches and the checkout lock are renamed to zestcart_ too.
* Database tables are now named {prefix}zestcart_… (they were {prefix}zc_…). They are renamed by themselves on update, data included, on every site of a network. Add-ons should get a table's name from `ZestCart\Database\Schema::table( 'orders' )`.
* Payment returns pass a gateway only the arguments it reads (`Gateway::return_args()`), not the whole query string.
* Developers: the `zestcart_currency_switcher_args` filter lists the query arguments the currency switcher keeps.

= 0.1.15 =
* Files: everything ZestCart saves now lives in one protected folder named after the plugin, uploads/zestcart (downloads, documents, add-on drafts). Existing files move there by themselves on update.
* Security: a ZIP added as a product download (uploaded or imported) is checked first and refused if it holds server code (.php and similar), .htaccess or another archive. Other archive types are refused, as their contents can't be checked.
* Security: titles filtered on the checkout page and the output of every shortcode, add-ons' included, are escaped.
* Structured data (JSON-LD) is printed with WordPress's own wp_print_inline_script_tag(), and CSS an add-on prints in the storefront is added with wp_add_inline_style().
* The `wp zestcart make` add-on generator is only in the ZestCart download from zestcart.io, not the WordPress.org one.

= 0.1.14 =
* Fixed: on a product page designed with ZestCart Builder, choices added by add-ons (such as Product options: engraving or gift wrap) were left out when the product was added to the cart, so the cart showed the base price.

= 0.1.13 =
* Fixed: webhooks from Stripe and PayPal were turned away ("No webhook here"), so anything those providers report only by webhook (such as subscription updates) was missed. Orders paid while the shopper returned to the store were not affected.
* Stripe: cancelling an unpaid order (by the shopper, the unpaid-order timer or in admin) now closes its Stripe payment page, so it can't be paid afterwards.

= 0.1.12 =
* Razorpay: payment links now expire when ZestCart releases an unpaid order (Settings → Hold stock for unpaid orders), so a shopper can no longer pay for an order that was already cancelled.
* Payment add-ons can send a shopper whose payment failed back to the pay page with `zc_failed=1`, which shows "Your payment didn’t go through. Please try again or choose another way to pay." PayU India 1.0.1 uses it.

= 0.1.11 =
* My account → Addresses: a "Same as my billing address" box for the delivery address, ticked when the two match. Ticked, the delivery fields hide and the delivery address is saved as a copy of the billing one.
* Stores set to sell Digital products or Services (Settings → Store details → What you sell) ask customers for a billing address only in My account → Addresses.

= 0.1.10 =
* Developers: the `zestcart_cart_summary_fields` filter adds HTML to the cart and checkout summaries, under the coupon field. Add-ons such as Points and Rewards use it for their "use my points" box. The storefront script's new `refreshCart` action shows the cart again after an add-on changes it.

= 0.1.9 =
* Fixed: product images had a grey box behind them on the product page and in shop grids, which showed through images with a transparent background. The grey now only fills an empty image space. Cart and mini-cart thumbnails drop it once their image loads.

= 0.1.8 =
* Products: quantity limits. Set a minimum, a maximum per order and "sold in packs of" on a product, and different limits for some variants. The quantity box on the product page and in the cart follows them, and the cart and checkout refuse quantities that don't fit.
* Checkout: order limits. Set a minimum and maximum order amount and number of items in Settings → General → Order limits. The cart and checkout say what's missing ("Add ₹150.00 more to place your order") and checkout waits until the order fits. Products can be left out of the limits (gift wrap, samples). Orders created in the dashboard aren't limited.
* Developers: the `zestcart_order_limits` filter adds your own checks before an order can be placed.
* Fixed: activating ZestCart from WP-CLI (for example `wp plugin install zestcart --activate`) made the next WP-CLI command stop without doing anything or showing an error. It followed the welcome-screen redirect meant for the browser. The welcome screen is now only opened after activating in the browser.

= 0.1.7 =
* Shipping: courier add-ons. A shipping method can now show several services from one courier at checkout (Ground, Express and so on), each with its live price. Items are packed by size and weight (each on its own, into your own boxes, or by weight), with a markup and a fallback price for when the courier can't be reached.
* Orders: create shipping labels from the order screen with an installed courier add-on, for one or more parcels. The tracking number is added to the order and the customer gets the shipping email. Labels can be downloaded and cancelled there, and can be bought automatically when an order moves to Processing.
* Orders: the delivery service the customer picked at checkout is kept on the order.
* Products: a variant's weight now overrides the product's weight in the cart.

= 0.1.6 =
* Accounts: every new account gets a welcome email with a link to confirm the address, including accounts made at checkout. Security: a new account's orders, downloads, subscriptions and licence keys show once the address is confirmed, so registering with someone else's email no longer reveals what they later order as a guest. Social sign-ins that verified the email start confirmed.
* Cart reminders: a shopper who reached the payment step but never paid now gets the cart reminders after the unpaid order is released, timed from when they left. Paid orders, renewals, and shoppers who already have a newer cart are left alone.

= 0.1.5 =
* PayPal: subscriptions can renew automatically. Under "Automatic renewals" choose PayPal Subscriptions (PayPal charges each renewal; needs the Subscriptions feature on your PayPal app) or a saved PayPal account (the store charges it; needs PayPal Vault). Shoppers approve once at checkout, free trials included. Cancelling, pausing, resuming and plan changes are copied to PayPal, a subscription cancelled in PayPal ends with its paid period, and anything PayPal charges above a renewal's total is refunded. Off: subscribers get a pay link at renewal, as before.

= 0.1.4 =
* Security: cart reminder links are tied to the email address they were sent to. Changing a cart's email gives it a new link, and unsubscribing asks for a click on a confirmation button, so a mail scanner opening the link doesn't unsubscribe anyone.
* Security: the "cancel" link a payment page sends shoppers back with is now signed. Knowing an order's key, which also appears in its pay link, is no longer enough to cancel someone else's unpaid order.
* Security: PayPal payment notices must match the PayPal order this store created and the order's total and currency before an order is marked paid.
* Security: team accounts (anyone who can edit content or run the store) sign in at wp-login.php, where two-factor and CAPTCHA plugins apply, not on the store's login form. Failed store logins lock out an account only from the address they came from, so a stranger can't lock a customer out.
* Security: a cart reminder link moves the cart to another browser once; later uses need a newer reminder. Pages opened from order, invoice, download and cart links don't pass their address to other sites and aren't cached.
* Uninstall (with "Delete all store data" on): customers and shop staff keep their WordPress accounts with the site's default role, and every site of a multisite network is cleaned up.
* Fix: "Lost your password?" on wp-login.php sends only customers back to My account. The Shop manager, Shop staff and Customer role names are translated.
* Fix: any page with the cart, checkout or My account block or shortcode is kept out of page caches (WP Super Cache, LiteSpeed, WP Rocket and others), not just the store's own Cart and Checkout pages, so one shopper's cart is never shown to another.
* Security: cart item links and images must be http(s) addresses, whatever an add-on sets. The currency switcher no longer copies order keys or signed links from the address into the page.
* Accessibility: a product or mini cart shown twice on one page gets its own IDs, so labels and tabs point to the right copy.
* The store's blocks are grouped under "ZestCart" in the block inserter.
* Security: webhook payloads never include saved payment methods, gateway keys, order keys or other secret links.
* Security: storefront blocks and shortcodes pass their finished HTML through wp_kses(); add-ons that print a <script> into the storefront should enqueue it instead.
* Database: the slug columns of products, categories, tags and brands are now 191 characters, so their indexes fit utf8mb4 on MySQL 5.6 and older MariaDB. ZestCart checks every table after creating it; if one is missing it says why in an admin notice, with a Try again button, instead of carrying on.
* ZestCart checks for PHP 8.1, WordPress 6.7 and the json, mbstring and ctype PHP extensions when it's activated, and explains what's missing instead of failing.
* Developers: `wp zestcart make --dir` names a subfolder of uploads/zestcart-addons; add-ons are never written anywhere else.
* Developers: new filters for translation plugins. `zestcart_product_data` (a product's fields as they are read), `zestcart_catalog_rows` (category, tag and brand rows) and `zestcart_storefront_url` (the address of a product, category, tag or brand). `zestcart_product_search_ids` lets a search match more products (a translated name, say). ZestCart Translate uses them to show products in the shopper's language without copying them.
* Cart and order lines show option values as the shopper sees them (translated, when a translation plugin sets them).
* New `zestcart_email_before` and `zestcart_email_after` actions around each order email, for example to send it in the shopper's language.
* Add-ons can add buttons to the Categories, Tags, Brands and Options screens (`zestcart_admin_screen_links`) and to each category, tag and brand row (`zestcart_admin_row_links`).
* Fixed: on the Products screen the title was squeezed and the buttons ran off the right edge.
* Option names and values can be shown translated: a product's `option_labels` (original => shown text) is used on the product page, in the Details tab and as options are picked. Variants still match on the originals.
* Fix: a payment confirmed twice at the same moment (a gateway notice and the shopper's return, say) marks the order paid once: one status note, one "Payment received" email, one invoice.
* Fix: "Place order" clicked several times, or from two tabs, places one order from the cart and takes the stock once. The other clicks are told the order is already being placed.
* Security: one address can have at most 10 unpaid orders from the last hour (filter `zestcart_checkout_unpaid_limit`; 0 turns it off). Shop staff aren't limited.
* Fix: a subscription renewal waiting for payment is no longer cancelled after the unpaid-order hold time (60 minutes by default), which ended the subscription. Its payment link stays open for the subscription grace period.
* New setting: Settings → General → Checkout, "Cancel unpaid bank transfers after" a number of days, which releases the stock. Off by default.
* Security: a coupon limited to once per customer also counts the shopper's account and the email address without its "+tag".
* Developers: `zestcart_client_ip` sets the visitor address used for rate limits and orders (for a store behind a proxy or CDN). ZestCart reads only REMOTE_ADDR by itself.
* Automatic exchange rates that halve or double since the last update are not used: the previous rate stays, and Settings → Currencies says which currency to check.
* Subscriptions: a product's free trial is given once per customer. An account, or an email address (ignoring a "+tag"), that already had it pays the first period at checkout, and the cart says why. Filter `zestcart_subscription_trial_allowed` to change the rule.
* Subscriptions: a customer who upgrades their plan in My account pays the difference for the rest of the current period first: the saved card is charged, or they're taken to pay. The plan changes once it's paid, so cancelling right after an upgrade no longer skips the difference. Downgrades still come off the next payment, and plan changes made by the store team still adjust the next payment.

= 0.1.3 =
* Security: a customer's past orders, subscriptions and addresses are no longer shown to a WordPress account that merely registered with their email address. The account owner confirms the address with an emailed link first. Existing customers who placed their orders from their own account are confirmed automatically.
* Security: a review only shows as a "verified buyer" review when it comes from a signed-in, confirmed account that bought the product, not from an email address typed into a form.
* Security: JSON printed into pages (translations, product structured data) is fully escaped.
* Security: the browser title on product, category, tag and brand pages is escaped.
* The invoice PDF attached to a customer email is written to a random folder inside a protected uploads folder (deny-all .htaccess) and deleted right after sending.
* `wp zestcart extension make` writes new add-ons to uploads/zestcart-addons instead of the plugins folder; copy the folder into wp-content/plugins to use it.
* Add-on file paths and URLs are found with WordPress's own functions, so moved or renamed plugin folders work.
* Names stored by ZestCart all start with zestcart_ (transients, the currency cookie and store link query vars). The old currency cookie and ?zc_currency= links still work.
* Carrier tracking links and social sharing links are now documented in "External services".
* ZestCart screens no longer hide WordPress's own admin notices.

= 0.1.2 =
* ZestCart no longer downloads or installs add-ons itself, so it can be listed on WordPress.org. One-click installs and updates of zestcart.io add-ons and themes, with your licence key, moved to the free ZestCart Add-on Manager from zestcart.io. Without it, ZestCart → Plugins and Themes explain how to get add-ons.
* The plugin now includes the admin's source code (assets/src).
* readme: External services section.

= 0.1.1 =
* Product page: tabs below the product (Description, Additional information, Reviews, the product's own tabs and tabs for every product, such as Shipping & returns), "You may also like" related products, share buttons with style, shape and size settings, and SKU, brand and categories under Add to cart.
* Product page hooks for add-ons: a row of links under Add to cart, buttons on product cards, extra tabs and sections. Used by the free Wishlist, Compare and Size guides add-ons.
* New sign-in page on My account: one card for logging in, creating an account and resetting a password, with a show-password button. Password resets now happen in the store instead of wp-login.php.
* Shortcodes for every store block, for classic themes and page builders: [zestcart_cart], [zestcart_checkout], [zestcart_my_account], [zestcart_products], [zestcart_product], [zestcart_add_to_cart] and more.
* Admin: tab bars move tabs that don't fit into a More menu.
* Fix: after an update, browsers load the new storefront styles and script instead of a saved old copy.
* Fix: on narrow checkouts the order summary no longer slides over the customer details while scrolling. Beside the form it stays in view below the admin bar; themes with a sticky header can set --zc-sticky-top.

= 0.1.0 =
* First release.

== Credits ==

PDF invoices use Dompdf (LGPL 2.1) with its font and SVG libraries, Sabberworm PHP CSS Parser (MIT) and Masterminds HTML5 (MIT), bundled under ZestCart's own namespace. Admin icons are from Lucide (ISC).
