=== Square Stock Sync for WooCommerce – Koddelta ===
Contributors: koddelta
Tags: square, woocommerce, square sync, inventory sync, stock sync
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce Square sync: products, variations, prices, images and stock. No OAuth to break: paste your Square access token.

== Description ==

**Sync Square products, prices, images and stock to WooCommerce, without an OAuth login that expires.**

If you sell in a Square shop and online with WooCommerce, you end up typing the same stock counts twice and overselling when they drift apart. Koddelta Stock Sync for Square copies your Square catalog into WooCommerce in small background batches, using an access token you paste yourself, so there is no hosted middleman and no connection to renew. A Sync health page tells you plainly why any product was skipped.

= What problem does it solve? =

* Stock in Square and WooCommerce disagree, and customers order items you no longer have.
* Re-entering products, prices and images by hand in two systems.
* Sync tools that stop working when an OAuth connection expires.

= Who is it for? =

Shops that use Square in person and WooCommerce online and want one source of truth for products and stock, with nothing to host or renew.

= How it works =

1. Paste your Square access token and press "Test connection".
2. Pick a location and choose what to sync (price, images, description).
3. Press "Sync now". After that it runs on a schedule.

The "Getting started" tab inside the plugin walks you through this with links to the Square Developer Console.

= Features (free) =

* Imports items and variations: name, SKU, price, description, categories and images.
* Syncs stock counts from Square to WooCommerce.
* Runs on Action Scheduler (bundled with WooCommerce) in batches of at most 200 objects, so large catalogs do not time out.
* Matches by the stored Square ID first, then by SKU. It never creates a duplicate product; a SKU conflict is skipped and reported.
* Square items deleted on the Square side are set to draft in WooCommerce, never deleted.
* Sync health page with last run, counts and skipped items with reasons.
* Nothing is added to your storefront.

= Free and Pro =

Free covers one-way sync from Square to WooCommerce. Pro adds instant sync through webhooks, WooCommerce-to-Square stock push and email alerts on failures and SKU conflicts. See the Upgrade link inside the plugin.

Not affiliated with or endorsed by Square, Inc.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. In the Square Developer Console, create an application and copy its Production access token.
3. Go to WooCommerce > Square Sync, paste the token, press "Test connection" and choose a location.
4. Choose what to sync (price, images, description) and save.

== Frequently Asked Questions ==

= Where do I get the access token? =

Open the Square Developer Console, create an application (or open an existing one) and copy the Production access token from its credentials page. Use the Sandbox token with the sandbox environment for testing.

= Why is there no OAuth login? =

OAuth tokens expire and need a hosted middleman to renew them. A personal access token you paste yourself has no middleman and nothing to expire, so the sync keeps working.

= Will it create duplicate products? =

No. A product is matched by its stored Square ID, then by SKU. If two products share the same SKU, that item is skipped and listed with the reason.

= What happens to products deleted in Square? =

They are set to draft in WooCommerce, never deleted.

= What is removed when I delete the plugin? =

Plugin settings, the access token, the log and scheduled jobs. Your products and orders are never deleted. The links between products and Square (product meta) are removed only if you ticked the matching box in the settings.

== Screenshots ==

1. Getting started tab: what the plugin does and the setup steps.
2. Settings tab: token, environment, location and sync options.
3. Sync health screen: last sync, counts and skipped items with reasons.
4. Settings with Pro active.

== External services ==

This plugin connects to the Square API to read your catalog, inventory counts and locations.

* Service: Square API (https://connect.squareup.com, or https://connect.squareupsandbox.com when the sandbox environment is selected).
* What is sent: the access token you paste in the settings (in the Authorization header) and the request itself (catalog, inventory or location queries). No customer data is sent in the free version.
* When: when you press "Test connection" or "Sync now", and on the scheduled sync every 15 minutes.
* Terms of service: https://squareup.com/legal/general/ua
* Privacy policy: https://squareup.com/legal/privacy

== Changelog ==

= 0.1.2 =
* Settings page script is now loaded with wp_enqueue_script.
* Translations come from translate.wordpress.org.

= 0.1.1 =
* New "Getting started" tab with setup steps, FAQ and Free vs Pro.
* Redesigned admin screens with a small bundled stylesheet.

= 0.1.0 =
* First release: catalog, price, image and stock sync from Square to WooCommerce.
