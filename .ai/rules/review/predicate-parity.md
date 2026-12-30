# Review rules: predicate parity

The core question, asked of every diff that adds or changes a customer- or merchant-facing
action: **does the code that performs the action decide it by the same rule as the code that
offered it?** A store hides a control the moment an action stops being allowed, but the
browser still holds the link, the form and the ids. Whatever a template or view model
decided is therefore only advice; the handler is the only place the decision is real.
Defects in this class read as ordinary code, because most of these handlers *do* check
something - it is simply a weaker rule than the view applied.

Not in scope: whether a nonce or capability check is present, and whether the caller owns
the object - `trust-boundaries.md` owns that half, do not duplicate it. This lens is the
*non-authorization* half of the policy: status, gateway support, feature enablement, plan
applicability, item counts, and anything with a monetary consequence. A handler can be
correctly authorized and still let the right customer do something the store had already
decided nobody may do.

## Failure-mode classes

1. **No predicate at the sink.** The view gates the control; the handler validates only
   shape, existence and ownership, then acts. A filterable predicate makes this worse:
   another extension that protects its items through the filter is bypassed too.

2. **The predicate runs, but only on a surface the request can avoid.** The policy exists
   and is enforced on one entry point; a second entry point reaches the same effect
   without passing through it. A rule enforced on `template_redirect` or in a classic form
   handler does not run for a Store API checkout, which is a REST request.

3. **The handler checks a subtly weaker rule than the view.** The most dangerous shape,
   because the code looks like it checks. Compare the predicates term by term, not by
   presence: a handler that re-checks nonce, capability and that the posted plan exists is
   a real-looking set that can still omit every rule with a monetary consequence.

   Compare the **operands** as well as the terms. When the handler acts on a value it
   derives from the request - the plan it picks for an item, the item it resolves from
   an id, the latest cycle it reads - the view's predicate must have been evaluated on
   that derived value, not on a different one. Identical terms on different operands are
   still different rules.

   A **request flag standing in for a validated predicate** is the same defect wearing a
   disguise: `isset( $_GET['...'] )` is not a check, it is the attacker's input.

4. **The inverse, usually introduced by fixing one of the above.** Tightening a handler
   without re-checking the view creates a new disagreement in the opposite direction: the
   control renders and then the action refuses. The store where the new check holds is
   exactly the store that sees the broken UI.

## Contract inventory

The display-gating predicates this plugin is known to have, and the sinks that must agree
with each. Orientation, not an exhaustive list - verify against source, and add to this
list whenever a diff introduces a predicate a view consults.

- **Customer cancellation.** Compare `Lifecycle\CustomerActionRules::can_cancel()` in
  `CustomerPortal\ViewModel`, the `cancel` action's `is_available` callback in
  `Lifecycle\CustomerActions` and the locked check in `Cancellation::process_cancellation()`.
  Customers can cancel Active, Suspended and Past due subscriptions. Check that the
  confirmation and the operation use `Cancellation::needs_immediate_cancellation()`
  and that the operation decides timing from the locked contract and latest cycle.
- **Payment notice and link.** Compare `CustomerPortal\EngineDataProvider` with
  `CustomerPortal\ViewModel`. The notice requires Past due and an outstanding latest
  cycle under `Cycles::needs_payment()`. A Processing cycle shows payment in progress
  without a pay link. For a link, `Cycles::get_payable_order()` must also return an
  order for the same customer that still passes `WC_Order::needs_payment()`.
- `Plans\ProductPlanResolver::get_plans_for_product()` - which plans a product offers.
  Views: `ProductPage\PlanPicker` and `ProductPage\VariationPlanData`. Sinks:
  `is_plan_applicable_to_product()` in `Cart\AddToCart` (add-to-cart validation and
  cart item data).
- **Plan terms shown and charged.** The cart item keeps a copy of the plan's terms
  (`Plans\PlanSnapshot`). Views: `Cart\CartItemDisplay`, `Cart\CartItemPlanPrice` and
  `Cart\Blocks\StoreApiExtension` read only that copy; `Checkout\PlanTermsCheck::render_hash_fields()`
  and the Store API `terms_hash` record what the page showed. Sinks:
  `refuse_classic_checkout()` and `refuse_store_api_checkout()` in `Checkout\PlanTermsCheck`
  compare the copy and the shown hash with the current plan, and `Checkout\OrderItemPlan` saves
  the copy on the order line, the only terms `Checkout\ContractCreationHandler` reads. The order
  payment page charges the order's saved terms and is not checked.
- **Agreement checkbox.** Views: `Checkout\ClassicTermsAgreement` and
  `Checkout\Blocks\TermsAgreementBlock` show it when `TermsAgreement\AgreementCheckboxSetting::is_enabled()`
  and the cart has a subscription. Sinks: `refuse_classic_checkout()` and `refuse_store_api_checkout()`
  in `Checkout\AgreementCheck`. They deliberately do not repeat the views' rule: they go by what the
  page sent (`_wcsl_agreement_checkbox`, or `checkbox_checked` in the Store API) and refuse only "shown
  and not ticked". A missing value is accepted, because the page did not show the checkbox: a hidden
  block, or a theme's older template. Reading the setting there would refuse those orders.
- **Merchant actions.** Trace `Admin\SubscriptionsListTable` and `Admin\MetaBoxes\Actions`
  through `Admin\RowActionController`. Both screens take their controls from the
  `Admin\PageController::get_*_form()` methods.
  Compare `get_cancel_form()` with `Lifecycle\Cancellation::can_cancel()` and the admin
  path in `Cancellation::cancel()`.
  Compare `get_suspend_form()` with the locked check in `Lifecycle\Suspension::suspend()`:
  both use `Suspension::can_suspend()`, which allows Active only. A repeated suspend
  returns the Suspended subscription and records nothing. Suspend and immediate cancel
  both use `Cancellation::cancel_unpaid_cycle()` to cancel an order that can still be paid.
  For Renew now, `Admin\PageController::get_renewal_form()` and
  `Lifecycle\Renewal\RenewalProcessor::renew_now()` must apply `can_renew_now()` to the
  latest cycle. Under the lock, check that the submitted contract status, cycle ID,
  cycle status and next manual attempt still match. A repeated submission must fail
  even if the previous charge left both statuses unchanged.

## Surfaces a policy has to hold on

For each predicate the diff touches, state which of these reach the same effect, and check
the ones that do:

classic POST, `admin-post.php` and `wp_loaded` form handlers; `wp_ajax_*` and `wc_ajax_*`;
the Store API and Blocks (cart routes, `woocommerce_store_api_validate_cart_item`, checkout);
the engine's REST routes this plugin registers behaviour on (the contract action endpoint)
and this plugin's own REST routes; cart session restore, which replays data written when the
policy may have been different; and checkout (classic and Blocks) and the order and contract
creation paths that run after it.

## Do not flag

- A view-only predicate whose entire purpose is presentation (ordering, labels, empty
  states) with no action behind it.
- A handler that reaches the same decision by a different route, where the route is
  demonstrably equivalent - name the equivalence rather than the difference.
- A missing capability or nonce check. That is a `trust-boundaries.md` finding; report it
  there, once.

## Method

For every action the diff adds or changes, find the template, view model or JS view that
offers it, list the predicates that view applies, and compare them term by term with what
the sink applies. Then:

1. **Enumerate every caller of the predicate**, not just the ones a report or the diff
   names; grep for them.
2. **Diff an extracted predicate against the inline rule it replaced.** A fix that hoists
   a condition into a named method must reproduce it exactly, null and empty-array
   short-circuits included, or the bypass survives in narrowed form.
3. **Revert the fix and confirm the negative test fails.** A test that passes with the
   method body deleted, or that passed before the fix, proves nothing.

A finding must name the predicate, the view that applies it, the sink that does not, and
the request a customer or merchant sends to reach the effect. Without those four it is
speculation; drop it.
