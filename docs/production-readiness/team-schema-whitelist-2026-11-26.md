# Team writable schema alignment

Compared all seven Team fillable arrays with the recorded native 86-column metadata. NBA, MLB, CBB and WCBB whitelist names match actual columns. NFL, CFB and WNBA contained stale presentation aliases or renamed fields without write mutators. Removed those unsupported writable entries; actual provider DTOs and factories already use the stored names. Read-only logo aliases/resource legacy fallbacks remain. No schema or historical rows changed.

The WNBA resource contract intentionally constructs a transient legacy payload; it now uses explicit forceFill for that read-only fixture rather than declaring those aliases persistable. This does not add write aliases or change resource output.

Existing fake tests passed in the isolated source copy: **6 tests/42 assertions** for resource, NFL/WNBA sync and logo commands; **9 tests/30 assertions** for CFB affiliation/provider adapter behavior. Exact source overlays/dependency/environment hashes remained unchanged. No new implementation-mirroring tests were added for this whitelist cleanup. The inherited runner purpose field incorrectly still names the clock slice; actual invoked paths and hash-bound overlay identify these team checks, and this note corrects the label without altering receipts.

This is local model-schema alignment, not proof of all team consumers, live provider coverage or production database drift. Native column evidence is [the bounded metadata receipt](elo-admission-team-column-metadata-2026-11-26.json).
