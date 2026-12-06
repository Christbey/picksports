#!/usr/bin/env python3
"""Classify local artifacts conservatively; emit evidence, never delete or extract."""

import argparse
from collections import Counter, defaultdict
from datetime import datetime, timezone
import gzip
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
from urllib.parse import unquote

SCHEMA_VERSION = 1
REPORT_DIRECTORY = 'outputs/cleanup/artifact-classification'
TEXT_SUFFIXES = {'.md', '.json', '.jsonl', '.csv', '.txt', '.php', '.py', '.js', '.mjs', '.ts', '.vue', '.yml', '.yaml', '.sh', '.toml'}
MAX_REFERENCE_BYTES = 2 * 1024 * 1024
RULES = {
    'local_metadata': ('Finder directory metadata; independently regenerable, not application evidence.', 'review_metadata_removal'),
    'recovery_sensitive': ('Filename indicates possible recovery/secret material; contents not inspected.', 'retain_recovery_review'),
    'readiness_evidence': ('Readiness namespace retains failed/successful checkpoints and unresolved obligations.', 'retain_evidence'),
    'source_reproduction_candidate': ('Disposable source checkout namespace; reproduction/ownership still unverified.', 'retain_verify_reproduction'),
    'model_historical_provenance': ('Dataset/model/training/archive identity may carry scientific or historical lineage.', 'retain_provenance_review'),
    'historical_documentation': ('Explicit historical/archive namespace; successor obligations must remain traceable.', 'retain_history_review'),
    'current_guidance': ('Documentation outside historical/evidence namespaces remains current until reviewed.', 'retain_in_git'),
    'analysis_evidence': ('Tracked output may substantiate sports analysis or engineering decisions.', 'retain_evidence'),
    'unclassified': ('No sufficient producer/lifecycle evidence; absence of references does not imply unused.', 'retain_classification_review'),
}


def regular_bytes(path, fingerprint_only=False):
    """Refuse symlink replacement and unstable reads instead of following targets."""
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as handle:
        before = os.fstat(handle.fileno())
        if not stat.S_ISREG(before.st_mode):
            raise ValueError('not a regular file')
        if fingerprint_only:
            digest = hashlib.sha256()
            while block := handle.read(1024 * 1024):
                digest.update(block)
            content = digest.hexdigest()
        else:
            content = handle.read(MAX_REFERENCE_BYTES + 1)
            if len(content) > MAX_REFERENCE_BYTES:
                raise ValueError('source exceeds reference scan limit')
        after = os.fstat(handle.fileno())
    if (before.st_size, before.st_mtime_ns, before.st_ino) != (after.st_size, after.st_mtime_ns, after.st_ino):
        raise ValueError('file changed during read')
    return content, before


def classify(path, tracked):
    name = Path(path).name.lower()
    if name == '.ds_store':
        category = 'local_metadata'
    elif name.startswith('.env') or name.endswith(('.key', '.pem', '.sql', '.sqlite', '.dump')):
        category = 'recovery_sensitive'
    elif path.startswith('outputs/production-readiness/private-clean-source/'):
        category = 'source_reproduction_candidate'
    elif path.startswith(('docs/production-readiness/', 'outputs/production-readiness/')):
        category = 'readiness_evidence'
    elif re.search(r'(?:dataset|training|model-artifact|provenance|snapshot)', name):
        category = 'model_historical_provenance'
    elif path.startswith('docs/archive/') or path == 'docs/reference-index-history.md':
        category = 'historical_documentation'
    elif path.startswith('docs/'):
        category = 'current_guidance'
    elif tracked:
        category = 'analysis_evidence'
    else:
        category = 'unclassified'
    rationale, decision = RULES[category]
    return {'class': category, 'retention_decision': decision, 'classification_basis': rationale,
            'producer': 'unknown', 'accountable_owner': 'unassigned', 'disposal_authorized': False}


def git_paths(root, *options):
    return set(filter(None, subprocess.check_output(['git', '-C', str(root), 'ls-files', '-z', *options]).decode().split('\0')))


def collect(root):
    tracked = git_paths(root, '--cached')
    records, exclusions, errors = [], [], []
    for prefix in ['docs', 'outputs']:
        base = root / prefix
        if not base.is_dir() or base.is_symlink():
            errors.append({'path': prefix, 'error': 'missing directory or symlink root'})
            continue
        def walk_error(error):
            errors.append({'path': os.path.relpath(error.filename, root), 'error': 'directory read failed'})
        for directory, dirs, files in os.walk(base, followlinks=False, onerror=walk_error):
            for name in list(dirs):
                path = Path(directory) / name
                relative = path.relative_to(root).as_posix()
                if relative == REPORT_DIRECTORY or path.is_symlink():
                    dirs.remove(name)
                    exclusions.append({'path': relative, 'reason': 'generated report namespace' if relative == REPORT_DIRECTORY else 'symlink not followed'})
            for name in sorted(files):
                path = Path(directory) / name
                relative = path.relative_to(root).as_posix()
                if path.is_symlink():
                    exclusions.append({'path': relative, 'reason': 'symlink not followed'})
                    continue
                try:
                    digest, metadata = regular_bytes(path, fingerprint_only=True)
                    record = {'path': relative, 'bytes': metadata.st_size, 'sha256': digest,
                              'tracked': relative in tracked, 'modified_at_utc': datetime.fromtimestamp(metadata.st_mtime, timezone.utc).isoformat(),
                              **classify(relative, relative in tracked)}
                    records.append(record)
                except (OSError, ValueError):
                    errors.append({'path': relative, 'error': 'regular-file read failed or changed'})
    return sorted(records, key=lambda row: row['path']), exclusions, errors, tracked


def references(root, records, tracked):
    """Bounded lexical repository references; no log snippets or secret values emitted."""
    targets = {row['path'] for row in records}
    parents = set()
    for target in targets:
        parents.update(parent.as_posix() for parent in Path(target).parents if parent.as_posix() != '.')
    source_candidates = tracked | git_paths(root, '--others', '--exclude-standard')
    source_records, edges, omitted = {}, defaultdict(set), Counter()
    for source in sorted(source_candidates):
        if source.startswith(REPORT_DIRECTORY + '/') or source.startswith('outputs/'):
            omitted['artifact_output_content_not_scanned'] += 1
            continue
        path = root / source
        if path.suffix not in TEXT_SUFFIXES and path.name not in {'AGENTS.md', 'README.md'}:
            omitted['non_text_candidate'] += 1
            continue
        try:
            if path.is_symlink() or path.stat().st_size > MAX_REFERENCE_BYTES:
                omitted['symlink_or_over_size_limit'] += 1
                continue
            content, _ = regular_bytes(path)
            text = content.decode('utf-8')
        except (OSError, ValueError, UnicodeError):
            omitted['unreadable_or_non_utf8'] += 1
            continue
        found = set()
        for value in re.findall(r'(?:docs|outputs)/[A-Za-z0-9_./+@=-]+', text):
            value = value.rstrip('.,;:')
            if value in targets or value in parents:
                found.add(value)
        for value in re.findall(r'\]\(([^)\s]+)\)', text):
            value = unquote(value.split('#')[0].strip('<>'))
            if not value or '://' in value or value.startswith(('/', 'mailto:')):
                continue
            candidate = (path.parent / value).resolve()
            if candidate.is_relative_to(root):
                value = candidate.relative_to(root).as_posix()
                if value in targets or value in parents:
                    found.add(value)
        source_records[source] = {'sha256': hashlib.sha256(content).hexdigest(), 'bytes': len(content)}
        for value in found:
            if value != source:
                edges[value].add(source)
    reference_sets = {}
    for row in records:
        exact = set(edges[row['path']])
        exact.discard(row['path'])
        row['exact_reference_count'] = len(exact)
        exact_values = sorted(exact)
        exact_key = hashlib.sha256(json.dumps(exact_values, separators=(',', ':')).encode()).hexdigest()
        reference_sets.setdefault(exact_key, exact_values)
        row['exact_reference_set'] = exact_key
        incoming = set(exact)
        for parent in Path(row['path']).parents:
            incoming.update(edges[parent.as_posix()])
        incoming.discard(row['path'])
        values = sorted(incoming)
        key = hashlib.sha256(json.dumps(values, separators=(',', ':')).encode()).hexdigest()
        reference_sets.setdefault(key, values)
        row['reference_set'] = key
        row['reference_count'] = len(values)
        row['reference_status'] = 'lexical_references_found' if incoming else 'none_found_in_bounded_scan_not_proof_of_disuse'
    return {'sources': source_records, 'reference_sets': reference_sets, 'omitted_sources': dict(omitted), 'maximum_source_bytes': MAX_REFERENCE_BYTES,
            'limits': 'Outputs, opaque archives, binary and oversized sources are not scanned. Exact/prefix literals and relative Markdown links only; runtime/external references and producers are not inferred.'}


def build(root):
    records, exclusions, errors, tracked = collect(root)
    ref = references(root, records, tracked)
    totals = {}
    for row in records:
        total = totals.setdefault(row['class'], {'files': 0, 'bytes': 0, 'referenced_files': 0, 'exact_referenced_files': 0})
        total['files'] += 1
        total['bytes'] += row['bytes']
        total['referenced_files'] += bool(row['reference_count'])
        total['exact_referenced_files'] += bool(row['exact_reference_count'])
    producers = {
        'docs/openapi-v2.json': ('app/Console/Commands/Api/V2OpenApiGenerateCommand.php', '--output=docs/openapi-v2.json'),
        **{'docs/production-readiness/' + name: ('scripts/production-readiness-inventory.py', name)
           for name in ['file-inventory.csv', 'inventory-summary.json', 'configuration-register.csv']},
    }
    for row in records:
        definition = producers.get(row['path'])
        if definition and definition[0] in ref['sources']:
            source, marker = definition
            content, _ = regular_bytes(root / source)
            if marker not in content.decode('utf-8') or hashlib.sha256(content).hexdigest() != ref['sources'][source]['sha256']:
                continue
            row['producer'] = {'defined_writer': source, 'source_sha256': ref['sources'][source]['sha256'],
                               'limit': 'Current source defines this destination; historical execution/reproduction unverified.'}
    identity = hashlib.sha256(json.dumps([(r['path'], r['bytes'], r['sha256']) for r in records], separators=(',', ':')).encode()).hexdigest()
    return {'schema_version': SCHEMA_VERSION, 'observed_at_utc': datetime.now(timezone.utc).isoformat(),
            'source_revision': subprocess.check_output(['git', '-C', str(root), 'rev-parse', 'HEAD']).decode().strip(),
            'complete': not errors, 'errors': errors, 'excluded_entries': sorted(exclusions, key=lambda row: row['path']),
            'scope': ['docs/', 'outputs/'], 'inventory_sha256': identity, 'files': records,
            'reference_scan': ref, 'summary': {'files': len(records), 'bytes': sum(r['bytes'] for r in records),
            'tracked_files': sum(r['tracked'] for r in records), 'classes': dict(sorted(totals.items())),
            'unknown_producers': sum(r['producer'] == 'unknown' for r in records), 'unassigned_owners': len(records), 'authorized_removals': 0},
            'rules': {key: {'basis': value[0], 'decision': value[1]} for key, value in RULES.items()},
            'limits': ['Classes are conservative retention routing, not proof of semantic review or archive validity.',
                       'No archive extracted, code executed, token/configuration value exported, file moved or removed.',
                       'Defined writers are source-backed destinations, not verified historical execution; other producers and all accountable owners remain unknown.',
                       'Source snapshot can change concurrently; the manifest binds each observed file hash, not an atomic repository snapshot.']}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', default=str(Path(__file__).resolve().parents[1]))
    parser.add_argument('--manifest', help='Explicit output file; parent must already exist. Gzip is deterministic for identical JSON bytes.')
    args = parser.parse_args()
    root = Path(args.root).resolve(strict=True)
    result = build(root)
    if args.manifest:
        destination = Path(args.manifest)
        if not destination.parent.is_dir():
            parser.error('manifest parent must already exist')
        if destination.resolve().is_relative_to(root) and not destination.resolve().is_relative_to(root / REPORT_DIRECTORY):
            parser.error('repository manifests must be under the excluded generated report namespace')
        encoded = json.dumps(result, sort_keys=True, separators=(',', ':')).encode() + b'\n'
        if destination.suffix == '.gz':
            encoded = gzip.compress(encoded, mtime=0)
        with destination.open('xb') as handle:
            handle.write(encoded)
    summary = {key: value for key, value in result.items() if key not in {'files', 'reference_scan'}}
    summary['reference_scan_summary'] = {key: value for key, value in result['reference_scan'].items() if key not in {'sources', 'reference_sets'}}
    summary['reference_source_count'] = len(result['reference_scan']['sources'])
    if args.manifest:
        summary['manifest'] = {'path': str(destination), 'sha256': hashlib.sha256(destination.read_bytes()).hexdigest(), 'bytes': destination.stat().st_size}
    print(json.dumps(summary, indent=2, sort_keys=True))
    return 0 if result['complete'] else 1


if __name__ == '__main__':
    sys.exit(main())
