# Historical grade-clearing admission

The NFL and WNBA historical prediction commands previously supported `--regrade` by clearing actuals, errors, winner correctness and `graded_at` with a bulk SQL update after generation. A later failure could leave historical grades erased; clearing also bypassed the append-only correction baseline.

Both commands now refuse that flag before profile configuration, scope queries, generation or grading. The discoverable option explains its retirement and points to the existing bounded audited `sports:repair-legacy-prediction-grades` workflow. Unsafe clearing helpers were removed. Ordinary historical generation is unchanged by this patch; its full scientific/provenance semantics are not certified here. The WNBA parent orchestrator's admission is reviewed separately.

Two actual-Artisan desired regressions failed before the change because all six stored grade fields were cleared. The fixtures use existing final games and stub only generation/grading actions, preserving the command's real clearing path. The desired checks require the complete persisted prediction row unchanged, no generation/grading invocation, a failure exit and the audited replacement command in output. Before: **2 failed / 2 assertions / 1.61 seconds**. After, including the complete existing legacy grade atomicity file: **63 passed / 264 assertions / 2.93 seconds**. Exact-path Pint passed. No provider request, production access or schema change occurred.

The initial fixture snapshot was refreshed from SQL to include database-default columns before recording the final before proof. Both final before failures show actual grade-field changes, rather than differences in model hydration.

Logs: `/tmp/picksports-historical-regrade-before.log` and `/tmp/picksports-historical-regrade-after.log`. Adjacent JSON binds logs and reviewed source hashes. Coverage is limited to the option admission and removed helper paths, not the full two historical generators.
