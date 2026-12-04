# NBA live prediction input admission

Private candidate reviewed November27, 2026.

The NBA live action requires current integer period and nonnegative scores, an explicit minute:second clock with valid seconds, and a clock no longer than its regulation or overtime period. It validates current model attributes before integer casts can hide unavailable or malformed values. Invalid states clear the stored live projection; missing pregame baselines retain their existing missing-pregame behavior.

A real zero score or 0:00 clock remains valid. Overtime counts are limited only by safe integer arithmetic; no new basketball rule or model coefficient is introduced. Existing live probabilities remain provisional model outputs. New invalid-execute controls mock the storage boundary; separate existing persistence tests pass. The private change is excluded from Full9 and requires the next combined verification and release.

[Scoped repair evidence](../production-readiness/nba-live-input-repair-2026-11-27.json) and [independent peer](../production-readiness/nba-live-input-peer-2026-11-27.json) record exact scope and limitations.

The [read-only stored-format check](../production-readiness/nba-stored-clock-format-readonly-2026-11-27.json) at23:35UTC found685 minute:second and1,984 seconds-only/fraction clock values, all outside the action’s live statuses. It found no current live-status sample. This supports neither a universal provider-dialect certificate nor expansion of the parser: unsupported live formats continue to withhold a projection pending reviewed source evidence. No providers were called and no rows changed.
