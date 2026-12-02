"""Receipt admission for a complete owned PBS prefix; never installs or imports ML."""
import hashlib
import json
from pathlib import Path
import stat
import time

PBS_SHA256 = '518e24b37e356775d82d5609cd9d48e27e211381a39ae416381ba696bf76c25c'
PBS_BYTES = 29463499
RECEIPT_LIMIT = 16 * 1024 * 1024
PREFIX_FILE_LIMIT = 201326592
ADMISSION_INPUTS = ['scripts/check-ml-runtime.py', 'scripts/ml_owned_prefix.py',
                    'scripts/seal-owned-ml-prefix.py', 'scripts/ml_runtime_source.py',
                    'scripts/ml_runtime_contract.py', 'scripts/provision-ml-runtime.py',
                    'scripts/prepare-ml-runtime-wheelhouse.py', 'scripts/verify-ml-runtime-wheelhouse.py',
                    'scripts/inspect-pbs-archive.py', 'scripts/ml_runtime_tar.py']


def sha_file(path, limit, deadline=None):
    if path.is_symlink() or not path.is_file() or path.stat().st_size > limit:
        raise ValueError('owned_prefix_regular_file_required')
    digest = hashlib.sha256()
    total = 0
    with path.open('rb') as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b''):
            if deadline is not None and time.monotonic() > deadline:
                raise ValueError('owned_prefix_hash_deadline')
            total += len(chunk)
            if total > limit:
                raise ValueError('owned_prefix_file_budget')
            digest.update(chunk)
    return digest.hexdigest()


def inventory(prefix):
    prefix = Path(prefix)
    if prefix.is_symlink() or not prefix.is_dir():
        raise ValueError('owned_prefix_topology')
    root = prefix.resolve()
    result = {}
    total = 0
    deadline = time.monotonic() + 15
    paths = []
    for path in prefix.rglob('*'):
        if len(paths) >= 40000 or time.monotonic() > deadline:
            raise ValueError('owned_prefix_inventory_budget_or_deadline')
        paths.append(path)
    for path in sorted(paths):
        if time.monotonic() > deadline:
            raise ValueError('owned_prefix_hash_deadline')
        relative = path.relative_to(prefix).as_posix()
        mode = stat.S_IMODE(path.lstat().st_mode)
        if len(result) >= 40000 or mode & 0o7000:
            raise ValueError('owned_prefix_inventory_budget_or_mode')
        if path.is_symlink():
            target = path.readlink()
            if target.is_absolute() or not path.resolve(strict=True).is_relative_to(root) or not path.resolve(strict=True).is_file():
                raise ValueError('owned_prefix_link_escape')
            result[relative] = {'kind': 'symlink', 'target': str(target)}
        elif path.is_dir():
            result[relative] = {'kind': 'directory', 'mode': mode}
        elif path.is_file():
            size = path.stat().st_size
            if size > PREFIX_FILE_LIMIT:
                raise ValueError('owned_prefix_file_budget')
            total += size
            if total > 2 * 1024 ** 3:
                raise ValueError('owned_prefix_aggregate_budget')
            result[relative] = {'kind': 'file', 'bytes': size, 'mode': mode, 'sha256': sha_file(path, PREFIX_FILE_LIMIT, deadline)}
        else:
            raise ValueError('owned_prefix_special_file')
    return result


def receipt_data(prefix, source, manifest_sha256):
    from ml_runtime_source import source_bindings, committed_runtime_lock
    lock, records = committed_runtime_lock(source)
    if len(records) != 34 or len(manifest_sha256) != 64 or any(c not in '0123456789abcdef' for c in manifest_sha256):
        raise ValueError('fixed34_manifest_pin_required')
    return {'schema': 1, 'kind': 'complete_owned_pbs_prefix',
            'archive': {'sha256': PBS_SHA256, 'bytes': PBS_BYTES},
            'wheelhouse_manifest_sha256': manifest_sha256,
            'source_bindings': source_bindings(source),
            'runtime_admission_inputs': {name: sha_file(source / name, 2 * 1024 ** 2) for name in ADMISSION_INPUTS},
            'lock_sha256': sha_file(lock, 65536),
            'interpreter_sha256': sha_file((prefix / 'bin/python3.12').resolve(), 128 * 1024 ** 2),
            'prefix_inventory': inventory(prefix), 'activation_performed': False}


def verify(prefix, source, receipt, expected_sha256, *, full_inventory=False):
    # expected SHA must come from the reviewed build/release binding, not this file.
    if len(expected_sha256) != 64 or any(c not in '0123456789abcdef' for c in expected_sha256):
        raise ValueError('owned_prefix_receipt_pin_required')
    if sha_file(receipt, RECEIPT_LIMIT) != expected_sha256:
        raise ValueError('owned_prefix_receipt_hash_mismatch')
    with receipt.open('rb') as stream:
        raw = stream.read(RECEIPT_LIMIT + 1)
    if len(raw) > RECEIPT_LIMIT or hashlib.sha256(raw).hexdigest() != expected_sha256:
        raise ValueError('owned_prefix_receipt_changed')
    data = json.loads(raw)
    if data.get('schema') != 1 or data.get('kind') != 'complete_owned_pbs_prefix' or data.get('archive') != {'sha256': PBS_SHA256, 'bytes': PBS_BYTES}:
        raise ValueError('owned_prefix_receipt_kind')
    from ml_runtime_source import source_bindings, committed_runtime_lock
    lock, records = committed_runtime_lock(source)
    if len(records) != 34 or data.get('source_bindings') != source_bindings(source) or data.get('lock_sha256') != sha_file(lock, 65536):
        raise ValueError('owned_prefix_release_or_lock_mismatch')
    if data.get('runtime_admission_inputs') != {name: sha_file(source / name, 2 * 1024 ** 2) for name in ADMISSION_INPUTS}:
        raise ValueError('owned_prefix_admission_source_mismatch')
    prefix = prefix.resolve(strict=True)
    executable = prefix / 'bin/python3.12'
    if not executable.resolve(strict=True).is_relative_to(prefix) or sha_file(executable.resolve(strict=True), 128 * 1024 ** 2) != data.get('interpreter_sha256'):
        raise ValueError('owned_prefix_interpreter_mismatch')
    if full_inventory and inventory(prefix) != data.get('prefix_inventory'):
        raise ValueError('owned_prefix_inventory_changed')
    return data
