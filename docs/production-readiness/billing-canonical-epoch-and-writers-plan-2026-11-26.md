# Canonical epoch and coordinated-writer plan and implementation status

This records the approved design and its pre-change inventory. The canonical/model/query, coordinated financial/admin/checkout/deletion and owned continuation candidates are now implemented and fake-tested; see [current recovery operations](../billing-durable-recovery.md) and the [dated implementation evidence](billing-durable-implementation-progress-2026-11-25.md). Durable activation remains OFF. No production/provider observation or financial mutation occurred in this task.

## Pre-change verified readers and writers (historical inventory)

- Cashier Subscription methods valid/active/ended/onTrial/hasExpiredTrial/onGracePeriod and SQL scopes active/canceled/notCanceled/ended/onTrial/expiredTrial/notOnTrial/onGracePeriod/notOnGracePeriod read ends_at/trial_ends_at. User subscriptions() orders created_at descending; subscriptionTier, AuthUserResource and user capabilities use these results.
- Durable BillingProjectionWriter writes subscription/items and fresh derived roles, with a successful attempt and before/after audit. It currently refuses an unrepresentable legacy naive date.
- WebhookController supported triggers admit only when durable mode is ON; OFF and unsupported inherited handlers remain legacy writers.
- Admin SubscriptionController sync/syncAll directly invoke Stripe then save status/price/quantity/trial/ends and roles. syncAll is unbounded get() with per-row remote calls.
- Subscription SubscriptionController cancel/resume call vendor remote+local methods. Vendor cancel sets cancel_at_period_end, then local status/end (trial or maximum item period). Resume validates grace, updates remote cancel_at_period_end=false and trial_end, then clears local end.
- CheckoutController paid-user path calls swapAndInvoice, which has real invoice/payment semantics and local item/status writes; success() syncs roles based on local state. New checkout creates external hosted checkout; BillingPortal external changes arrive later through webhook.
- Manage passes ends_at as current_period_end and derives cancel_at_period_end from non-null end; this is inaccurate for ordinary active subscriptions and scheduled cancellation distinctions. Admin resource formats ambiguous naive dates without offsets.

## A. Canonical epoch projection

Add nullable canonical epoch fields to operational subscriptions (next migration filename coordinated after engine freeze): billing_trial_end_epoch, billing_end_epoch, billing_current_period_end_epoch, billing_created_epoch, billing_cancel_at_period_end and billing_projection_attempt_id (restrictive FK to immutable successful reconciliation history). A non-null projection marker distinguishes authoritative null from legacy unknown. Do not backfill/guess epochs from old SQL strings. Only an explicitly validated authoritative observation writes this marker and exact epochs, in the existing customer/user/subscription/items/role/receipt transaction. Record all before/after canonical and legacy mirror fields.

Register an application Cashier Subscription subclass centrally, retaining existing vendor base-class compatibility. Canonical rows expose trial/end dates from epochs; absent-marker rows preserve their original casts/semantics. Override every affected Cashier SQL date scope using marker-aware branches: epoch comparison for canonical rows, unchanged legacy SQL for legacy rows. Prove grouped OR predicates cannot widen other filters. Keep vendor status/proration/trial/deactivation policy unchanged.

Default-subscription ordering needs an explicit canonical strategy: do not SQL-convert ambiguous historical local strings. Before deriving a canonical tier, observe the bounded relevant default-subscription inventory or retain attention when an unobserved candidate could change selection. Canonical provider-created epochs establish chronology; equal-second conflicting candidates require explicit policy/attention, not invented ID ordering. Audit ordering readers beyond User subscriptions() (admin eager latest() and resource first()). Existing legacy-only collections retain legacy behavior.

Manage uses stored canonical complete maximum-item current-period end when known, separate cancellation_end, actual cancel_at_period_end, and observed timestamp/provenance. When unknown, label billing/cancellation date unavailable; do not fetch or invent a renewal date during a page GET. Canonical resource dates include offset/epoch. This presentation repair is separate from writer fencing.

## B. All local writers participate

Create a narrow write admission capability bound to current customer generation/owner. The application subscription model rejects unfenced local status/price/quantity/date/canonical changes when durable mode is ON, including quiet/counter mutation paths. Query-builder/raw SQL remains an audited administrative boundary; inventory and adapt actual application query writers. Marked canonical rows remain fenced even with admission OFF. Their markers/epochs must never be invalidated to permit an old writer or rollback. Unmarked legacy-only writes keep their characterized behavior through explicit adapters; old runtimes must be drained before activation and rollback must retain compatible readers/guards. The090000 and immutable history migrations refuse destructive down() rollback.

Replace admin sync with durable explicit read-reconciliation intent; return accepted/pending rather than falsely confirmed synced. Replace syncAll with bounded validated local IDs or stable primary-key cursor batches (max100, no provider in request, whole requested-scope preflight, per-customer partial result, no unbounded get/remote loop). Do not silently skip invalid targets.

Cancel/resume and paid checkout are intentional user operations, not GET reconciliation. Keep their purpose and authorization. They need a separate application-owned mutation adapter; do not invoke vendor helpers that hide interleaved SQL/provider operations, and do not hold a SQL transaction over the vendor call. Admit durable owner-bound operation intent first; preserve exact target, trial/period semantics, requested price and caller. Fixed provider request shapes run outside SQL with bounded transport and effective account/mode. Follow with gateway observation and atomic canonical projection. A normal webhook invalidates stale local commits; a late mutation cannot bypass the canonical writer guard.

## C. Remote ambiguity and financial semantics

Use a separate immutable mutation/outcome ledger for cancel/resume/swap-and-invoice rather than pretending these are Stripe events. Persist operation UUID/hash and request step identities before sending; use reviewed provider idempotency options with stable per-step keys. Never assume unlimited provider key retention or replay an ambiguous financial call blindly. A possible-sent/crashed/late operation must hold customer mutation admission until authoritative recovery proves a safe outcome; SQL lease expiry alone is not permission to issue a contradictory remote action.

Characterize installed Cashier swapAndInvoice call/order, invoice/payment/SCA/error behavior before replacing it. Preserve current proration, trial and invoice policy; no new pricing/charging behavior. Cancel/resume can be adapted first (simple fixed updates), then the financial adapter. Keep durable activation blocked until the actual paid swap path and all local writers are coordinated; do not present an unadapted path as an accepted activation exception.

Keep the existing authoritative gateway GET-only. Any necessary mutation transport must have its own fixed canonical origin/path/body/method policy, DNS/TLS/proxy/redirect/body/deadline controls and provider-account proof; do not weaken ApprovedHostGet's final-wire GET contract or mutate the SDK's global HTTP client. Real provider/charge requests are not part of this implementation verification.

## Acceptance and rollout

- Both repeated-hour epochs, exact-boundary trial/grace and ordinary UTC/Chicago dates: instance methods, grouped SQL scopes, resources, default selection and tier/roles agree on SQLite and actual MySQL with changing session zones.
- Legacy rows/absent marker behave identically; no bulk reinterpretation. Legacy writes invalidate markers atomically; canonical writes, quiet/counter paths and stale instances cannot bypass owner generation. Historical receipts survive operational deletion.
- Admin/user intent ownership and scope caps, explicit dry-run/partial/cursor reporting, concurrent webhook vs admin/cancel/resume/swap, lost dispatch, crash before send/after possible send/after provider/before commit, expired/replaced owner and contradictory operation refusal.
- Exact fake provider calls preserve cancel/resume trial+maximum-period behavior and installed swap/invoice/SCA semantics; unknown outcomes retain safe pending/attention and are not blindly recharged.
- Manage shows real stored period vs cancellation distinction, accurate pending/failure state, safe error messages, loading/double-submit controls and accessible actual component tests.
- Apply additive schema first, deploy coordinated adapters/readers/guards with durable flag still OFF, drain mixed writers/workers, execute source-bound upgrade/concurrency/operational acceptance, then explicitly activate. No production backfill/provider call during this task.

Status: internally approved and implemented as a disabled candidate after the dated MySQL128/641 thirteen-upgrade checkpoint. Later parent immutable-clone current19 native proof and current scoped SQLite/frontend proofs are recorded separately in the implementation report. These later changes do not retroactively inherit the older checkpoint. Durable mode remains OFF; actual provider/configuration/runtime acceptance, mixed-writer retirement, source-bound release verification and explicit activation remain gates. No real provider/financial operation was performed.
