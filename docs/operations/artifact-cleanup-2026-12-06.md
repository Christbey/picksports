# Retained artifact cleanup — December 6, 2026

This pass preserves every retained checkpoint object at its original path while
consolidating eligible duplicate storage through APFS copy-on-write clones. It
also removes one exact regenerable Finder metadata file after new inactivity and
recovery checks. No model, dataset, failed checkpoint, control log, manifest or
recovery archive was deleted. These are local storage operations, not production
or scientific acceptance.

## Applied checkpoint-object scope

The applied receipt (private historical evidence retained in the original checkout)
records 50 candidate pairs from the previous classified snapshot. **41 target
objects totaling 86,013,348 logical bytes** were replaced with APFS clones of
identical existing objects. **Nine targets were held** because their parent
object directories have mode `0500`; those permissions were not changed and no
escalation was attempted. All paths remain present with their original bytes.

This is not an 86 MB deletion or a measured free-space increase. APFS `clonefile`
creates copy-on-write sharing with independent inodes and independent future
writes. Physical extent sharing, compression, snapshots and filesystem free space
were not measured; logical inventory totals intentionally remain unchanged.
There are no hardlinks. The [earlier checkout compaction](artifact-disposition.md)
remains a separate operation with its own archives and restore obligations.

Only untracked, read-only, single-link regular files at least 1,000,000 bytes,
named exactly by their SHA-256 below
`outputs/production-readiness/private-checkpoints/*/objects/`, were eligible.
Actual bytes were rehashed against both filename and snapshot identity. The
operation refuses symlink paths, non-APFS filesystems, writable files, pre-existing
hardlinks, nonzero file flags, ACLs and mismatched owner/group or extended
attributes. Extended-attribute values were compared by digest, not exported.

Every applied target preserves owner/group, permissions, nanosecond modification
time, exact extended attributes, empty ACL and zero flags. Its inode, change time
and birth time change; earlier raw filesystem observations remain historical.
Original source object inodes and metadata remain unchanged. Before each atomic
replacement, the tool verifies a temporary clone's bytes/metadata, confirms no
open source/target files, rechecks both original metadata and hashes, and fsyncs a
prepared receipt. It verifies the resulting target and unchanged source again.
No checkpoint content is executed or edited. No temporary candidates remain.

## Reproduce, inspect and reverse

The bounded [tool](../../scripts/deduplicate-checkpoint-objects.py) uses the prior
classified inventory as candidate discovery; current hash, metadata, filesystem
and inactivity checks are mandatory before application. Choose a new receipt
filename for every invocation; existing receipt files are refused.

```bash
python3 scripts/deduplicate-checkpoint-objects.py \
  --receipt outputs/cleanup/artifact-cow/plan-next.json
python3 scripts/deduplicate-checkpoint-objects.py --apply \
  --receipt outputs/cleanup/artifact-cow/applied-next.json
```

The receipt binds the tool and input hashes, exact candidates, prepared target
metadata, applied source/target identities and held reasons. The initial
dry-run receipt (private historical evidence retained in the original checkout) is an
inactivity/count observation from before the final tool's additional prepared
metadata and identity safeguards; the applied receipt controls the actual changes.
Do not treat a later rerun as a request to bypass existing holds.

To replace applied targets with independent-inode copies, retaining their
byte/metadata contracts and repeating admission checks:

```bash
python3 scripts/deduplicate-checkpoint-objects.py --apply \
  --materialize-from outputs/cleanup/artifact-cow/applied-2026-12-06.json \
  --receipt outputs/cleanup/artifact-cow/materialized-next.json
```

This uses `cp -p` into new temporary files and verified atomic replacement; it
makes no claim about physical de-sharing on every macOS storage implementation.
It cannot recreate original inode/change/birth times. Ordinary reads and tools
need no restoration because paths, bytes and supported metadata never disappear.
Objects and their earlier recovery archives remain local, Git-ignored evidence;
this pass does not establish offsite backup or permit broader retention pruning.

## Finder metadata disposition

The December 5 hold (private historical evidence retained in the original checkout)
was a dated open-file observation. On December 6, repeated exact `lsof` checks
returned no descriptors or errors. `docs/.DS_Store` still had the recorded
6,148-byte content hash and matched its already retained compressed recovery
copy byte-for-byte. Git tracking, literal regular-file identity and unchanged
hash/mtime were checked before removing only that metadata file.

The new receipt (private historical evidence retained in the original checkout)
records the applied removal, original mode/mtime, source hash and verified local
gzip recovery mapping. It supersedes the old hold only for this exact removal;
it does not rewrite the historical observation. Finder can regenerate metadata.
To restore the exact old bytes if needed, verify the receipt's archive checksum,
decompress into the absent `docs/.DS_Store` path, and restore its recorded mode
and nanosecond modification time. Refuse an existing target or changed archive.

## Verification and remaining holds

Four disposable APFS tests pass: metadata preservation and COW write isolation;
independent-copy materialization; active, mutable, hardlinked or hash-changed
object refusal; and non-APFS, namespace, symlink, self-reference and xattr-mismatch
refusal. The write-isolation test changes only a disposable clone and confirms
its original source hash remains intact. Live evidence objects are never written.

The coordinating agent can independently rehash the applied source/target pairs,
compare current metadata with the receipt and check distinct single-link inodes.
A later classification snapshot must retain its own hashes and date rather than
relabel earlier captures. Unclassified producers, accountable owners, large
runtime archives, model/dataset provenance and recovery material retain their
existing holds. Read-only directory restrictions are preserved. Use the
[retention procedure](artifact-retention.md) for any further disposition.
