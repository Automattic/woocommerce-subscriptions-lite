# Review rules: reuse, naming, and class boundaries

Applies to: all PHP/JS diffs adding new functions, classes, or helpers.
Channel: advisory (findings are non-blocking by design; lower precision is tolerated here
so this lens may speak up freely without eroding the blocking channel's credibility).

1. **Before accepting any new helper/utility:** search for an existing equivalent in
   (a) this codebase (`git grep` under `src/`, `client/` and `src/js/`, especially
   `Utilities\`, `Pricing\` and the lifecycle classes),
   (b) the subscriptions engine's public `Api\` facades, which this plugin consumes
   instead of re-implementing storage or contract rules,
   (c) WooCommerce core and WordPress core (`wc_*`, `wp_*` helpers, Action Scheduler as
   bundled with WooCommerce),
   (d) the `composer.json` / `package.json` dependency trees (`@wordpress/*` packages).
2. **Naming precedents:** PHP is PSR-4 under `Automattic\WooCommerce\SubscriptionsLite\`
   from `src/`, one folder per domain (`Lifecycle\`, `Pricing\`, `Plans\`, `Cart\`,
   `Checkout\`, `CustomerPortal\`, `Admin\`). Hook, option, handle and meta-key prefixes
   follow the "Naming: prefixes by role" section of `AGENTS.md`. New code follows the
   folder it lives in; flag mixtures and a prefix used outside its role.
3. **Class responsibility:** a class that both decides and does (policy + IO), or that
   reaches across module boundaries for data it could receive as input, gets a boundary
   note. Flag classes accumulating responsibilities (a change to one feature forcing
   edits to unrelated methods is the tell). Suggest the seam, do not demand rewrites of
   working code.
4. **Mixed abstraction levels in one method:** a method that interleaves high-level
   orchestration (what happens) with low-level mechanics (queries, string assembly, array
   plumbing) hides its intent and resists reuse. Suggest extracting the low-level steps
   into named private methods so the method reads at one level.
5. **Obvious DRY violations:** the same logic repeated within the diff, or the diff
   copy-pasting a block that already exists in the codebase, gets a note naming both
   locations and the shared shape worth extracting. Two occurrences with a named pair
   is enough for an advisory note; do not wait for a third.
6. **YAGNI, especially on extension surface:** new hooks/filters, public methods,
   settings, or parameters introduced without an explicit ask or a named consumer are
   speculative API. Public extension points are maintained nearly forever once
   released; a hook nobody requested is a permanent liability, not a courtesy. Flag any
   new extension point whose need is not stated in the PR; suggest shipping without it
   until a real consumer appears.
7. **Duplication across PHP and JS** (validation rules and limits, format strings,
   option lists) is a drift risk worth one advisory note with the file pair named.
8. **Side effects hidden in condition expressions:** a command call (a function that
   writes state, takes or releases a lock, schedules an action or performs IO) embedded
   directly in an `if`/`while` condition reads as a query and buries the action. Assign
   the result to a named variable, then branch on the variable - the action stays
   visible and the condition states what is being checked. Pure boolean queries are
   fine inline.
