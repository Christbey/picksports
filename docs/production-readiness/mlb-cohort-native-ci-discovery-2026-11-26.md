# MLB cohort native CI discovery — November 26, 2026

The native PHPUnit profile already includes the entire tests/Integration/MySql directory, so MlbArtifactCohortSerializationTest is discovered without adding a duplicate file entry. The existing GitHub MySQL job runs that profile after its schema preflight.

The workflow now explicitly prepares its disposable MySQL service: the synthetic test user receives SELECT on performance_schema.events_transactions_current and performance_schema.threads; the container administrator enables the transaction instrument and current-transaction consumer. This is isolated CI fixture preparation. Application code neither grants privileges nor enables instrumentation. Existing global/thread instrumentation must support observation; unavailable capability causes admission refusal.

The workflow YAML parses, and its setup step precedes native schema preflight. The changed workflow has not been executed here; this is not a successful GitHub CI run. The operations agent separately ran the [native prerequisites](mlb-cohort-prerequisite-verification-2026-11-26.json): four controls/nine assertions, with a separate actual missing-permission refusal. These establish limited range/identity behavior, not integrated staged completion or two-completion acceptance.

Production privileges/instrumentation are a separate explicit deployment prerequisite. No production grants, settings or deployment were changed. The synthetic CI credentials were already declared for this disposable service and are not real account credentials.
