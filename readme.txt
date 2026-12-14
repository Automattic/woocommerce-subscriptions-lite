=== WooCommerce Subscriptions Lite ===
Contributors: automattic
Tags: subscriptions, recurring payments, woocommerce
Requires at least: 6.9
Requires PHP: 7.4
Stable tag: 0.0.1-dev
License: GPLv3 or later

Sell products on recurring plans and let customers manage their subscriptions in My Account.

== Description ==

This local beta build uses WooCommerce for products, checkout, orders, tax, shipping and email delivery. Create plans under WooCommerce > Settings > Subscriptions and assign them to simple or variable products. Customers can buy once or choose a recurring plan, depending on the product's settings. Each subscription keeps the terms agreed at purchase.

Store managers can manage renewals and review payment history under WooCommerce > Subscriptions. Customers can manage payment details and addresses in My Account. Each customer can cancel. Optional settings let customers pause or skip eligible renewals. Review the reminder lead times and checkout text for the places where your customers live.

== Installation ==

1. Install WooCommerce and activate it.
2. Install and activate the Subscriptions Lite ZIP. The engine is bundled.
3. For this local beta, enable the bundled Dummy Gateway to simulate saved cards, wallet payments, asynchronous debits and declines.
4. Create a storewide plan and enable it on a product. Use WooCommerce's normal checkout to subscribe.

== Data and usage tracking ==

Subscriptions retain customer details, payment references, accepted terms, billing cycles and event history. WooCommerce handles orders. The WordPress exporter includes subscription data. The Accounts and Privacy erasure option anonymizes ended subscriptions. Cancel running subscriptions before erasing their data.

Lite contributes aggregate usage data only when the store opts into WooCommerce usage tracking. It reports catalogue and subscription counts, statuses, gateways, first and latest subscription dates, aggregate renewal and lifecycle events, numeric and boolean settings, order counts and totals per currency, and Pro coexistence. Subscriber names, addresses and payment details are excluded.

Deactivating Lite stops its renewals. On reactivation, subscriptions that missed a due payment are suspended for merchant review. Uninstall preserves the data unless the WooCommerce WC_REMOVE_ALL_DATA configuration switch is enabled. Orders stay in WooCommerce.

== Compatibility ==

Existing Lite subscriptions stay in Lite if WooCommerce Subscriptions Pro is installed. Pro handles new sales while active. The two plugins currently manage their own contracts separately.
