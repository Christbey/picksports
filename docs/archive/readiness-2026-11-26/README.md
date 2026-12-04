# Historical documents preserved during readiness review

These 35 documents are pending deleted paths with verified Git preimages at commit `a933c87f95bee7b962ce4209289ca4a1e37a5666`. Their bytes also matched the index at capture. The [manifest](manifest.json) records original paths, Git object references, hashes and sizes. Retrieve a document with `git show <source_commit>:<original_path>` using its manifest values. The original paths remain deleted.

The project documentation policy keeps historical text in Git. This directory therefore contains only the provenance manifest and disposition index, without duplicate historical document bodies. The referenced commit must remain reachable in release history. This is not a Git retention guarantee or approval to prune it.

Consult the current [documentation index](../../README.md) for operations. Historical records are not a release certificate or evidence that proposed work was delivered.

The earlier full-preimage reviews remain authoritative about review depth and successor gaps:

- [Operational documents and per-file successors](../../production-readiness/deletion-operations-review-2026-11-25.md).
- [API, architecture and product documents](../../production-readiness/deletion-api-docs-review-2026-11-25.md).

The verified references make the historical material traceable; future history cleanup must preserve the referenced commit. This index does not approve the pending deletions, supersede accepted architecture decisions, approve historical pricing or age-policy proposals, or close unfinished engineering/product work. The original deletion ledger remains open.

## Obligations carried forward

| Historical material | Required current disposition |
| --- | --- |
| Four accepted ADRs under docs/architecture | Preserve accepted rationale; record retained versus changed decisions and explicit successor policy before claiming supersession. Current partial implementation is not universal compliance. |
| Subscription strategy and generic admin runtime-config proposal | Separate historical business proposals from current signup, pricing and entitlement behavior. Record an explicit roadmap decision; do not silently implement historical commercial policy. |
| MLB correlation/enrichment, signal-driver plan and large workorder | Reconcile every remaining acceptance item with current implementation, scientific validation, deliberate deferral or explicit retirement. A service's existence does not complete the proposal. |
| CFB scoring/modeling/provenance plans | Keep recovery instructions in current runbooks; separately validate outstanding data, model and coverage claims. |
| NFL audits, incident records and archived-source corrections | Retain dated evidence and correction provenance; reverify any required underlying receipts instead of treating their historical description as current evidence. |
| API modernization and layer review | Preserve unfinished architecture/normalization/client-contract requirements until implemented or explicitly retired. Current API docs govern operations. |
| Prior environment, queue and deployment guides | Use current verified platform/runbooks; keep historical measurements distinct from current worker, connection and release certification. |

These obligations remain within the [controlling scope of work](../../production-readiness/scope-of-work.md). No provider, production system, user account or deployment was accessed to create this archive.
