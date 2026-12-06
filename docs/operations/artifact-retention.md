# Artifact inventory and retention

Scope: local generated output, retained engineering evidence and large documentation assets. This policy does not prune application databases, model archives, backups or production storage. Those systems retain their own lifecycle and recovery requirements.

## Inventory safely

From the repository root, run:

```bash
python3 scripts/artifact-inventory.py --top 20
python3 scripts/artifact-inventory.py --files > /tmp/picksports-artifact-inventory.json
```

The command reads filesystem metadata and Git tracking status under `docs/` and `outputs/`. It writes JSON to stdout, never opens artifact contents, does not follow symlinks, and has no delete/apply mode. `--paths` accepts repository-relative directories; `--root` selects another checkout. Partial reads produce `complete: false`, filesystem error details, and a nonzero exit status. Inventory paths and timestamps are local evidence and should be reviewed before sharing.

Logical byte totals differ from `du` allocated disk totals. Modification time is not creation time, retention expiry, source observation time or proof that an artifact is unused. The script does not identify references, duplicates, producers, secrets, recovery dependencies or archive integrity. Review those separately before disposal.

## Initial observation — December 5, 2026

The local metadata scan completed without read errors: 36,076 files, 3,969,522,572 logical bytes, and 3,423 tracked files under `docs/` and `outputs/`. These are metadata observations, not disposal candidates. The largest observed file was an untracked 190,947,235-byte runtime-candidate archive under private checkpoints. Its recovery or evidence value was not classified. Re-run the inventory before any disposition; concurrent cleanup changes can alter counts.

## Classification accounting

The [classification report](artifact-classification.md) and
`scripts/artifact-classification.py` extend metadata inventory with streamed content
hashes, conservative per-file classes, source-hash-bound lexical references,
explicit unknown owners/producers and a compressed complete manifest. The report
records concrete candidates and holds; classification itself authorizes no
deletions. The later [recoverable disposition](artifact-disposition.md) documents
the exact two checkout bodies replaced by verified local archives, retained
controls and the metadata hold. Use a fresh classification snapshot after
integration changes before reviewing another disposition.

## Retention classes

The intervals below are proposed working defaults for new output. They do not expire existing evidence automatically. The release/recovery owner must accept a disposition manifest before removal.

| Class | Examples | Retention and destination | Removal condition |
| --- | --- | --- | --- |
| Current guidance | Setup, current status, owning runbooks | Keep in Git while operational; retire through a reviewed documentation change | Successor carries guidance and open obligations; links checked |
| Required evidence | Release decisions, failed/passing checkpoint proofs, review receipts | Retain through the supported release and applicable audit obligations; keep small indexes/manifests in Git, large bodies in an existing approved artifact store | Release/evidence owner confirms obligations and references are satisfied; no fixed expiry inferred |
| Model and historical provenance | Training reports, immutable snapshots, evaluation evidence | Preserve under the owning model/archive policy; this general cleanup cannot expire them | Owning lifecycle explicitly permits removal without breaking lineage or recovery |
| Recovery material | Backups, keys, restore manifests, rollback dependencies | Existing approved protected recovery storage; retention follows approved RPO/RTO and restore policy | Recovery owner verifies replacement restore and no active dependency |
| Reproducible output | Rebuildable reports and exports with retained inputs/tool versions | Proposed 30 days locally after verified reproduction; retain reproduction recipe and required source identities | Classified as reproducible, no evidence/recovery dependency, reproduction verified |
| Temporary output | Scratch diagnostics, abandoned disposable output | Proposed 7 days after confirmed terminal ownership; use OS temporary storage for new scratch output | No active process, reference, evidence or recovery dependency; owner confirms scope |

Do not blanket-ignore `outputs/`: it contains tracked release decisions and referenced evidence. Existing Git ignore rules already cover private checkpoints, disposable verification checkouts, dependencies and build caches. ESLint also excludes `outputs/production-readiness/private-clean-source/**`: these disposable archived checkouts have independent project configurations and are not current application lint inputs. Add producer-specific rules only after documenting the output class and preserving required indexes. No Git ignore rules or retained artifacts were changed in this inventory pass.

## Controlled disposition

1. Capture a complete metadata inventory and identify the producer, accountable owner, references, classification and replacement location for every candidate.
2. Check incoming references from current docs, decision packets, manifests, model registries, historical identities and recovery procedures. A text search alone cannot prove absence of runtime or external references.
3. For archival, use only an existing authorized storage destination. Copy first; retain relative object location, byte size, SHA-256, source revision and evidence scope in a manifest. Do not store credentials or keys in it.
4. Verify retrieval and checksums from the destination, then update and check all affected references. Never treat temporary `/private/tmp` paths as a durable archive.
5. Review an exact disposition manifest listing each source, class, reason, owner, reference checks, destination/checksum where applicable, and recovery method. Confirm no active process owns it.
6. Remove only the listed disposable sources after that review. Preserve failed epochs and unresolved obligations. Do not use recursive broad cleanup against `outputs/`, storage roots or application data.

Recovery from a mistaken tracked-document retirement uses Git history. Recovery of untracked artifacts requires the verified archive; Git cannot restore them. Failed retrieval or checksum comparison stops disposal. Current release evidence is linked from [current status](../current-status.md).
