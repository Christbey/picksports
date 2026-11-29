#!/usr/bin/env python3
"""Read-only deployment metadata admission. Never imports application/scientific modules."""
import argparse
import hashlib
import importlib.metadata
import importlib.util
import json
from pathlib import Path
import platform
import re
import sys


REQUIRED_PACKAGES = {'numpy', 'scipy', 'pandas', 'scikit-learn', 'pyarrow', 'xgboost-cpu', 'optuna', 'shap', 'pip', 'setuptools', 'wheel'}


def parse_lock(lock):
    if lock.is_symlink() or not lock.is_file() or lock.stat().st_size > 65536:
        raise ValueError('invalid_dependency_inventory')
    lines = lock.read_text().splitlines()
    if len(lines) > 128:
        raise ValueError('invalid_dependency_inventory')
    records = {}
    for line in lines:
        if not line.strip() or line.lstrip().startswith('#'):
            continue
        match = re.fullmatch(r'([a-zA-Z0-9_.-]+)==([^ ]+) --hash=sha256:[0-9a-f]{64}', line)
        if not match:
            raise ValueError('invalid_dependency_inventory')
        name = re.sub(r'[-_.]+', '-', match[1]).lower()
        if name in records:
            raise ValueError('duplicate_dependency_identity')
        records[name] = {'version': match[2]}
    if not REQUIRED_PACKAGES.issubset(records) or 'xgboost' in records or any(name.startswith(('nvidia-', 'cuda-')) for name in records):
        raise ValueError('required_dependency_missing')
    return records


def validate_installed_closure(root, records, prefix):
    # The admitted runtime contains the pinned pip/build tools. This parser is used
    # only after their metadata admission, never by the bare offline provisioner.
    for name, record in records.items():
        if importlib.metadata.version(name) != record['version']:
            raise ValueError('dependency_version_mismatch')
        distribution = importlib.metadata.distribution(name)
        if not Path(distribution.locate_file('')).resolve().is_relative_to(prefix):
            raise ValueError('dependency_outside_venv')
        record['requires_dist'] = distribution.requires or []
    sys.path.insert(0, str(Path(__file__).resolve().parent))
    try:
        import ml_runtime_contract
        roots = ml_runtime_contract.source_roots(root)[0]
        required, missing, _ = ml_runtime_contract.dependency_graph(records, roots)
        if missing or set(required) != set(records):
            raise ValueError('dependency_closure_mismatch')
    finally:
        sys.path.pop(0)


def inspect(root, sports, owned_prefix_receipt=None, owned_prefix_receipt_sha256=None):
    if (sys.implementation.name, sys.version_info[:3], platform.system(), platform.machine()) != ('cpython', (3, 12, 16), 'Linux', 'aarch64'):
        raise ValueError('unsupported_interpreter')
    prefix = Path(sys.prefix).resolve()
    if owned_prefix_receipt is None:
        if owned_prefix_receipt_sha256 is not None or sys.prefix == sys.base_prefix:
            raise ValueError('isolated_versioned_venv_required')
    else:
        if sys.prefix != sys.base_prefix or not owned_prefix_receipt_sha256:
            raise ValueError('complete_owned_prefix_required')
        sys.path.insert(0, str(Path(__file__).resolve().parent))
        try:
            from ml_owned_prefix import verify
            verify(prefix, root, owned_prefix_receipt, owned_prefix_receipt_sha256, full_inventory=True)
        finally:
            sys.path.pop(0)
        import encodings
        for origin in [sys.executable, encodings.__file__, json.__file__, __import__('pathlib').__file__]:
            if not Path(origin).resolve().is_relative_to(prefix):
                raise ValueError('owned_prefix_stdlib_or_interpreter_escape')
    lock = root / 'ml/runtime/requirements-linux-aarch64-cp312.lock'
    records = parse_lock(lock)
    validate_installed_closure(root, records, prefix)
    count = 0
    for sport in sports:
        module = 'picksports_' + sport + '_ml'
        spec = importlib.util.find_spec(module)
        if spec is None or spec.origin is None:
            raise ValueError('application_package_missing')
        installed = Path(spec.origin).parent
        if not installed.resolve().is_relative_to(prefix) or installed.is_symlink():
            raise ValueError('application_package_outside_venv')
        expected = root / 'ml' / sport / 'src' / module
        def inventory(directory):
            result = {}
            total = 0
            for path in sorted(directory.rglob('*.py')):
                if path.is_symlink() or not path.is_file() or path.stat().st_size > 2 * 1024 * 1024:
                    raise ValueError('invalid_application_source')
                total += path.stat().st_size
                if len(result) >= 128 or total > 32 * 1024 * 1024:
                    raise ValueError('application_source_budget')
                result[path.relative_to(directory).as_posix()] = hashlib.sha256(path.read_bytes()).hexdigest()
            if not result:
                raise ValueError('application_source_missing')
            return result
        if inventory(expected) != inventory(installed):
            raise ValueError('application_source_mismatch')
        count += 1
    return {'status': 'ready', 'sports': sorted(sports), 'packages': count, 'scope': 'metadata_and_receipt_bound_file_hashes_no_import_or_numeric_canary' if owned_prefix_receipt else 'metadata_only_no_import_or_numeric_canary'}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--source', type=Path, required=True)
    parser.add_argument('--sport', choices=['nfl', 'mlb'], action='append', required=True)
    parser.add_argument('--owned-prefix-receipt', type=Path)
    parser.add_argument('--owned-prefix-receipt-sha256')
    args = parser.parse_args()
    try:
        result = inspect(args.source.resolve(), sorted(set(args.sport)), args.owned_prefix_receipt, args.owned_prefix_receipt_sha256)
    except Exception as error:
        # Never print paths, environment, raw exception text or installed metadata.
        reason = str(error) if isinstance(error, ValueError) and re.fullmatch('[a-z_]+', str(error)) else 'runtime_metadata_refused'
        print(json.dumps({'status': 'refused', 'reason': reason}))
        return 1
    print(json.dumps(result))
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
