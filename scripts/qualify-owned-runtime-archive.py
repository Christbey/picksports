#!/usr/bin/env python3
"""CI-only actual archive extraction/replay; uses retained data, never trains or activates."""
from __future__ import annotations

import argparse
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import platform
import sys
import time


def module(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    result = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(result)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source', required=True, type=Path)
    parser.add_argument('--qualification-result', required=True, type=Path)
    parser.add_argument('--package', required=True, type=Path)
    parser.add_argument('--destination', required=True, type=Path)
    parser.add_argument('--logs', required=True, type=Path)
    args = parser.parse_args()
    if (sys.implementation.name, sys.version_info[:3], platform.system(), platform.machine()) != ('cpython', (3, 12, 16), 'Linux', 'aarch64'):
        raise ValueError('actual_qualified_linux_arm_target_required_before_archive_replay')
    source = args.source.resolve(strict=True)
    scripts = source / 'scripts'
    sys.path.insert(0, str(scripts))
    packer = module('archive_replay_packer', scripts / 'package-owned-ml-runtime.py')
    extract = module('archive_replay_extractor', scripts / 'extract-owned-ml-runtime.py')
    provision = module('archive_replay_process_boundary', scripts / 'provision-ml-runtime.py')
    if provision.actual_target_errors():
        raise ValueError('actual_archive_replay_target_or_system_dependencies_refused')
    original, receipt, pin = packer.qualified_root(source, args.qualification_result.absolute())
    before = packer.inventory(original)
    result = packer.bounded_json(args.qualification_result, 65536)
    before_hash = hashlib.sha256(json.dumps(before, sort_keys=True).encode()).hexdigest()
    if before_hash != result['relocation']['after_sha256']:
        raise ValueError('qualified_tree_or_retained_fixture_changed')
    manifest_path = args.package / 'runtime-manifest.json'
    manifest = extract.admit_manifest(manifest_path, source)
    if manifest['receipt_sha256'] != pin:
        raise ValueError('archive_does_not_match_this_qualified_prefix')
    logs = args.logs.absolute()
    if logs.exists() or logs.is_symlink() or not logs.parent.is_dir() or logs.parent.is_symlink():
        raise ValueError('new_private_archive_replay_logs_required')
    logs.mkdir(mode=0o700)
    extracted = extract.extract(args.package / 'runtime.tar.gz', manifest_path, source, args.destination)
    (logs / 'extraction.json').write_text(json.dumps(extracted, indent=2) + '\n')
    destination = args.destination.absolute()
    python = destination / 'python/bin/python3.12'
    env = {'PATH': '/usr/bin:/bin', 'HOME': str(logs), 'TMPDIR': str(logs), 'LANG': 'C',
           'PYTHONDONTWRITEBYTECODE': '1', 'PYTHONNOUSERSITE': '1', 'AWS_EC2_METADATA_DISABLED': 'true',
           'OMP_NUM_THREADS': '1', 'OPENBLAS_NUM_THREADS': '1', 'MKL_NUM_THREADS': '1',
           'NUMBA_NUM_THREADS': '1', 'NUMBA_CACHE_DIR': str(logs / 'numba'),
           'PICKSPORTS_ML_RELEASE_ROOT': str(source)}
    deadline = time.monotonic() + 180
    phases = []

    def run(name, command, seconds):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise ValueError('archive_replay_aggregate_deadline')
        log = logs / (name + '.log')
        provision.run_bounded(command, env, log, timeout=min(seconds, remaining), maximum=32768)
        phases.append({'name': name, 'exit_code': 0, 'log_sha256': hashlib.sha256(log.read_bytes()).hexdigest()})

    original_prefix = original / 'python'
    retired = original / 'python.archive-replay-retired'
    extract.publish_noreplace(original_prefix, retired)
    try:
        if original_prefix.exists() or original_prefix.is_symlink():
            raise ValueError('original_runtime_must_be_absent_during_archive_checks')
        run('trusted-bootstrap-envelope', [sys.executable, '-I', '-B', '-S', str(scripts / 'check-owned-runtime-envelope.py'),
            '--source', str(source), '--prefix', str(destination / 'python'),
            '--receipt', str(destination / 'runtime-receipt.json'), '--receipt-sha256', pin], 30)
        run('extracted-prefix-metadata', [str(python), '-I', '-B', str(scripts / 'check-ml-runtime.py'),
            '--source', str(source), '--sport', 'nfl', '--sport', 'mlb',
            '--owned-prefix-receipt', str(destination / 'runtime-receipt.json'),
            '--owned-prefix-receipt-sha256', pin], 30)
        for sport in ['nfl', 'mlb']:
            run('extracted-' + sport + '-cli', [str(python), '-I', '-B', '-m', 'picksports_' + sport + '_ml', '--help'], 30)
        numeric = "import csv,json,sys;from pathlib import Path;import pandas as pd;from picksports_nfl_ml.inference import InferenceBundle;r=Path(sys.argv[1]);b=InferenceBundle.load(r/'run');f=(r/'dataset.csv').open(newline='');row=next(csv.DictReader(f));actual=b.predict(pd.DataFrame([row]))[0];expected=json.loads((r/'expected-output.json').read_text());assert actual==expected;print('retained numeric inference exact after archive extraction')"
        run('retained-numeric-no-new-fit', [str(python), '-I', '-B', '-c', numeric, str(original / 'fixture')], 60)
        if original_prefix.exists() or original_prefix.is_symlink():
            raise ValueError('original_runtime_reappeared_during_archive_checks')
    finally:
        extract.publish_noreplace(retired, original_prefix)
    after = packer.inventory(original)
    if after != before:
        raise ValueError('original_qualified_tree_changed_during_archive_replay')
    proof = {'status': 'ACTUAL_ARCHIVE_EXTRACTION_REPLAY_PASS_NOT_PRODUCTION_OR_FLEET_ACCEPTANCE',
             'archive_sha256': manifest['archive']['sha256'], 'receipt_sha256': pin,
             'manifest_sha256': extract.sha_file(manifest_path, 65536),
             'original_prefix_absent_during_checks': True, 'original_qualified_tree_restored_unchanged': True,
             'retained_numeric_fixture_reused_no_new_training': True, 'activation_performed': False, 'phases': phases}
    (logs / 'result.json').write_text(json.dumps(proof, indent=2) + '\n')
    print(json.dumps(proof))


if __name__ == '__main__':
    main()
