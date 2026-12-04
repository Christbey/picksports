# Small model declaration breadth review — November 26, 2026

Read all 36 complete files in the [source-bound coverage record](small-model-declarations-coverage-2026-11-26.csv). The cohort comprises shared EPA/odds records; MLB bullpen, depth, weather, period snapshots, pitcher ratings, plays, players, injuries, playoff forecasts and team stats; NBA plays, players, injuries, playoff forecasts and team stats; and the NFL coach model.

The declared sport tables and relation target namespaces are coherent on source inspection. Every referenced local relation class exists. Player factory overrides point to their sport factories. Team/game/player foreign-key names are explicit or follow the declared Eloquent convention. MLB at-bat/scoring/out and NBA play eligibility/outcome flags are boolean casts; nested weather, injury, feature and coaching payloads are arrays. Decimal ratings/probabilities intentionally remain decimal-string casts rather than binary-float policy changes.

No established local declaration defect was found, and no code was edited or extra implementation-mirroring tests introduced. This is full-file source review, not runtime certification of every model writer, schema, serializer or relationship. The migration-name search was targeted context only; it is not a full reread of the returned migration files.

Important acceptance boundaries remain:

- A datetime cast does not establish a timezone-qualified source observation. Injury/depth/weather source clocks and stored local timestamps require their producer/read-contract evidence. The separate public-page repair explicitly labels unqualified injury clocks.
- Fillable feature hashes, pregame-safe flags and payload hashes are not authenticity or source admission. In particular, mutable odds and period feature records are not certified immutable or trusted by their names. Current source verification and period lifecycle gates remain necessary.
- Forecast probability casts preserve stored precision but neither enforce a valid range nor establish calibration, simulation completeness or season identity. Those are producer/consumer acceptance requirements.
- Several raw numeric stat fields rely on database values rather than explicit casts. No new zero/default coercion was introduced; consumer null and innings semantics require their separate controls.
- Foreign-key class resolution is not proof of database referential integrity, cross-sport ID ownership, least-privilege grants or named-connection behavior. No production query or schema change was performed.

These paths therefore count as source reviewed with stated depth. Their parent features and the exhaustive production-readiness scope remain open.


The second 18-file cohort adds NFL depth snapshots/entries, current-context facts, weather, plays, players/props, research revisions, coach-season assignments, team metric snapshots/stats, signal grading, odds player/team mappings, provider files/imports, the restricted legacy prop morph relation and shadow outputs. All local relation class references resolve. The context scope requires both recorded and published cutoffs and refuses missing published times at SQL predicate level. Provider public route keys use the generated public_id, distinct from the internal relation key. Those source properties do not certify all importers or cutoffs.

Snapshot/revision labels and immutable_datetime casts in this second cohort do not establish record immutability. The restricted morph subclass checks supportedGameModel before lazy resolution and filters its eager dictionary; inherited parent mapping and all consumer authorization remain separately scoped. Shadow numeric casts do not authenticate model output, ensure finiteness or grant promotion authority. No model semantics or policies were changed during these declaration reads.
