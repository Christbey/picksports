# Coordinator independent integrity review — November 26, 2026

Source-only review during the shared MySQL verification freeze. The six files in the companion coverage ledger were read in full at their recorded hashes. This adds an independent boundary review; it is not whole-application acceptance or a new runtime test result.

PredictionPublisher locks the event and current prediction, checks successful-run/hash correspondence, then recomputes the actual stored market/metadata hash before publication. A draft market edit therefore cannot pass merely because the two stored hash columns still agree. Existing PredictionCalculationLifecycleTest explicitly exercises an edited spread and retained draft. That suspected gap was ruled out by source and existing test inspection, not entered as a finding. Parent-mediated instance market edits serialize on the same event/prediction ordering; explicit bulk SQL remains a trusted caller boundary.

CanonicalPayloadHasher recursively sorts associative keys, preserves list ordering, serializes dates in UTC with microseconds, rejects JSON encoding errors, and normalizes signed zero for SQL JSON round trips. These are deterministic representation rules, not authentication or proof of historical input availability.

CoreEvidenceMutationGuard and GuardsCoreEvidenceMutations admit instance save/delete/numeric operations against current locked rows, enforce old/requested child ownership and native lineage, reject unsaved implicit numeric bulk updates and persisted key edits, and preserve scoped mutable draft/legacy behavior. Existing observer hooks remain defense in depth. The guards do not certify arbitrary query-builder writes, arbitrary previously acquired opposite locks, or every hidden caller. No additional verified defect was found in this reread; the separate CFB postgame snapshot mutation remains open and is being corrected independently.

BillingSnapshotCollector constrains effective account/mode/API origin, fixed GET paths, exact customer/subscription identity, response sizes, pages/items/calls and elapsed fetch budget. Deleted-customer cancellation requires both a mode-bearing admitted event and current deleted-customer response; ordinary 404 does not become deletion. Item paging rejects duplicates and stops before fetching beyond its page cap. This review did not contact Stripe or certify live credentials/account configuration.

BillingTime deliberately refuses a provider epoch that cannot round-trip through old naive application-timezone Cashier columns. This protects against assigning the wrong repeated-hour instant but leaves that valid provider observation unapplied. Canonical epoch sidecar integration, legacy-reader compatibility and activation acceptance remain required; refusal is not completion of billing recovery.

The combined MySQL run was still pending when this note was written. Its separate source-bound receipt determines actual engine results. No production mutation, deployment, provider request, or customer notification occurred for this review.

Documentation validation at this checkpoint checked 559 inline local relative links across 187 root/docs Markdown files: zero missing targets. This is existence checking only; anchors, reference-style links, external URLs and semantic destination correctness were outside that check.
