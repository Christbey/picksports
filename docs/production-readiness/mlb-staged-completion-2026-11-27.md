# MLB staged completion checkpoint — November 27, 2026

Current targeted checks pass; this is not whole-application or native concurrency acceptance. The immutable full PHP checkpoint and subsequent native work have separate manifests.

The current Remote API file passes **28 tests / 348 assertions** in 42.32 seconds at 128 MiB. A separate process passes **18 / 102** in 19.66 seconds for actual staged completion, recovery and bounded source-inventory callers. Registrar timestamp and parser checks pass **19 / 29**; bounded-state companions pass **19 / 56**. Exact logs, source hashes, preserved failures and original-to-new test path hashes are in [the verification receipt](mlb-staged-completion-verification-2026-11-27.json). The full Remote run explicitly sets PHP's test POST ceiling to 16 MiB: the local CLI default is 1 MiB and otherwise rejects the transport before application admission. Application component, metadata and quota limits are unchanged.

## Qualified boundaries

Preparation inspects an actual owned dataset, binds the caller's frozen cycle specification and declared version columns to current state, and stages immutable objects outside SQL. The server retains its inspected dataset proof separately from worker-visible inputs. A worker cannot upload or replace that authority.

Commit uses current source locks, current worker/upload bindings, the complete MLB artifact range, then cycle/attempt ownership and new UUID inserts. The public typed completion entrance checks source and cohort ownership itself. Generic MLB completion callbacks refuse. Current credentials, leases, frozen context and source corrections are rechecked; exact completed receipts retain their owner and digest checks.

MLB upload object writes now occur outside SQL transactions. Publication rechecks the current credential, cycle, latest attempt and transfer slot before inserting the pointer. Actual controls reproduce the former SQL level 1 storage write and revoked-worker acceptance, then prove level 0 and refusal. Reservation inventory is capped at 1,000 including the prospective new slot; scalar projections and body quotas are admitted before consuming the request stream. Expired owned scratch directories are removed after reservation commit. Non-MLB transfer behavior is outside this change.

A refused final publication can leave a uniquely owned staged object. Such objects remain nonactive; cleanup requires an explicit audited garbage-collection policy. No old customer objects are automatically deleted. These checks do not establish filesystem immutability, a sandbox, universal memory capacity or a time objective.

The typed registrar now requires a real calendar timestamp with an explicit offset and converts it through the shared legacy application-wall carrier. Actual before proof showed a five-hour read-back shift and acceptance of missing, invalid-calendar and naive values. The carrier preserves the reported second through existing TIMESTAMP(0) casts; original fractional UTC evidence remains in the manifest and is not represented as microsecond SQL storage.

## Fixtures and limits

Remote API and weekly recovery tests moved to the default-discovered `tests/Integration/SQLite` suite. Their original assertions and NFL branches remain, with actual synthetic owned captures/exports and real registrar persistence. An explicitly installed single-actor cohort collaborator supplies only functional range behavior; source ownership and inherited-transaction checks remain real. This grants no SQLite gap-lock or concurrent completion claim.

One combined 128 MiB run exhausted memory constructing a large standalone unit fixture after integration tests. Fresh functional and unit processes pass without increasing the memory limit. The failed attempt is preserved; no combined-suite capacity claim follows from the separate results.

Remaining gates include actual current-schema MySQL completion contention/retry, source-owner transaction identity, all existing-artifact selection/promotion/archive mutation entrances, and final live inference/evidence fences. A same-PDO source commit/reopen concern is scheduled for a controlled native negative test; no current-caller exploit is claimed. Earlier prerequisite range tests do not close these gates. Hashes establish consistency of the inspected local inputs, not external provider observation or protection against an actor able to rewrite all evidence.
