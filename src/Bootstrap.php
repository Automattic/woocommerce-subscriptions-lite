<?php
/**
 * Package bootstrap for WooCommerce Subscriptions Lite.
 *
 * @package Automattic\WooCommerce\SubscriptionsLite
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\SubscriptionsLite;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the Lite feature modules into WordPress and WooCommerce.
 *
 * The wrapper plugin calls {@see self::init()} once the engine has resolved at
 * runtime. Each feature module is a small registration site that binds its own
 * hooks; this class only orchestrates which modules load. Its `$initialized`
 * guard is the single idempotency gate: modules register unconditionally and
 * rely on init() running once.
 */
final class Bootstrap {

	/**
	 * Guards against double-initialization if `init()` is called more than once.
	 *
	 * @var bool
	 */
	private static $initialized = false;

	/**
	 * Boot the Lite feature modules.
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( self::$initialized ) {
			return;
		}
		self::$initialized = true;

		// Boot the subscriptions engine. The engine is consumed as a bundled
		// composer package; while it is not yet part of WooCommerce core, the
		// consumer is responsible for initializing it (the engine's own
		// Package::init wires its integration layer - storage, schema, services).
		// Guarded so Lite degrades gracefully if the engine class is unavailable.
		if ( class_exists( \Automattic\WooCommerce\SubscriptionsEngine\Package::class ) ) {
			\Automattic\WooCommerce\SubscriptionsEngine\Package::init();

			// Declare Lite as a consumer of the engine with its due handler. Lite renews its
			// own contracts; the engine's due scan only notifies the owner when a contract is
			// due. Registered on every load so the handler is present for the scan's own
			// scheduled request, not just interactive ones.
			\Automattic\WooCommerce\SubscriptionsEngine\Integration\Ownership\ConsumerRegistry::register(
				Package::EXTENSION_SLUG,
				[ 'contract_due_handler' => [ new Lifecycle\ContractDueHandler(), 'handle' ] ]
			);
		}

		// Product detail page: the plan picker on the add-to-cart form and the
		// per-variation plan prices in variation payloads. Both register
		// unconditionally - variation payloads are also assembled in admin
		// contexts (product previews).
		ProductPage\PlanPicker::register();
		ProductPage\VariationPlanData::register();

		// Add-to-cart buttons in lists and in the product form of a product sold only on plans.
		ProductPage\AddToCartButton::register();

		// Product lists and other price HTML: a simple product with plans shows its plan prices,
		// except where a supported container product renders its items (ContainerProducts).
		ProductPage\CatalogPrice::register();
		// The product's own page: the price under a simple product's name, marked for the picker.
		ProductPage\ProductPagePrice::register();
		Compatibility\ContainerProducts::register();

		// Cart: add products on the chosen plan, price and show them on its terms, refuse a
		// line without a valid plan and a subscription next to anything else, and update lines
		// whose plan changed.
		Cart\AddToCart::register();
		Cart\CartItemPlanPrice::register();
		Cart\CartItemDisplay::register();
		Cart\ClassicRecurringTotals::register();
		Cart\CartItemValidation::register();
		Cart\SubscriptionAloneValidation::register();
		Cart\OutdatedPlanTerms::register();

		// Pricing: validate Lite's pricing terms on plan writes through
		// the engine's plans REST route (REST requests are not is_admin()).
		Pricing\PlanWriteValidation::register();

		// Plans: the REST routes the plans manager uses, one that saves Lite's
		// plan display order and one that lists the products a plan delete takes
		// off sale (REST requests are not is_admin()).
		Plans\PlanOrderController::register();
		Plans\OffSaleProductsController::register();

		// Cart/Checkout Blocks: expose per-item plan data on core's Store API and
		// enqueue the checkout filters (frequency suffix + "Total due today"), and add the
		// subscription terms to the Checkout block.
		Cart\Blocks\StoreApiExtension::register();
		Cart\Blocks\Integration::register();
		Checkout\Blocks\TermsAgreementBlock::register();

		// Checkout: refuse an order on terms that changed since the page showed them, and save
		// the terms on the order line.
		Checkout\PlanTermsCheck::register();
		Checkout\OrderItemPlan::register();

		// Checkout: say on the classic page why a cart with a subscription cannot be checked out.
		Checkout\CartErrorNotices::register();

		// Checkout: on payment, turn the order into a subscription contract through
		// the engine's contracts facade; require an account for subscription carts;
		// tell gateways when a checkout must leave a reusable payment method; show
		// the new subscription on the order-received page; and show the subscription terms above
		// the order button of the classic checkout.
		Checkout\ContractCreationHandler::register();
		Checkout\AccountRequirement::register();
		Checkout\PaymentRequirement::register();
		Checkout\OrderReceived::register();
		Checkout\ClassicTermsAgreement::register();

		// Checkout: the recurring totals of the classic checkout page.
		Checkout\ClassicRecurringTotals::register();

		// Renewal: settle Lite renewal orders from their status. Gateways report charge
		// outcomes from any request (Action Scheduler, webhooks), so this registers on
		// every request.
		Lifecycle\Renewal\Settlement::register();

		// Lifecycle: the retry of an operation cut short, run by Action Scheduler.
		Lifecycle\PendingOperations::register();

		// Payment: refuse to pay a renewal order that no longer bills its subscription, on the
		// order payment page and through the Store API.
		Lifecycle\Renewal\RenewalOrderPaymentValidation::register();

		// History: note when an Action Scheduler action runs, to tell the system's entries from a user's.
		Lifecycle\History::register();

		// My Account renders subscriptions and posts cancellations to the engine.
		CustomerPortal\Endpoints::register();
		CustomerPortal\Assets::register();
		CustomerPortal\OrderAgainButton::register();
		Lifecycle\CustomerActions::register();

		// Privacy: the subscription erasure setting (also read by WooCommerce's settings REST
		// route), the suggested privacy policy text, and the personal data exporter and eraser.
		Privacy\ErasureSetting::register();
		Privacy\PolicyContent::register();
		Privacy\Exporter::register();
		Privacy\Eraser::register();

		// Settings: the form of the settings page and the REST route of its record. WordPress
		// serves the form over REST too, and REST requests are not is_admin().
		Settings\SettingsForm::register();
		Settings\SettingsController::register();

		// Admin (back office only): the WooCommerce > Subscriptions list + detail
		// page, its Renew now / Suspend / Cancel handlers (Lite's renewal, suspension
		// and cancel flows) and its add-note handler.
		// Front-end requests never need this.
		if ( is_admin() ) {
			Admin\PageController::register();
			Admin\RowActionController::register();
			Admin\NoteController::register();

			// The settings page (plans manager) and the WooCommerce settings tab leading to it.
			Admin\SettingsPage::register();

			// Product edit screen: the Subscriptions product-data tab writing
			// Lite-owned plan applicability, validated against the engine's
			// plans catalog.
			Admin\ProductPlansPanel::register();

			// Warning on WooCommerce screens when no enabled gateway can renew.
			Admin\RenewalGatewayNotice::register();
		}

		// Email: contract and renewal notifications.
		// TODO: Email module - register once the email widening slice lands.
	}
}
