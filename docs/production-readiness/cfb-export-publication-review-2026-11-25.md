# CFB export publication truth — next batch finding

Historical read-only diagnosis: verified by source and installed framework implementation, before runtime fault injection was authorized. The initial review performed no application/database/storage/provider operation. Approved B1/B2 remediation and scoped evidence are recorded below; deployment and a new integrated whole-run remain separate gates.

`ExportScoringTrainingCommand` ignores the return values of both the data-stream upload and manifest upload (lines 223 and 225 in the reviewed candidate), then registers `DatasetExportManifest` and can return success. `config/cfb.php` defaults the artifact disk to `local`. The configured local disk has `throw=false` and `report=false`. The installed Laravel `FilesystemAdapter::put()` catches write/visibility exceptions and returns false when throwing is disabled; there is no additional wrapper here that turns that result into a failure. Disks configured to throw do not eliminate the unsupported false-return path on the default disk.

The source search found no scheduled, application or script caller of this exporter beyond its definition, existing tests and documentation. That limits the known invocation paths; it does not make a false durable-publication claim safe. The existing happy-path tests use successful fake disks and do not exercise either failure boundary.

## Before/after fault-injection design

Use a single existing-style synthetic complete export fixture with observed source receipts and matching drive receipts. Configure a separate mock artifact disk so the source/archive fixture disk remains unaffected. Do not access real object storage or providers.

1. Data upload returns false; manifest upload is observable through a call counter. Desired: non-success, no new `DatasetExportManifest`, no manifest upload attempt. Before remediation the command can upload the manifest, register the row and exit zero. Preserve exact exported row/receipt assertions rather than replacing the real fixture with an empty dataset.
2. Data upload succeeds; manifest upload returns false. Desired: non-success and no new registry row. Preserve any existing content-addressed data object and historical registry row; do not blindly delete an object that another valid export may reference. Report the partial publication rather than claiming a durable export.
3. Data upload throws after receiving the resource. Capture the passed stream and assert it is closed after failure. The current `fclose()` sits after `put()` and is skipped on exceptions. Desired: resource closure in `finally`, failure propagation/reporting, and no manifest/registry publication.
4. Success control: real local fake artifact storage receives the exact data/manifest bytes, both hashes match, one registry row records the correct row count, and a complete export retains its existing success contract. Truncated/resumed export semantics remain unchanged.

A real Laravel adapter over a mocked Flysystem operator can additionally throw `UnableToWriteFile` with `throw=false` to prove that the installed adapter returns false, independently of a direct boolean-return mock. This test requires no permission manipulation, actual remote disk or network.

## Bounded remediation proposal

Check stream opening before upload. Close every opened resource in `finally`. Require both artifact `put()` calls to return true before registering export metadata or printing a successful publication result. Fail clearly on either false result or exception without logging raw credentials/remote configuration. Preserve local immutable output for inspection/retry; do not automatically remove shared content-addressed objects on partial failure. Validate local manifest serialization/write/read success before claiming or uploading that manifest. No model mathematics, training, calibration or promotion policy changes are required.

The patch and tests must wait until the parent releases the global source/test/storage freeze. The current integrated candidate must not be described as having this publication failure fixed merely because its happy-path suite passes.

## Approved candidate B1

Actual before proof: **4 failed / 2 passed / 23 assertions / 2.09 s**. The data-false and manifest-false cases incorrectly exited zero; an upload exception left its captured resource open; differing manifest bytes overwrote a shared manifest key. B1 added acknowledged-write checks, local manifest write validation, finally-closed streams, existing object/hash and registry checks, identical retry handling and generic failure reporting. No deletion of local recovery output or shared remote objects is performed. Empty exports keep their local scan manifest and prior exit 2 but publish no remote empty dataset/registry, avoiding all zero-row shards colliding on the same content hash.

B1 scoped verification: **13 passed / 104 assertions / 2.66 s**, including existing happy export, resume and 1/10/50-game query budgets. That result is B1 only, not a repeated whole-application verification.

## Approved candidate B2

The remaining differing-manifest check/write race was addressed by new manifest keys `dataKey.manifestSHA256.manifest.json`. Distinct manifest bytes cannot overwrite each other's manifest object. A matching existing registry may retain the exact legacy `dataKey.manifest.json` key on an identical retry; old keys/registry identities are not migrated or deleted. Different bytes or registry identity fail closed. After firstOrCreate, the returned persisted registry winner is checked against dataset/sport/season/format/data hash, disk, data/manifest keys, URI, manifest/schema hashes, content type, row count, size and source table/max ID. A different competing winner returns failure and both candidate/winner objects remain for review.

The initial helper also introduced an unbounded EOF read of an existing object. B2 passes expected local data size or manifest byte length, reads at most expected+1 bytes, and requires exact length/EOF/hash. Stream resources close in finally on mismatch, error and success. Before B2: **2 failed / 8 assertions / 1.78 s**; the manifest key lacked its own hash, and a counting stream consumed 12,038 bytes against a 2,039-byte maximum. The final oversized test starts with the correct data prefix and adds trailing bytes, so rejection is not explained by an already-wrong prefix.

Final B2 scoped verification: **19 passed / 134 assertions / 2.67 s**, covering acknowledged-write failures, thrown-upload closure, success bytes/hashes/registry, differing manifest preservation, identical retry, exact legacy-key retry, controlled persisted-winner conflict, bounded oversized stream and false/malformed streams, plus existing export/query-budget tests. The winner race uses a protected registration seam returning an actual persisted competing registry row; no uncoordinated process scheduling is claimed. Scoped Pint and diff checks passed. No provider or production requests occurred. The global test/storage slot was explicitly released with no active processes.

## Remaining boundaries

Content addressing and winner validation prevent differing final bytes from silently replacing a registered manifest; they do not establish universal atomic physical visibility for every disk adapter. The installed local adapter writes with file_put_contents/LOCK_EX while its reader opens without a shared lock. Same-byte concurrent writers and consumers may therefore still require adapter-specific atomic/conditional publication or reader-side fail-closed hash verification. No generic S3/remote atomicity guarantee is claimed.

The expected+1 guard bounds this helper's stream consumption, not buffering/materialization performed inside an adapter before readStream returns, nor its transport timeout. Existing storage configuration/adapter timeout behavior remains a separate operational contract. Corrupted/partial existing objects fail closed; no automatic destructive cleanup is attempted. No model math, input provenance, scan scope or training/approval policy was changed in this publication pass. Earlier candidate A whole-suite results do not cover B1/B2.
