# Contracts, enums and exceptions review — November 26, 2026

The eleven declarations in the [source-bound coverage receipt](contracts-enums-exceptions-2026-11-26-coverage.csv) were read in full. No actionable defect was established in these declarations. This is a targeted review, not certification of their implementations or all callers.

The billing meter contracts separate local batch construction from a future external exporter. StripeMeterAdapter is intentionally unbound: searches found only the declaration and its explicit test instance, and the existing meter command test forbids export. No external meter integration is implemented or claimed here.

Canonical release contracts expose sport/calculator/schema/semantic versions and configuration. Snapshot builders and calculators take explicit immutable data objects; basketball and football interfaces are marker specializations. Their registrars, lifecycle callers and existing architecture/lifecycle tests were identified. Interface declarations themselves do not enforce release approval, input provenance or output invariants; those remain implementation acceptance obligations.

PredictionSport contains seven explicit model mappings and only accepts exact known legacy model classes. Bet reference consumers additionally check sport and canonical event identity; unknown, empty and mismatched classes do not become arbitrary model lookups. DeveloperOrganizationRole is a closed backed enum cast by the membership model; it is not a permission check by itself.

DeveloperApiQuotaExceeded carries the quota limit, usage and immutable reset time. The quota consumer throws it before usage admission; middleware translates it to 429 with bounded remaining/reset/retry headers. PredictionLifecycleException is a dedicated RuntimeException subtype used for lifecycle refusals. No credential or provider response is added by either exception declaration. Existing test sources were inspected; no additional test run was needed for unchanged declarations.
