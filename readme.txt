=== Meta for WooCommerce ===
Contributors: facebook
Tags: meta, facebook, whatsapp, conversions api, catalog sync
Requires at least: 5.6
Tested up to: 7.2
Stable tag: 3.7.10
Requires PHP: 7.4
MySQL: 5.6 or greater
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Reach more customers and drive sales on Facebook, Instagram and WhatsApp with the official Meta for WooCommerce plugin.

== Description ==

This is the official Meta for WooCommerce plugin that connects your WooCommerce website to Facebook, Instagram and WhatsApp. With this plugin, you can install the Facebook pixel, upload your online store catalog, enabling you to easily run dynamic ads and connect your WhatsApp Business account to automatically update customers about their orders.


Marketing on Meta platforms helps your business build lasting relationships with people, find new customers, and increase sales for your online store. With this Facebook ad extension, reaching the people who matter most to your business is simple. This extension will track the results of your advertising across devices. It will also help you:

* Maximize your campaign performance. By setting up the Facebook pixel and building your audience, you will optimize your ads for people likely to buy your products, and reach people with relevant ads on Facebook after they’ve visited your website.
* Find more customers. Connecting your product catalog automatically creates carousel ads that showcase the products you sell and attract more shoppers to your website.
* Generate sales among your website visitors. When you set up the Facebook pixel and connect your product catalog, you can use dynamic ads to reach shoppers when they're on Facebook with ads for the products they viewed on your website. This will be included in a future release of Meta for WooCommerce.
* Engage with customers on WhatsApp by updating your customers about their orders at every step, freeing up more time for you to focus on your business.

== Installation ==

Visit the Facebook Help Center [here](https://www.facebook.com/business/help/900699293402826).

== Support ==

Before raising a question with Meta Support, please first take a look at the Meta [helpcenter docs](https://www.facebook.com/business/help), by searching for keywords like 'WooCommerce' here. If you didn't find what you were looking for, you can go to [Meta Direct Support](https://www.facebook.com/business-support-home) and ask your question.

When reporting an issue on Meta Direct Support, please give us as many details as possible.
* Symptoms of your problem
* Screenshot, if possible
* Your Facebook page URL
* Your website URL
* Current version of Facebook-for-WooCommerce, WooCommerce, Wordpress, PHP

To suggest technical improvements, you can raise an issue on our [Github repository](https://github.com/facebook/facebook-for-woocommerce/issues).

== Known limitations ==

Crash recovery uses a shutdown handler to write a disable flag and queue a sanitized crash report.
In rare PHP memory-exhaustion fatals, there may be too little memory left for the shutdown handler to run.
When that happens, the site still recovers on the next request, but the disable flag and crash report may be skipped for that request.

== Changelog ==

= 3.7.10 - 2026-12-07 =
* Add - Set up checkout and publish the shop after the Commerce Partner Integration install completes by @jczhuoMeta in #4090
* Tweak - Remove unused /me, page and permissions API wrappers by @jczhuoMeta in #4092
* Fix - Stop failed Commerce Partner Integration calls from breaking the daily sync and feed uploads by @jczhuoMeta in #4070
* Fix - Back off on the Catalog account rate limit (80009) during product set sync by @hooansi in #4146
* Fix - Cover every language in the full sync, product resets and translation feeds on Polylang stores by @ukilla in #4135
* Fix - Sync default language products when the WPML code or Polylang slug differs from the locale by @ukilla in #4136
* Fix - Fix category save resync simple products by @bojanaivovic in #4132
* Fix - Fix missing PageView events on cached pages by @bojanaivovic in #4139
* Fix -  Fix sync mode not saving when a product is updated by @bojanaivovic in #4134
* Fix - Fix unpublished Polylang translations in language override feeds by @ukilla in #4131
* Dev - Fix flaky E2E failures around Publish, partial re-runs and dependency downloads by @ukilla in #4145
* Fix - Stop concurrent background sync workers from sending duplicate product batches by @vahidkay-meta in #4152
* Fix - Fix _fbp cookie domain on subdirectory WordPress setups by @iodic in #4148

[See changelog for all versions](https://raw.githubusercontent.com/facebook/facebook-for-woocommerce/refs/heads/main/changelog.txt).

== Terms of Use ==

Your use of this project is governed by [Meta's Terms of Use](https://opensource.fb.com/legal/terms).

== Privacy Policy ==

For information about how Meta collects and uses data, please review [Meta's Privacy Policy](https://opensource.fb.com/legal/privacy).

== Copyright ==

Copyright (c) Meta Platforms, Inc. and affiliates. All Rights Reserved.

Meta for WooCommerce is distributed under the terms of the GNU General Public License v2.0 (or later). See the LICENSE file in the plugin's source repository for the full license text.
