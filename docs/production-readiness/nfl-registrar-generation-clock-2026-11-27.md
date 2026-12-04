# NFL registrar generation-clock admission — November 27, 2026

NFLREGCLOCK-01 is fixed locally; fresh full integration acceptance remains pending. This PHP change postdates the frozen full-suite checkpoint and is separate from the earlier Python migration/parity and root's frozen-source two-case inference replay.

The registrar parsed missing generated_at as now and accepted naive, relative or rolled calendar text. A valid reported UTC instant was serialized as its UTC wall text into an existing application-wall legacy carrier; hydration then interpreted it in America/Chicago and shifted its instant. The retained actual synthetic fitted fixture showed a 21,600-second shift. An explicit matching application-offset positive passed before repair.

The registrar now requires the shared ExplicitOffsetInstant parser and LegacyTimestampCarrier before ModelRun creation or registered object persistence. Missing/relative/naive/invalid-calendar values and the unrepresentable second repeated-hour occurrence refuse. Valid UTC, known application offset and representable first-fold timestamps retain their instant across raw and hydrated storage. The carrier explicitly preserves seconds only; exact producer text remains in the unchanged manifest metadata. This is not a UTC6 migration or permission to relabel existing artifact/history rows.

## Evidence

The nine-case before cohort produced eight semantic failures and one positive, ten assertions in 2.08 seconds. The retained-fixture registration assertion ran before Python inference and failed there, so the before proof did not load/fit a model. Portable cases reuse the pure container-only fixture and do not claim native numeric admission.

The final numeric bundle file passed 20 tests / 82 assertions in 4.42 seconds, including both existing retained synthetic real CLI/registered-inference cases and eight additional portable timestamp controls. No model was fitted. Existing Python numeric role/schema/inventory protections and output parity assertions were preserved. Two-path Pint passes. Retained manifest, all 16 artifact descriptors, dataset bytes and parity-reference hash remained unchanged after execution; the companion JSON binds their identities.

For invalid timestamps, tests require zero ModelRun/ModelArtifact rows and no persisted fake-storage objects. Existing finally cleanup remains in place. Preparation still creates bounded local staging before registration admission; no atomic filesystem or complete orphan-retention claim follows. The existing NFL SQL transaction still encloses external object storage work, so its lock duration, failure lifecycle and production operational acceptance remain separate.

The tests establish application legacy-carrier behavior on the synthetic test connection, not production MySQL TIMESTAMP session conversion, primary/read-PDO equality, cross-worker configuration, grants/TLS or fleet behavior. No private source upload, production provider call, installation, deployment, registry activation, old artifact conversion or customer action occurred. Current Python package/runtime production capability remains separately documented and unverified beyond its dated read-only metadata.
