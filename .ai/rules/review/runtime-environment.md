# Review rules: runtime environment assumptions

The core question: **what does this code assume about the runtime that the development
machine hides?** Production stores differ from dev environments in filesystem
semantics, installed state, timezone behavior, caching layers, and execution context.
Defects in this class are invisible in the diff and only manifest on a store unlike
the one the author used.

Not in scope: anything a static analysis tool or CI check can prove mechanically
(type errors, undefined symbols, coding standards). If a diff creates a gap that a
deterministic gate should own, flag the missing gate once as a finding; do not
hand-verify per instance what a script can prove.

## Failure-mode classes

1. **Untrusted hook inputs.** Values received from WordPress/WooCommerce hooks are
   nullable and untyped unless proven otherwise; third-party plugins pass things core
   never does. Verify what callers actually pass before trusting or tightening a hook
   callback signature. A strictly typed callback (`declare( strict_types=1 )` is the
   norm in `src/`) fatals on the first caller that passes `null` or a string id.
2. **Minimal-state stores.** Every new background, cron, REST, or scheduled-action path
   must survive a pristine site: empty tables, no scheduled actions in the plugin's
   Action Scheduler group, no options set, no plans and zero subscriptions. Queries and
   filters scoped to entities that may not exist must verify existence first.
3. **Time and timezone.** Scheduling anchors must survive DST transitions and scheduler
   drift (next run computed from actual run time, not planned time). Fixed UTC anchors
   combined with local-time window gates silently stop firing. A missed window must be
   a recoverable state. Billing dates are read in the store time zone; a diff that mixes
   a GMT timestamp with a store-local calendar operation (month end, billing day) owes
   the conversion.
4. **Caching layers.** Values read back immediately after a write may be stale under
   persistent object caching; reads through cached helpers may not reflect this
   request's writes. State the cache behavior any read-after-write depends on.
   Persisted derived lines are cached state too: when a diff reuses an order across
   changed pricing inputs (address, tax location, coupons, plan), trace each stored
   line's refresh gate rather than assume recalculating totals rebuilds it. Flag a
   retained line only when a changed input affects its stored amount and no later
   refresh repairs it before save.
5. **Execution contexts.** WP-CLI, cron, Action Scheduler, REST, Store API and webhook
   contexts lack admin-only functions, screen state, and the current-user assumptions
   of wp-admin. Verify that every function reachable from a non-admin context exists
   and behaves there. The assumption also fails in reverse: hook registrations gated
   on a context check (`is_admin()`, `wp_doing_ajax()`, an admin-only class) silently
   miss events that also fire in other contexts. A state change that can happen in
   admin, cron, REST, or CLI needs its handler registered in every context that can
   produce it; REST requests are not `is_admin()`.
   The third direction: a callback written for one context but registered in all of
   them. When a filter on a core predicate (`woocommerce_order_needs_payment`,
   `woocommerce_cart_needs_payment`, `woocommerce_is_purchasable`, ...) returns an
   answer other than the stored truth, every caller of that predicate in every context
   gets the altered answer, including callers core adds later. The guard alone keeps
   it in scope. Check that the guard tests the context the docblock claims (for
   example a Store API request), not a stand-in that other contexts also satisfy (a
   session, a session key, cart contents), and name a context where the stand-in holds
   but the claimed context does not. A diff that relies on such an override as a
   premise owes the same check.
6. **Assumption changes behind suppressions.** Suppressions (`phpcs:ignore`,
   `phpcs:disable`, static-analysis baselines) encode assumptions. A diff that changes
   autoloading, class loading, file layout, request handling or analysis config must
   re-justify every existing suppression touching the affected symbols. A
   `NonceVerification` suppression whose comment says "verified right below" is only
   true while the verification stays right below.
7. **Asset load conditions that live outside the render path.** A script, script
   module or style that makes rendered markup work must be enqueued by the code that
   renders that markup, downstream of the renderer's own guards. A
   `wp_enqueue_scripts` gate that restates where the markup will appear is a second
   copy of those conditions, and every store the copy does not model (block themes,
   classic themes, Blocks cart and checkout, guest sessions, quick view modals, AJAX
   containers, template overrides) gets inert markup or a pointless download. When a
   diff adds or patches such a gate, the finding is to move the enqueue into the
   renderer, not to supply the missing condition. The same severing happens silently
   in refactors: a consolidation or handle rename that lifts an enqueue out of its
   render path loads store-wide, and point-of-use callers left behind enqueue a handle
   nothing registers, which is a no-op with no warning.
8. **Installed-state divergence: activation vs. update.** Development machines activate
   the plugin; production stores update it in place, and WordPress fires no activation
   hook on an update. A store that runs this code as a package inside another plugin
   never fires this plugin's activation hook at all. Any state a diff creates only from
   `register_activation_hook()` - an option, a rewrite rule, a seeded scheduled action
   - is therefore absent on those stores, and the feature reading it usually fails
   silently there. State every store needs belongs on a boot-time, version-gated path,
   with the activation hook at most a companion: `CustomerPortal\Endpoints` records a
   rewrite version in an option and reflushes on `init` when it is stale, which is the
   shape to follow.
9. **Persisted flags whose writers disagree.** A stored flag the diff branches on is
   only as reliable as the full set of paths that create the record. Where one
   supported creation path never sets it, the record persists the property's type
   default: present, well-typed and wrong, so `isset`/null guards never fire and that
   whole cohort silently takes the other branch. Before trusting a flag, enumerate its
   creation paths including the ones a dev store never exercises (wp-admin's new-order
   screen, imports, REST, third-party creators), and check whether the value is copied
   onward to derived records (from the parent order to the contract, from the contract
   to each renewal order).
10. **What a save writes is decided by the data store, not by the object.** Reasoning
    that a stale property is safe because it is absent from `get_changes()` is only
    half the question: a WooCommerce data store also writes any property it believes
    has no stored row, and how it answers that differs by storage backend (HPOS order
    tables, posts, compatibility mode with sync). So a diff that saves a whole order
    where the code wrote a single field before, or that holds an object across an
    operation another instance of it can mutate (a payment callback, a renewal), has to
    be checked at the data store and not at the object: which properties does this
    save actually persist, on a store that has only ever used the orders tables? The
    fix shape is to re-read the object rather than reason about which of its stale
    properties will survive.
11. **Script execution order across plugins is store configuration.** A script that
    listens for another plugin's initialization event must attach the listener at
    script execution, not from a jQuery ready or `DOMContentLoaded` callback. Ready
    callbacks run in registration order, so a ready-time listener only catches an event
    the other plugin fires from its own ready callback when this script happened to
    execute first. That order is not ours to hold: WordPress strips `defer`/`async`
    from a classic script as soon as any enqueued blocking script depends on it, so one
    third-party enqueue reorders execution on that store only. Treat any reasoning of
    the form "ours runs first because of its loading strategy" as a finding, including
    when it appears as a code comment justifying a loading strategy.

## Method

For each class: identify where the diff makes the assumption, then describe the
concrete runtime condition that breaks it (which store configuration, which context,
which state). A finding without a concrete triggering condition is speculation; drop it.
