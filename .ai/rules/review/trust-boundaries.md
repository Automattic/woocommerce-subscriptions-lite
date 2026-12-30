# Review rules: trust boundaries

The core question, asked of every request handler and every stored value the diff touches:
**what does this code trust, and has it proven the caller may act?** Two halves. A value is
trusted when the code treats it as its declared type or as safe to execute; a caller is
authorized when the code has proven they may act on *the specific object this request names*.
Defects in this class read as ordinary code: the check is present, it is simply answering a
different question than the one that matters.

Not in scope: sanitization, escaping, output encoding, and value-level SQL injection - the
generic security reviewer owns those, do not duplicate them. Whether a nonce is present at
all is theirs too; what is yours is whether a nonce that *is* present is being asked to do a
job it cannot do. Nor anything a static analysis tool or CI gate proves mechanically. When a
diff creates a gap a deterministic gate should own, flag the missing gate once as a finding
rather than hand-checking instances.

## Failure-mode classes

1. **Deserializing stored data.** `unserialize()` / `maybe_unserialize()` turns a string into
   an object, and object construction is code execution. Safety is never a property of the
   call; it is a property of the column. Two questions, and decoding is correct only when both
   answers line up: does the *write* path to this storage location serialize, and has the
   value already been decoded before it reaches here? A column written as plain text and read
   with `maybe_unserialize()` hands an attacker-typed string straight to the object
   constructor. Storage mode moves both answers: a `postmeta` column read raw through `$wpdb`
   is encoded because the meta API serialized it on the way in, while HPOS order and address
   columns are plain text on both sides. For a diff that changes where a value is read from,
   or that adds a path running under both HPOS and posts storage, answer both questions for
   every value. Prefer JSON for payloads this plugin stores itself.

2. **A nonce standing in for a capability.** These answer different questions. A nonce proves
   the request came from a particular logged-in user's browser; `current_user_can( $cap,
   $object_id )` proves that user may act on the object the request named. A nonce whose
   action string is shared or global (`bulk-posts`, a fixed action with no object id in it) is
   not object-specific and cannot carry authorization for an id the request supplied. Any
   handler that reads an object id from `$_GET` / `$_POST` and acts on it needs a capability
   check that covers *that id*, whatever nonce it already verified.

3. **Authorization missing, or scoped to the wrong thing.** Five shapes, one detection
   procedure - name the object acted on, name the check, see whether they match in both id
   and type:
   - No check at all: the handler validates shape and existence, then acts.
   - The check names a different object than the code touches. A bulk handler that authorizes
     the *screen* still needs a per-object check inside the loop, as WordPress core does in
     its own.
   - The request chooses the write target. An authorized caller reaching state outside the
     object they were authorized for is escalation, not editing: iterate the allowlist the
     trusted side declares and take values from the request, never iterate the request's keys.
   - The check is broader than the gate on the thing acted on. Where a diff gates an action on
     one capability and the state it changes is displayed, or owned, under a stricter one, the
     difference is the defect: a role that can never see the thing can still change it, and the
     people who can see it get no signal that it changed. Compare the two gates directly instead
     of reasoning that the privileged role holds both capabilities anyway. Matching the
     capability WooCommerce core or a sibling handler uses is not the argument either - core's
     gate is symmetric with core's own display, and this one has to be symmetric with this one.
   - The check proves who may act, never what the object is. `wc_get_order()` resolves any
     order type the store registers, and a contract id, an order id and a plan id are all
     plain integers. Authorizing a request-supplied id proves the caller may act on it; it does
     not prove the object is the kind the rest of the handler assumes. Where the code goes on
     to treat it as one type - linking it, reading a field only that type has, handing it to a
     typed callee - the type needs a check of its own. The same goes for ownership between
     extensions: a contract another extension owns (`extension_slug`) is not this plugin's to
     act on, whoever the caller is.

4. **A secret token used as the authorization control.** Legitimate where it must be - guest
   order-pay has no logged-in user to check - but then the token *is* the gate: compare it
   with `hash_equals()`, verify it before any side effect or hook fires so listeners never
   receive an unverified object, and pair it with the state check that bounds what the token
   permits. A token verified after the object has already been handed to `do_action()` is not
   a gate.

   **A token authorizes exactly the object it belongs to, and nothing else in the request.** A
   valid key for order A is not proof of anything about contract B, an item id, a product id,
   or any other id the same request happens to carry. Every id the handler acts on needs its
   own proof, whether that is a second token, a capability check, or a derivation from the
   verified object itself (an item id read *from* order A is bound; an item id read from
   `$_GET` is not). Carrying one verified id's authority across to a second, request-supplied
   id is the IDOR shape, and it reads as ordinary code because a real check did run.

5. **Request values reaching SQL identifiers.** `$wpdb->prepare()` binds values; it cannot
   bind a table name, a column, or an `ORDER BY` direction. Anything from the request that
   lands in one of those positions has to be normalized to a literal from a fixed allowlist,
   not escaped. The same holds for list-table `orderby` / `order` parameters passed on to a
   query API.

6. **Unauthorized indistinguishable from not-found.** Distinct branches or messages for "this
   object does not exist" and "this object is not yours" confirm existence to anyone who can
   guess an id. Where a handler already has a not-found path, the unauthorized case should
   reuse it.

7. **Privilege drift in shared code.** A diff does not have to touch a handler to break that
   handler's gate. When a method reachable from a request handler is changed to do more -
   touch another object, write a new field, call a more powerful API - the privilege that
   operation now deserves can rise above the check still sitting at the entry point, and
   nothing in the diff looks wrong because the gate was never edited. A customer-reachable
   lifecycle action whose shared callee grows a merchant-level operation is an open door.
   Detection runs the opposite way from every class above: start at the changed code, walk
   outward to each entry point that can reach it, and ask whether the gate that entry point
   applies still matches what the code does now. Shared helpers reused by handlers at
   different privilege levels (the customer portal and the admin screens both reach the
   `Lifecycle\` operations) are where this concentrates.

These are examples of the shapes this lens looks for, not a checklist to run down. A defect
that fits none of them but answers the core question badly is still a defect; report it.

## Contract inventory

Orientation, not an exhaustive list - verify against the source rather than trusting this to
be current.

- **Merchant surfaces** are gated on `manage_woocommerce`: the admin subscription pages and
  their row actions and notes (`Admin\PageController`, `Admin\RowActionController`,
  `Admin\NoteController`), the product plans panel (`Admin\ProductPlansPanel`), the settings
  page (`Admin\SettingsPage`), its record's REST route (`Settings\SettingsController`), which
  saves the texts shoppers read (`TermsAgreement\TermsAgreementTexts`) and whether they must tick a
  checkbox (`TermsAgreement\AgreementCheckboxSetting`), and the plan order REST route
  (`Plans\PlanOrderController`).
  Admin row actions and notes also verify a per-contract nonce. For Renew now,
  `PageController::get_renewal_nonce_action()` binds `contract_id`, `expected_status`,
  `expected_cycle_id`, `expected_cycle_status` and `expected_attempt`. Check that
  `RowActionController::renew_now_request()` verifies the same values it passes on.
- **Customer cancellation** is the only action `Lifecycle\CustomerActions` registers on
  the engine's contract action endpoint. It requires `manage_subscription_contract`
  on that contract. Reads use `read_subscription_contract`. On `map_meta_cap`,
  `CustomerActions::restrict_customer_visibility()` requires `manage_woocommerce` for
  both capabilities on Lite contracts hidden by `Contracts\CustomerVisibility`.
  Check that other extensions' contracts are unaffected and that
  `Cancellation::process_cancellation()` rechecks customer access under the lock.
- **Customer portal reads** go through `CustomerPortal\EngineDataProvider`, which uses the
  engine's ownership-checked `Contracts::get_for_customer()` / `list_for_customer()`;
  `CustomerPortal\Endpoints` renders the same not-found template for an unknown id and for
  another customer's contract (class 6 done right). Before exposing a renewal payment
  URL, verify that the latest cycle's order belongs to the subscription's customer.

## Do not flag

- `maybe_unserialize()` on a `postmeta` or `usermeta` column read raw through `$wpdb`, where
  the meta API serialized on write. This is not a blanket pass for raw `$wpdb` reads, and
  "it came from the database" is not the argument. Confirm the write path to that specific
  column encodes; where it does not, class 1 applies.
- A second capability check per field on an admin screen whose handler is already gated by a
  class-level check on the same object.
- A diff that only narrows a path. A guard added in front of a security-relevant function is
  not a skipped check unless a request can force the guard's condition true - name that
  request or drop the finding.
- Reach that falls within a role's intended scope. Shop Manager legitimately holds broad order
  and subscription capabilities; a finding needs an effect outside that scope (writing
  options, touching another user's account, changing a role), not merely a powerful one.
- Anything whose only harm requires an administrator to act against their own store.

## Method

Two passes, running in opposite directions. Both are analysis, not output.

**Inward, from each request handler the diff adds or changes.** Work out four things: the
entry point and the lowest-privileged role that can reach it (unauthenticated, any logged-in
customer, Contributor, Shop Manager, Administrator); every object it acts on and where each of
those ids comes from; the check that proves the caller may act on *each* id, separately; and,
for each value it treats as typed or structured, which column that value was read from and
whether the write path to that column encodes.

**Outward, from changed code that is not itself a handler.** Most diffs never touch a request
handler. For each changed function or method, find the entry points that can reach it, then
ask whether what the code now does still fits under the gate each of those entry points
applies. A callee that grew a more powerful operation silently raises the privilege its
callers should have been demanding.

Report only defects. A finding must name the lowest-privileged role that gains an effect it
should not have, and the request that gets it there. A finding without that is speculation;
drop it.
