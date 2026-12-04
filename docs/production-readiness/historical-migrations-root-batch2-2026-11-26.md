# Historical migration source review, root batch 2

Read all 30 selected historical migrations (42,111 bytes), covering team Elo defaults, prediction/injury/EPA metadata, player props/grades, Sanctum tokens, push endpoints, template defaults, tournament probabilities, pitcher team linkage, player mappings and digest-selection retirement. All current bytes match the recorded private native source manifest; that schema boot passed previously. No historical migration was edited or rerun for this source-only review.

Operational dispositions:

- Conditional hasColumn migrations may skip preexisting columns, but down methods can still remove them. Schema history does not prove ownership of arbitrary legacy columns; use reviewed forward repairs/restoration, not blind rollback.
- The mapping nullability/unique-key migration assumes compatible existing uniqueness and non-null data on rollback. Fresh schema success does not prove populated drift/duplicates are safe.
- Player props intentionally use polymorphic game identity and an unconstrained sport-specific player ID. Application identity admission is required; the schema is not cross-sport referential-integrity proof. Raw JSON and nullable fetched/grade fields are not source-availability proof.
- Tournament probability zero defaults are historical storage defaults, not evidence that an actual simulation observed zero. The forecast UI/producer review must distinguish missing forecasts from real zero.
- Token and push key columns contain sensitive authorization material. Their schema/indexes do not certify serialization, logging, transport or retention; those remain owning-service responsibilities.
- Injury cascades and nullable source timestamps do not establish coherent current team ownership or provider completeness. Fenced refresh/injury reports supply separate scoped evidence.
- The historical digest-selection drop is destructive; down recreates an empty shape and cannot recover rows. Literal app/routes/resources/tests search found no current digest_selections/DigestSelection consumer. This is not authority to remove other pending deletions or historical archives.

The ledger records full migration source depth only. It does not certify every consuming service, maximum capacity, live production drift, backup restoration or safe historical rollback.
