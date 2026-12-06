# Recoverable local artifact compaction — December 5, 2026

The [December 6 follow-on](artifact-cleanup-2026-12-06.md) supersedes the Finder
metadata hold below after fresh inactivity/recovery checks and records separate
path-preserving object consolidation. The checkout compaction and restoration
obligations in this dated report remain unchanged.

This follow-on cleanup replaced exactly two terminal, untracked disposable source
checkout bodies with verified local recovery archives. It did not remove their
control logs, materialization intent, terminal outcomes, historical results,
application data or scientific evidence. The earlier classification snapshots
remain dated observations of the original loose files.

## Applied scope and result

| Checkout under `outputs/production-readiness/private-clean-source/` | Loose files | Original logical bytes | Recovery archive bytes |
| --- | ---: | ---: | ---: |
| `source121-nq234i5k/checkout` | 8,471 | 65,671,270 | 40,295,928 |
| `source121-zb435rnz/checkout` | 6,991 | 61,598,039 | 37,064,031 |
| Total | 15,462 | 127,269,309 | 77,359,959 |

The body-versus-archive reduction is **49,909,350 logical bytes**, before receipts
and directory allocation. This is not a measurement of filesystem free space.
The disposition summary (private historical evidence retained in the original checkout)
and two applied receipts (private historical evidence retained in the original checkout)
(second checkout (private historical evidence retained in the original checkout))
bind exact archive paths/checksums, source inventory hashes, restored counts and
97 preserved control-file hashes. Prepared and verification receipts also remain
in that directory. Each original owner directory has `checkout.archived.json`
with the recovery mapping; original intent/terminal/control paths remain intact.

The archives live in the existing ignored local
`outputs/production-readiness/private-checkpoints/artifact-cleanup/` namespace.
They are content-addressed, mode `0600`, machine-dependent recovery copies, not
an offsite backup or a new production recovery guarantee. Preserve them while any
original source path or historical evidence depends on recovery. Git cannot
restore these ignored archives.

## Admission and verification

The user requested continued artifact cleanup; the coordinating agent reviewed
this exact two-checkout compaction before application. The reusable
[compaction tool](../../scripts/compact-disposable-checkout.py) accepts only these
two names, requires terminal ownership records with absent recorded execution
groups, refuses tracked source paths, symlinks/devices and sensitive/recovery
filenames, and checks remote configurations for credential-bearing URLs. The
original terminal states are source-only materialization and refusal; neither is
reclassified as a passing build, completed source review or production readiness.

The tool captured every path, file content hash, byte size, file/directory mode
and nanosecond modification time. It copied each compressed archive to its final
local destination, reread its checksum, restored every member to a disposable
directory without executing it, and compared the complete restored catalog. It
then rechecked original hashes and open-file absence, wrote a prepared recovery
receipt, atomically renamed the exact checkout, and checked again before removing
only its enumerated files/directories. Retained control hashes were verified
unchanged. Ownership, ACLs and extended attributes are not certified by this
restore contract; no symlinks or other unsupported entry types were admitted.

An independent coordinating-agent readback checked both archive hashes, embedded
catalog hashes, all 15,462 file hashes, member catalogs/modes/modification seconds
and 97 preserved control hashes. Four fixture tests cover exact modes/mtime
roundtrips, stable receipt naming, active/changed source refusal, allowlist,
symlink/tracked/terminal refusal and sensitive filenames. Those checks do not
establish predictive quality or production deployment.

## Restore an original checkout

From the repository root, choose an absent destination. To restore the historical
original path, use:

```bash
python3 scripts/compact-disposable-checkout.py source121-nq234i5k \
  --restore outputs/production-readiness/private-clean-source/source121-nq234i5k/checkout
python3 scripts/compact-disposable-checkout.py source121-zb435rnz \
  --restore outputs/production-readiness/private-clean-source/source121-zb435rnz/checkout
```

Restore refuses an existing destination and validates the sidecar-bound archive
checksum, member catalog, file hashes, modes and nanosecond modification times.
It does not run source, Git hooks, package managers, tests or application commands.
Use a different absent path for an inspection copy. Original absolute paths in
immutable historical reports remain historical evidence; restore the exact path
when those tools need to inspect it again. Do not overwrite a current checkout or
replace missing archives with a newer source revision.

Default compaction creates/verifies an archive and verification receipt; only
`--apply` removes a newly admitted checkout body. The tool refuses existing
receipts/sidecars rather than silently repeating a completed disposition. Current
completed checkouts should be restored or inspected through `--restore`, not
recompacted automatically.

## Held metadata and remaining artifacts

`docs/.DS_Store` remains in place. An open descriptor was observed during its
final removal check, so this pass did not remove it. Its
held receipt (private historical evidence retained in the original checkout)
records the original hash and a verified 307-byte compressed local recovery copy.
Later probes can differ; the receipt records an observation, not a permanent
claim that the file is open. Removing 6,148 bytes did not justify interfering with
an active owner.

Large runtime/readiness archives, failed epochs, model/dataset provenance and
possible recovery material remain retained. This narrowly verified source-body
compaction is not authority to prune other evidence or apply arbitrary age-based
expiry. Continue through [classification](artifact-classification.md) and the
[retention procedure](artifact-retention.md); actual producer attribution,
accountable ownership and offsite recovery for the broader evidence store remain
open.
