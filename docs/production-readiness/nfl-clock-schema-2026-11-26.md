# NFL unknown-clock schema verification

The additive 170 migration now preserves existing TIME precision, literal default and comment when expanding nullability. Unsupported column shapes refuse before DDL; an already nullable supported column is unchanged. Historical rows are retained and rollback remains intentionally refused.

Actual private MySQL before proof: two semantic failures and one positive control, 22 assertions. After proof: three passed, 28 assertions at 128 MiB. These narrow receipts use the older 19-correction base plus 170, not the full current candidate. The independent operations 23-migration checkpoint subsequently passed all four NFL schema/API cases (39 assertions) and the upgrade fixture (one test, 192 assertions); see [MLB implementation report](mlb-observed-start-implementation-2026-11-26.md).

The API fixture protocol literal was corrected to the actual `nflverse_schedule_v2`; no production clock predicate was loosened. The 23-migration fixture checks retained raw NFL/MLB legacy rows, six initially NULL observed-start columns, preserved NFL column attributes and idempotent reapplication. It does not infer clocks for old rows.

`phpunit.mysql.xml` additionally registers already scoped native-proven Elo input-admission and AI recorder/spend controls. Registration is not proof of a full hosted CI run. Private server receipts preserve identity, isolation and shutdown evidence; no production database was accessed. The source coverage CSV binds the current reviewed files, while each native receipt retains its own earlier source manifest/overlay scope.
