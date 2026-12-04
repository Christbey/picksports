# Shared lexical JSON allocation budget

Reviewed November 27, 2026. The existing MLB inspector was extracted into `App\Support\Json\JsonAllocationBudget`; the MLB wrapper delegates with its original exception label and caller-supplied limits. Its encode, measure and decode implementation suffix was preserved byte for byte. This makes the inspector available to the shared training executor without introducing an MLB dependency there.

The inspector bounds input bytes, lexical tokens and nesting before a decoder allocates the decoded graph. It handles quoted strings and escapes but does not validate JSON grammar. An explicit malformed-bracket control passes lexical admission and is then rejected by the decoder. Each caller remains responsible for grammar, schema, field semantics and appropriate limits.

The new tests and existing MLB inspector/encoder tests passed: **19 tests, 37 assertions**, 0.15 seconds reported by Pest, PHP memory limit 128 MiB. These filesystem-only unit tests did not bootstrap Laravel or execute database, provider or model work. Independent source review found no additional extraction defect. This extraction alone does not certify every JSON consumer or its peak memory use.

See the [verification receipt](json-allocation-budget-extraction-2026-11-27-verification.json) and [exact overlay/suffix comparison](json-allocation-budget-extraction-2026-11-27-overlay.json).
