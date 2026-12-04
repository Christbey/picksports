# Admin/account operational full-file review — November 26, 2026

53 primary files were read completely: alert preferences, team mappings and health-check page/composable/card/controller/request/resource chains. Seven new catalog/test/fixture files bring full-file receipts to60. A further21 route, heartbeat, registry, configuration and recommendation-producer paths were reviewed only at targeted boundaries. Exact hashes/depth are in [coverage](admin-account-operations-coverage-2026-11-26.csv). This is bounded source/workflow evidence, not whole-application certification.

## Verified findings and changes

- **AO01 — false successful repair heartbeat:** health sync ignored a nonzero Artisan exit and recorded success. Nonzero results now produce a failure heartbeat and error response. Exceptions use safe categories/class-only diagnostics, rather than copying provider exception text into browser responses or heartbeat error metadata. Team mapping sync likewise stops reflecting raw provider diagnostics. All command tests use fake Artisan calls; no repair/provider/message command ran.
- **AO02 — empty observations presented as measured success:** zero health checks previously displayed passing, and zero AI review samples displayed a measured0% change rate. Empty health is now unknown and empty review sample is explicitly unavailable. Real passing/warning/failing ordering remains covered. Publishing sections now identify their existing100/300-record limits as stored review samples, rather than implying complete population counts.
- **AO03 — notification channel form roundtrip:** named checkbox inputs combined `notification_types[email]` with hidden `notification_types[]`, producing associative duplicate arrays which serialized to JSON objects and could disappear in the client list reader. Only the hidden list now owns submission. All three settings/API writers normalize validated channels to a deduplicated list; settings/API readers present old keyed arrays as canonical lists without rewriting stored history. Authorization/validation and template selection rules remain in place.
- **AO04 — finite remediation dispatch:** stored recommendations were previously passed directly as Artisan command strings when no heartbeat registry entry matched. A new finite catalog preserves reviewed current forms and produces typed command/argument arrays. Unknown, cross-sport, malformed, duplicate-option and unreviewed commands refuse before invocation. Recommendations remain escaped informational text with an explicit unsupported/manual-review explanation. Supported actions describe provider/write/paid-AI/publication/notification effects and retain installed readiness/approval gates. The POST recomputes from current server state; no client command/argv is accepted. No unprivileged/provider-controlled injection path was established, so this is not an RCE claim. See [catalog inventory/design](health-remediation-catalog-design-2026-11-26.md).
- **AO05 — overlapping client repair requests:** a single busy-key variable allowed A→B→A to dispatch A twice, and one completion could clear another active request's indicator. Per-key pending tracking now preserves independent active requests and blocks duplicate dispatch until the corresponding completion. It is a UI fence, not durable exactly-once execution.
- **AO06 — ambiguous health timestamps:** known Carbon observation/completion fields now serialize with explicit offsets. Display helpers refuse to infer a timezone for old unscoped strings, identify invalid observations and future timestamps, and preserve known valid offset instants. Previously a future observation rendered Just now. No historical clock or stored row was reinterpreted or rewritten.

## Evidence

| Check | Result |
| --- | --- |
| Operational HTTP before-proof |8 semantic failures /34 assertions /2.19s |
| Initial compiled UI |3 semantic failures +one severity positive control |
| First operational after-proof |8 pass /43 assertions /1.82s |
| Finite catalog HTTP before-proof |6 semantic failures /13 assertions /2.08s; fake Artisan only |
| Catalog/current operational compatibility |86 pass /442 assertions /3.14s, including42 pure form/negative controls and existing health/alert/template/API tests |
| Client duplicate dispatch before-proof |One semantic failure: three requests where only two unique requests were pending; two earlier test-seam URL errors are not counted as semantic evidence |
| Health timestamp before-proof |Two HTTP semantic failures /20 assertions /1.72s; an earlier missing-started_at fixture error was corrected and retained separately; UI future-clock failure with five positive controls |
| Final current PHP replay |**88 pass /464 assertions /2.82s** |
| Full frontend |**495 pass /5.39s**; global formatting, ESLint and Vue type checking passed |
| Scoped PHP formatting |Exact12 owned paths passed Pint |
| Main /SSR builds |**6.33s /3.04s**, passed under coordinated coherent PHP/bootstrap source hold; local artifacts only |

An intervening final PHP replay had35 failures/53 passes due to a genuine root-owned BillingRoleEntitlements cold schema-grammar regression in shared Inertia user props. Its first stack/log was preserved and sent to root. Root repaired lazy grammar initialization while retaining authoritative write-PDO probing; the same unchanged health test scope then passed88/464. This failure was not hidden as a fixture issue or fixed by weakening tests.

No production queries/writes, providers, training, financial actions, user messages, source freshness renewal, permissions or activation flags were changed by this review. Fake command tests do not prove underlying command capacity, cost, leases, provider outcomes or distributed execution fencing. Existing raw-query/database enforcement and legacy diagnostic-history policies remain separate boundaries. Typed dispatch does not turn an allowed command into a newly approved prediction or authorize a real command run during this review.
