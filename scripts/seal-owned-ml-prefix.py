#!/usr/bin/env python3
"""Seal a fully installed but unactivated PBS prefix; no install/download performed."""
import argparse
import hashlib
import importlib.util
import importlib.metadata
import json
from pathlib import Path
import platform
import sys

sys.path.insert(0, str(Path(__file__).resolve().parent))

from ml_owned_prefix import ADMISSION_INPUTS, PBS_BYTES, PBS_SHA256, inventory, receipt_data, sha_file
from ml_runtime_source import committed_runtime_lock, source_bindings


def admission_inputs(source):
    return {name: sha_file(source / name, 2 * 1024 ** 2) for name in ADMISSION_INPUTS}


def seal(prefix, source, archive, manifest, manifest_sha256, receipt):
    if (sys.implementation.name, sys.version_info[:3], platform.system(), platform.machine()) != ('cpython', (3, 12, 16), 'Linux', 'aarch64'):
        raise ValueError('unsupported_target')
    if prefix.is_symlink() or not prefix.is_dir() or prefix.resolve() != Path(sys.prefix).resolve() or sys.prefix != sys.base_prefix:
        raise ValueError('actual_complete_prefix_required')
    if archive.stat().st_size != PBS_BYTES or sha_file(archive, PBS_BYTES) != PBS_SHA256:
        raise ValueError('pinned_archive_required')
    if receipt.exists() or receipt.is_symlink() or not receipt.parent.is_dir() or receipt.parent.is_symlink() or receipt.absolute().is_relative_to(prefix.absolute()):
        raise ValueError('new_external_receipt_required')
    # Verify interpreter and every untouched base/stdlib file against the same
    # pinned immutable tar payload, not merely an asserted archive label.
    extract_spec = importlib.util.spec_from_file_location('owned_pbs_archive', source / 'scripts/inspect-pbs-archive.py')
    extract = importlib.util.module_from_spec(extract_spec)
    extract_spec.loader.exec_module(extract)
    payload = extract.load(archive)
    entries, _ = extract.inspect(payload)
    with extract.open_tar(payload) as tar:
        for member in tar:
            relative = member.name.rstrip('/').removeprefix('python/')
            if relative.startswith('lib/python3.12/site-packages/') or relative.startswith('bin/pip'):
                continue  # Exact locked distribution validation covers replaced bootstrap tools.
            target = prefix / relative
            if member.isfile():
                digest = hashlib.sha256()
                stream = tar.extractfile(member)
                for chunk in iter(lambda: stream.read(1024 * 1024), b''):
                    digest.update(chunk)
                if sha_file(target, 128 * 1024 ** 2) != digest.hexdigest():
                    raise ValueError('base_or_stdlib_not_from_pinned_archive')
            elif member.issym():
                if not target.is_symlink() or str(target.readlink()) != member.linkname:
                    raise ValueError('base_link_not_from_pinned_archive')
    # Reuse real fixed-artifact admission, including immutable source/full-lock pins.
    spec = importlib.util.spec_from_file_location('owned_prefix_provision_contract', source / 'scripts/provision-ml-runtime.py')
    provisioner = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(provisioner)
    admitted, _, _ = provisioner.verify_inputs(manifest, manifest_sha256, source)
    lock, records = committed_runtime_lock(source)
    if len(records) != 34 or admitted['preparation_mode'] != 'fixed_committed_lock':
        raise ValueError('exact_fixed34_artifact_required')
    # Same metadata and package/source equality checker; defer receipt mode until
    # receipt exists, but target/prefix/dependency origin checks still run below.
    import encodings
    import pathlib
    for origin in [sys.executable, encodings.__file__, json.__file__, pathlib.__file__]:
        if not Path(origin).resolve().is_relative_to(prefix.resolve()):
            raise ValueError('stdlib_or_interpreter_escape')
    expected = set(records) | {'picksports-nfl-ml', 'picksports-mlb-ml'}
    import re
    distributions = list(importlib.metadata.distributions())
    names = [re.sub(r'[-_.]+', '-', d.metadata['Name']).lower() for d in distributions]
    if len(names) != len(set(names)) or set(names) != expected:
        raise ValueError('exact_installed_distribution_set_required')
    for distribution in distributions:
        if not Path(distribution.locate_file('')).resolve().is_relative_to(prefix.resolve()):
            raise ValueError('distribution_escape')
    data = receipt_data(prefix, source, manifest_sha256)
    raw = (json.dumps(data, sort_keys=True, indent=2) + '\n').encode()
    if len(raw) > 16 * 1024 ** 2:
        raise ValueError('receipt_budget')
    with receipt.open('xb') as output:
        output.write(raw)
    receipt.chmod(0o600)
    digest = hashlib.sha256(raw).hexdigest()
    check_spec = importlib.util.spec_from_file_location('owned_prefix_metadata_probe', source / 'scripts/check-ml-runtime.py')
    checker = importlib.util.module_from_spec(check_spec)
    check_spec.loader.exec_module(checker)
    # A failure leaves the unactivated receipt for diagnosis; no ready result.
    checker.inspect(source, ['nfl', 'mlb'], receipt, digest)
    return digest


def main():
    parser = argparse.ArgumentParser()
    for name in ['prefix', 'source', 'archive', 'manifest', 'receipt']:
        parser.add_argument('--' + name, type=Path, required=True)
    parser.add_argument('--manifest-sha256', required=True)
    args = parser.parse_args()
    digest = seal(args.prefix, args.source, args.archive, args.manifest, args.manifest_sha256, args.receipt)
    print(json.dumps({'status': 'sealed_unactivated', 'receipt_sha256': digest}))


if __name__ == '__main__':
    main()
