# Publication effects and recovery

Publication effects require durable local intents and bounded recovery, separate from the transaction that records the published prediction. Apply the additive effects table before activating compatible publisher and worker code. Preserve receipt history; destructive rollback is refused.

Drain old publication workers during cutover because they cannot record durable intents. Do not automatically backfill old publications, reactivate canceled receipts or delete audit rows. Verify scheduler execution, queue liveness, bounded lag and exhausted-receipt ownership. Reverting to callback-only code reopens the delivery-loss boundary; use a reviewed forward repair or quiescence.


Publication requires a matching approved or retired calculation release with neither invalidation timestamp set. The publisher takes the release share lock before Event and Prediction locks, checks the locked run still references that release, and rechecks after local publication callbacks. Invalidation during a save callback rolls back publication and its delivery intents. Retirement alone preserves historical release eligibility.

Analysis and narrative workers recheck release eligibility when admitting a queued receipt to its handler. They acquire the release share lock before Event, Prediction and Effect locks and recheck after the running-state update. An unavailable or invalidated release cancels the receipt with `calculation_release_unavailable`; it does not withdraw or edit the immutable published forecast. Cache invalidation remains eligible, including when the calculation release is invalidated. Neither cancelled work nor existing disabled work is automatically reactivated.

Handler admission is the serialization boundary. SQL locks end before research or narrative handler I/O begins. Invalidation committed before admission is observed even behind an inherited MySQL consistent snapshot; a transition attempted during admission waits for its release lock. A later invalidation does not interrupt work already admitted, and a completed receipt still means only that its handler returned. Existing provider budgets, retries and idempotency rules continue to apply. This contract does not certify current reader eligibility, deployment, queue liveness or operational recovery.
