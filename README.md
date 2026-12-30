# WooCommerce Subscriptions Lite

Free subscriptions for WooCommerce: a base package plus a thin wrapper plugin, built on the WooCommerce subscriptions engine package (in development).

> **Status: early development scaffold.** Not functional, no releases. Names, APIs, and repository layout are provisional and will change without notice.

## What this repository will contain

- **The lite package** (`automattic/woocommerce-subscriptions-lite`) - the free subscriptions feature set, consumable as a composer dependency. Lives at the repository root (`composer.json` + `src/`).
- **The WordPress.org plugin** - the same repository root is also the plugin: `woocommerce-subscriptions-lite.php` carries the plugin header and bootstraps the package (the standard "package is also a plugin" layout).

## How renewals work

Lite renews its own subscriptions; the engine only tells it when one is due.

- **Due handler** (`src/Lifecycle/ContractDueHandler.php`): registered with the engine's consumer registry. The engine's recurring due scan takes each due contract's lock and calls it with that lock, and it picks the lifecycle flow the contract needs; today only active subscriptions renew. A handler that fails leaves the lock in place until it expires, so the subscription is not retried while its state is unknown; its due date stays set, so the next scan after that picks it up again.
- **Processor** (`src/Lifecycle/Renewal/RenewalProcessor.php`): runs under the due scan's lock (or its own for Renew now) and holds it through the charge. It appends the next billing cycle, or resumes one an interrupted run left pending, builds the renewal order (`RenewalOrderBuilder`: contract lines, addresses, the origin order's gateway data and tokens) and asks the engine to charge it; an order already paid is settled without a second charge. A subscription several periods behind bills the one period containing now.
- **Settlement** (`src/Lifecycle/Renewal/Settlement.php`) records each order outcome against the cycle it bills. Only the newest renewal changes the subscription. Paying it restores a Past due subscription to Active and schedules the next period. A late payment leaves Suspended, Cancels soon, Cancelled and Expired subscriptions in their existing status and records only the payment date. A payment for a renewal that was cancelled with its order is flagged for a refund instead. An On hold WooCommerce order is awaiting confirmation. Its cycle stays Processing until the gateway reports an outcome.
- **Unpaid renewals** stop scheduled collection and mark an Active subscription Past due. This includes failed charges, orders left pending for payment, orders that could not be built and unpaid orders that were cancelled, trashed or deleted. Customers can pay the current renewal from My Account when WooCommerce offers payment. Lite charges a gateway automatically only when it declares both `subscriptions_engine` and `subscriptions`.
- **Renew now** checks that the subscription status, newest cycle ID and cycle status still match the admin form. A retry bills the same failed cycle or pending renewal order. It can replace a removed order or build a missing one. Each form authorizes one attempt. Lite records the attempt under the subscription lock before processing, so resubmitting the form cannot repeat a charge or bill the next period. If the gateway reports no outcome, check the payment status before reloading the page to retry.
- **Recovery** uses Action Scheduler (`woocommerce_subscriptions_lite_settle_order`) to retry settlement after lock conflicts and to check every charge after the lock expires. This records payments even when the charging request was interrupted. A paid order whose renewal can no longer be billed gets a refund note.
- **Checkout** (`src/Checkout/PaymentRequirement.php`): tells gateways, through the engine's reusable-payment-method query, when a checkout must leave a payment method that can be charged later, and keeps a free first order payable so the method is saved when the subscription renews for a charge.

## Express payment buttons

Apple Pay, Google Pay and similar buttons can complete a subscription purchase on the product page, in the cart and at checkout. Wherever one can, the express payment agreement has to sit beside it (`src/TermsAgreement/`):

- **Two editable texts**, in the "Terms agreement" settings card: the express payment agreement, shown in the cart and at checkout ("By continuing with your payment, you agree to the future charges shown on this page. [cancellation_instructions]"), and the product page express payment agreement, shown while a subscription is selected ("This is a subscription. By continuing with your payment, you agree to be charged the price shown on this page, at the frequency shown, until you cancel. [cancellation_instructions]"). Both take the same placeholders as the other texts except `[order_button]`.
- **Classic cart, classic checkout and product page:** `ExpressAgreementDisplay` prints the agreement at the positions gateways draw their buttons on (`woocommerce_after_add_to_cart_form`, `woocommerce_proceed_to_checkout`, `woocommerce_checkout_before_customer_details`), after them, whenever a subscription is involved and whether or not a gateway drew a button, so no button is left without it. On the product page it follows the plan picker: hidden on the one-time option and until a variable product shows a variation (`state.isAgreementHidden` of the picker's Interactivity API store).
- **Cart and Checkout blocks:** WooCommerce's express payment area has no spot for the agreement, so `Cart\Blocks\ExpressPaymentBlock` leaves the area out of the rendered block for a cart with a subscription, before any button loads. A gateway that draws the agreement with its own buttons can keep the area with the `woocommerce_subscriptions_lite_hide_express_payment_block` filter. The decision is made when the page renders: a subscription removed in the Cart block brings the area back on the next page load.
- **For gateways:** `ExpressPaymentTerms::can_offer_button( $location, $gateway_id )` says whether a button may be drawn at a location (`product`, `cart`, `checkout`, `cart-block`, `checkout-block`): true where Lite prints the agreement, and in the blocks only when the area is not hidden. `ExpressPaymentTerms::for_cart()` gives the cart's subscription terms in one shape, for the buttons or the wallet's own sheet (Apple Pay shows a recurring payment with its management URL): the agreement as HTML and plain text, the recurring total and currency, the period and interval, the first renewal, the end of a fixed-length plan and the URL of the shopper's subscriptions in My account. `ExpressPaymentTerms::for_product( $product )` gives the product page agreement and the management URL; the figures depend on the plan the shopper selects, so they come from the cart.

Not yet: the tick box beside express buttons (with the tick box setting), and the record of an agreement given through an express button.

## Suspension

A store manager can suspend an Active subscription from the subscriptions list or its details page (`src/Lifecycle/Suspension.php`). It takes effect immediately and clears the next payment, so nothing renews. An unpaid renewal is cancelled with its order, so it cannot be paid while the subscription is suspended. Paid periods, the end date and the billing day stay as they are. So does a payment that awaits confirmation (its order is On hold, for example a bank debit): if it is refused later, its order can still be paid.

## Cancellation

Subscribers can cancel Active, Suspended and Past due subscriptions. Only an Active subscription without a payable renewal can be set to end with the current period. Suspended and Past due subscriptions cancel immediately, even without an order. A charge awaiting confirmation is left for settlement.

## Concurrency

Every flow that changes a subscription (suspension, cancellation, checkout creation, renewal, settlement and admin actions) runs under the engine's per-subscription lock (`src/Lifecycle/HeldLocks.php`), reads the subscription after taking it and writes with it. Code reached in the same request (such as settlement during a charge) uses the lock already held. The lifecycle actions (`woocommerce_subscriptions_lite_contract_cancelled`, `_contract_pending_cancellation`, `_renewal_paid`, `_renewal_failed`) fire under that lock, so a listener that writes the subscription passes `HeldLocks::get( $contract_id )` and the owner, `$contract->get_extension_slug()`, to the engine write: an unlocked write is refused while the lock is held, and a non-owner slug throws. A second operation meanwhile is refused instead of overwriting the first: customers (a 409 in My Account) and admins (a notice) both read "Another change to subscription #N is in progress", naming the operation, and can try again shortly. For code calling the flows, a lock held by another operation is an outcome, not an exception: the flow returns a `WP_Error` (`woocommerce_subscriptions_lite_contract_locked`, with the `contract_id` and the holder's `operation`), while a write the engine refuses mid-flow still throws its `ContractLockedException`. Checkout creates each subscription locked from the start under its order's creation key, so a repeated paid signal never creates a second one; a creation cut short leaves a draft that the order's next paid status change, or a resume action (`woocommerce_subscriptions_lite_resume_checkout`) scheduled before the draft is written, activates once its lock has expired. The resume action gives up after three failed runs and leaves a note asking the merchant to check the order.

## History

Lite records what happens to a subscription in the engine's contract history (`src/Lifecycle/History.php`): `created`, `past-due` (with the cycle and a `reason` of `renewal-failed` or `awaiting-payment`), `reactivated` (with the cycle whose payment restored Active), `suspended` (with the `next_payment_gmt` it cleared), `cancelled`, `cancellation-scheduled` (with its `end_gmt`), `renewal-paid` and `renewal-failed` (with the cycle, and the failed `order_id`), `note` (a store manager's free-text note from the History box on the subscription's admin page, payload `text`, stored as typed and escaped wherever it is shown), and `personal-data-removed` (written by a privacy erasure, which deletes every earlier entry, payload `source`: `erasure-request`). Every entry's payload names its `actor`: a `role` (`customer`, `merchant` or `system`) and a `user_id`. A store manager acting in wp-admin is the `merchant`, even on their own subscription; elsewhere the subscription's customer is the `customer`. Renewals, settlement and anything run in the background (WP-Cron or any Action Scheduler action, also one run by hand from Tools > Scheduled Actions) are recorded as `system` with no user id, whatever user the run carries. An entry is written after the change it describes, with the flow's lock, and before the flow's action fires, so a listener can read it; a note is written without a lock, so a running renewal never blocks it, and fires no action; a repeated suspension or cancellation, or a failure while already past due, adds no new status entry. Renewal entries carry a creation key, so a settlement delivered again records each outcome once; a renewal order numbers its failure attempts in order meta (`_wcsl_renewal_failures`; a number can be skipped, never reused), so a failed renewal retried with Renew now that fails again gets a second entry. A history write that fails is logged and never fails the flow. The privacy export and erasure cover history entries (see Privacy).

## Privacy

Lite adds its subscriptions to WordPress's personal data tools (Tools > Export Personal Data and Erase Personal Data), in `src/Privacy/`. Both find the subscriptions of the account whose email the request names, and every subscription whose billing email is that email (compared by the database collation: on default installs trimmed, and without regard to case or accents), as WooCommerce Subscriptions does. That covers guest subscriptions, subscriptions whose account was deleted and another account's subscriptions billed to the email; a shipping email alone does not count. A subscription found both ways is handled once.

- **Export** (`Exporter.php`): one "Subscriptions" item per subscription, in every status: number, status, dates, recurring total, items, every stored address field (each address formatted by WooCommerce, with the country always shown, plus the email, phone and any field the country's address format leaves out) and payment method title. A "Subscription history" item per subscription lists each history entry with its date and label, marked "by you" for the requester's own actions as the customer; a store manager's note is listed without its text.
- **Erase** (`Eraser.php`): only when "Remove personal data from subscriptions" is on under WooCommerce > Settings > Accounts and Privacy (off by default; the same option WooCommerce Subscriptions uses). A running subscription is cancelled first, through the same cancellation as a merchant cancel. Then its history is deleted and replaced by one `personal-data-removed` entry recorded as the merchant, with the user who ran the erasure, whatever their own link to the subscription (each deletion is logged with the subscription number and entry count), its addresses are anonymised in place (the billing address last, since its email is what finds the subscription), its saved payment method reference and payment method title are cleared, and its customer link is cleared: in the same write for a subscription found by its billing email, in a final write for one of the requester's own account. Until its personal data is gone, the subscription stays findable by one of the two lookups. Items, totals, dates, billing cycles and order references are kept. Each subscription is erased under its lock; one that fails or is locked is reported, and running the erasure again completes it. With the option off, every subscription is kept and reported as retained.
- **Saved payment methods**: WooCommerce's own eraser deletes the customer's saved payment methods on every erasure request, whatever this option says. A subscription kept by the request can then no longer renew automatically, which the retained message, the setting's tip and the suggested privacy policy text say.
- **Differences from WooCommerce Subscriptions**: the export also includes the status, schedule dates, shipping contact details and payment method title, and leaves out the created date, IP address and browser user agent, which a subscription here does not store; the export also lists the subscription history (without note text); the erasure also clears the saved payment method reference and payment method title; there is no bulk "remove personal data" action, no timed removal of ended subscriptions' data, and no hooks around the erasure (another plugin registers its own WordPress exporter and eraser).
- **Deleting the plugin** keeps subscription data in the database. The export and erasure tools then no longer include it; reinstalling Lite restores them.

## Development

The engine dependency resolves through a composer path repository expecting the
[WooCommerce monorepo](https://github.com/woocommerce/woocommerce) checked out
as a sibling directory (`../woocommerce`) - a sparse checkout of
`packages/php/woocommerce-subscriptions-engine` is enough:

```sh
git clone --depth 1 --filter=blob:none --sparse https://github.com/woocommerce/woocommerce.git ../woocommerce
git -C ../woocommerce sparse-checkout set packages/php/woocommerce-subscriptions-engine
composer install
npm install
```

CI checks Lite against the engine on the monorepo `trunk`. A pull request that
needs an engine change not merged yet names the monorepo branch on a line of its
own in the pull request description, and CI and the Playground build use that
branch instead (editing the description re-runs them):

```
Engine-Ref: some-engine-branch
```

While the line names a branch other than `trunk`, CI's "Engine ref" check fails
unless the pull request is a draft. Keep the pull request a draft until the engine
change is on `trunk`, then remove the line and mark it ready: CI then checks it
against `trunk`.

## Testing

Tests run against a real WordPress + WooCommerce inside
[wp-env](https://www.npmjs.com/package/@wordpress/env) (Docker required):

```sh
npm run env:start        # once: boots the WordPress test environment
composer test            # the integration suite inside the tests environment
composer lint            # PHP coding standards
npm run lint:js          # JS
npm run lint:css         # SCSS
npm run test:js          # JS unit tests (Jest)
```

The suite bootstrap installs WooCommerce and the engine schema once, and
`WP_UnitTestCase` wraps each test in a rolled-back transaction. Tests seed
contracts through the production checkout path (a real order through
`ContractCreationHandler::create_contract()`) and assert observable behavior - rendered markup, facade
reads, hook effects - not implementation internals.

## License

GPLv3 or later. See [LICENSE](LICENSE).

## Contributing

The project is at the scaffolding stage; issues and pull requests may not receive prompt attention yet. Please check back once the first functional milestone lands.
