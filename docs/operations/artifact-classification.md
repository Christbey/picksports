# Artifact classification — December 5, 2026

The local `docs/` and `outputs/` tree now has a reproducible per-file retention
classification, including content SHA-256, logical size, Git tracking state,
source references and retention decisions. At classification time, no artifact
was removed, relocated, unpacked or executed. The later
[recoverable local compaction](artifact-disposition.md) separately records applied
checkout-body disposition and retained metadata. Classification is complete for observed regular files;
it does not establish archive validity, actual producer execution, recovery
coverage or permission to dispose of retained evidence.

## Reproduce and inspect

From the repository root, choose a new output name for each snapshot:

```bash
mkdir -p outputs/cleanup/artifact-classification
python3 scripts/artifact-classification.py \
  --manifest outputs/cleanup/artifact-classification/manifest-next.json.gz \
  > outputs/cleanup/artifact-classification/summary-next.json
```

The tool refuses to overwrite a manifest. Its output namespace is excluded from
classification to avoid recursive hashes; the summary binds the compressed
manifest by SHA-256. The manifest binds observed files by path/size/content hash
and records the source revision, which does not imply a clean working tree.
Reference-source hashes and the classifier's own source hash are retained in
`reference_scan.sources`. File reads are streamed for hashing; lexical reference
reads are limited to 2 MiB per source. A partial/unstable read is recorded as an
error and produces a nonzero exit status. Reference omissions and excluded
symlinks are explicit. The tool never follows symlinks, extracts archives or
prints content snippets. Reading hashes does not expose the underlying bytes.

Inspect compressed manifests using Python's `gzip` and `json` libraries. Each
file's `reference_set` resolves to source paths in
`reference_scan.reference_sets`, with each source's content hash in `sources`.
`exact_reference_set` distinguishes direct file references from broad directory
references. Zero references means none found in this bounded lexical scan;
runtime, external, oversized-source and output-to-output references remain
unverified. Existing output/manifest relationships are retained conservatively
rather than treated as absent because their contents were not reference-scanned.

## Initial classified snapshot

The first capture observed **36,079 files / 3,969,545,791 logical bytes**, with no
read errors. Its summary (private historical evidence retained in the original checkout)
binds its compressed manifest (private historical evidence retained in the original checkout).
This is a dated capture; later integration snapshots must retain their own
summaries rather than inherit its hashes or counts.

The later integrated capture has a separate
summary (private historical evidence retained in the original checkout)
and compressed manifest (private historical evidence retained in the original checkout).
It binds the completed local cleanup source; the initial counts below remain
historical observations of the first capture.

After NBA migration and reversible checkout compaction, the
post-compaction summary (private historical evidence retained in the original checkout)
binds its own manifest (private historical evidence retained in the original checkout).
Earlier manifests retain the original loose-file hashes; use the disposition
restore procedure when reproducing those historical filesystem snapshots.

The [December 6 cleanup](artifact-cleanup-2026-12-06.md) retains every checkpoint
object path while consolidating eligible exact duplicates with COW clones, and
removes the separately verified inactive Finder metadata. Its later
classification summary (private historical evidence retained in the original checkout)
and manifest (private historical evidence retained in the original checkout)
bind the CBB integration and post-cleanup files. COW logical byte totals do not
measure physical storage savings; earlier metadata/path observations remain dated.

| Retention class | Files | Logical bytes | Disposition |
| --- | ---: | ---: | --- |
| Readiness evidence | 19,648 | 3,548,664,812 | Retain failed/passing evidence and unresolved obligations |
| Source reproduction candidates | 15,555 | 136,911,869 | Hold until source reproduction and ownership verified |
| Analysis evidence | 689 | 180,359,462 | Retain sports/engineering decision evidence |
| Model/historical provenance | 29 | 101,410,789 | Hold for owning lineage policy |
| Current guidance | 150 | 2,120,446 | Retain in source control |
| Historical documentation | 3 | 43,679 | Preserve successor obligations and historical navigation |
| Possible recovery/sensitive material | 4 | 28,586 | Hold for recovery/security review; contents not exported |
| Local metadata candidate | 1 | 6,148 | Exact metadata-only review candidate; no automatic removal |

Four files have current source-defined writers: `docs/openapi-v2.json` maps to
`app/Console/Commands/Api/V2OpenApiGenerateCommand.php`; the three readiness
inventory ledgers map to `scripts/production-readiness-inventory.py`. Definitions
are source-hash bound and destination-marker checked. This is not proof of the
historical process that produced their existing bytes. Other producers and all
accountable human owners remain unknown; the manifest makes that gap explicit.

## Concrete next dispositions

- `docs/.DS_Store` is the only identified independently regenerable metadata
  candidate (6,148 bytes). It carries no application semantics, but broad
  directory references and the exact disposition still require review. It was
  not removed.
- `outputs/production-readiness/private-clean-source/source121-nq234i5k/` and
  `source121-zb435rnz/` together account for the source reproduction class.
  Their bounded `terminal.json` records respectively describe materialization
  and refusal; neither proves unused ownership or a complete reproducible
  replacement. Preserve their intent/terminal records and verify reconstructing
  the exact source/assets before considering checkout-body archival or removal.
- Large readiness archives, including the approximately 191 MB runtime candidate,
  remain evidence/recovery candidates. Their compression, age and untracked state
  do not justify deletion. Verify archive manifests, source binding, retrieval
  and unresolved release obligations before proposing a destination or disposal.
- Dataset/model-named artifacts retain lineage holds. The filename-based class
  is conservative routing, not a scientific-quality finding.

**Classification-stage removals: zero.** The later [disposition](artifact-disposition.md)
replaces only the two exact checkout bodies with fully verified local archives;
original controls remain, and `.DS_Store` is held after an open-file observation.
No arbitrary seven-/thirty-day expiry was applied
to existing files. Follow the [retention procedure](artifact-retention.md) for an
exact owner-reviewed disposition manifest and verified retrieval before archival
or removal. This pass completes the classification accounting, while producer
attribution, human ownership, reproduction and durable archival remain explicit
next actions.
