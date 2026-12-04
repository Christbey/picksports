# Independent publication delivery source review — November 25, 2026

Read-only cross-review of the current candidate found no new actionable regression in the files below. No tests, database queries or provider calls were run by this reviewer; integrated runtime evidence belongs to the coordinating readiness pass.

The publication transaction persists immutable original effect admission before best-effort wake-up. Repeat publication wakes existing receipts without manufacturing newly enabled analysis. Queue handoff failure retains a failed receipt; pending, failed and expired queued/running work have bounded attempts and terminal exhaustion. Processing locks event, prediction, then effect, consistently with publication lock order. State, owner token and lease admission fence duplicate messages; completion/failure additionally require the current live owner. Existing tests cover lost callbacks, failed handoff/cache, duplicate/stale messages, late outcomes, cancellation, bounded exhaustion, dry runs and upgrade non-backfill.

Analysis reuses the existing automatic handler rather than an authorized forced retry. Its review runner has independent local leases, stored response reuse, spend reservation and unknown-usage deferral. Canonical narratives return a deterministic canonical narrative before the external-provider branch. Cache invalidation is repeatable and intentionally remains admissible after supersession. The migration retains receipts on rollback and does not backfill historical publication admissions.

This does not establish exactly-once external provider billing. A process dying during a remote call still has an ambiguous remote outcome; existing spend admission controls that risk rather than proving the call did not occur. Actual queue/worker timeout, reservation, scheduler and shared-cache deployment contracts remain operational gates. Historical publications without intents are intentionally not retroactively admitted. Review of helper excerpts is narrower than whole-file certification.

## Full-file source receipts

- `app/Services/Predictions/PublicationEffectDelivery.php` — `9831bbed3a608891e7d7ae063c3166d36dd11c928efe82323be62ff919b16829`
- `app/Models/PredictionPublicationEffect.php` — `94041ef755435dfea5d724e6acbd297030c3e220f392d123d007ef0c7bd52e9d`
- `app/Jobs/Predictions/DeliverPublicationEffect.php` — `43cf1a3899a1bf59be8e9c57d2b8294a9b06a9adc780e8bd997d7fc9e7ed36df`
- `app/Console/Commands/Sports/ReconcilePublicationEffectsCommand.php` — `b2b8a64cb30c880a659a3dc6717bc3b32030da6a56f7367b679b6ed648b9d7ba`
- `database/migrations/2026_11_25_030000_create_prediction_publication_effects.php` — `364a781c04e64a8e6dc4b737597c33b33834bbfa22f780be8daaf4134621a937`
- `app/Services/Predictions/PredictionPublisher.php` — `e0385f52ece9f4ddac9b3af01eec8d7bdb2d2268e5ab7840797cb35099efdab6`
- `app/Jobs/Predictions/RefreshGameAnalysis.php` — `34a8e421679370b13cfc841c9dafd6819b209208066b783b42b00c05dd37c844`
- `app/Jobs/Predictions/GeneratePredictionNarrative.php` — `c400e2f6347b107b95c01a6ccad47f2ef01d0d648f659dbbe5059952a7d1f9f1`
- `tests/Feature/Predictions/PublicationEffectDeliveryTest.php` — `5c4a72743cecb89c5ef35d65e34b8885218af0dd1c535d8abd51d426deec7180`
- `tests/Integration/MySql/PublicationEffectUpgradeTest.php` — `49b68028f4dd27ec97cf07e24c60322de7a02b3a2605b306826336cc5ea87a7e`
- `app/Services/Research/GameResearchService.php` — `46f094265e1e713c49473955061bb59b6efd641fc83d4534f006169e6c0c64cb`
- `app/Services/Research/NflResearchCompatibility.php` — `aee50acb55885445d2059b24397d877225d8c26e44d3ad3f1b8de9682e55267b`
- `app/Services/Predictions/Review/ReviewSpendAdmission.php` — `efd5b5524134cf5382e9fed5d256c2dd74e5a1169c334bedb845b3848d68704e`
- `app/Services/Predictions/PredictionDeliverySource.php` — `1e845ca7d59c2a4decff1a08c71de27062d29cf2b4b21bd4088d22a604ea881d`
