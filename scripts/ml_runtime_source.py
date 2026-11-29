"""Standard-library release inventory shared by downloader and bare offline provisioner."""
from pathlib import Path
import hashlib
import re

TARGET = {
    'implementation_name': 'cpython', 'implementation_version': '3.12.16',
    'os_name': 'posix', 'platform_machine': 'aarch64',
    'platform_python_implementation': 'CPython', 'platform_system': 'Linux',
    'python_full_version': '3.12.16', 'python_version': '3.12', 'sys_platform': 'linux',
    # These production fields were not observed. Refuse any marker depending on them.
    'platform_release': '', 'platform_version': '', 'extra': '',
}


def source_bindings(root):
    root = Path(root)
    inputs = []
    for sport in ['mlb', 'nfl']:
        prefix = root / 'ml' / sport
        inputs.extend(prefix / name for name in ['pyproject.toml', 'requirements.lock.txt', 'README.md', 'Dockerfile'])
        for name in ['src', 'config']:
            directory = prefix / name
            if directory.is_symlink() or not directory.is_dir():
                raise ValueError('Application source/config directory is missing or symlinked')
            selected = []
            for path in sorted(directory.rglob('*')):
                if path.is_symlink():
                    raise ValueError('Application source inventory must not contain symlinks')
                if any(part == '__pycache__' or part.endswith(('.egg-info', '.dist-info')) for part in path.relative_to(directory).parts):
                    continue
                if not path.is_file() or path.suffix == '.pyc':
                    continue
                if path.suffix not in ['.py', '.json', '.yaml', '.yml', '.toml', '.txt', '.typed']:
                    raise ValueError('Unreviewed application package input type')
                selected.append(path)
            if not selected or (name == 'src' and not any(path.suffix == '.py' for path in selected)):
                raise ValueError('Application source/config inventory is empty')
            inputs.extend(selected)
    inputs.extend([root / 'scripts/install-ml-packages.sh', root / 'ml/runtime/requirements-linux-aarch64-cp312.lock'])
    if len(inputs) > 128:
        raise ValueError('Application release source inventory exceeds its bound')
    result = {}
    total = 0
    for path in inputs:
        if path.is_symlink() or not path.is_file() or path.stat().st_size > 2 * 1024 * 1024:
            raise ValueError('Source input must be a bounded regular file')
        total += path.stat().st_size
        if total > 32 * 1024 * 1024:
            raise ValueError('Release source input bytes exceeded')
        result[path.relative_to(root).as_posix()] = hashlib.sha256(path.read_bytes()).hexdigest()
    return result


def committed_runtime_lock(root):
    path = Path(root) / 'ml/runtime/requirements-linux-aarch64-cp312.lock'
    if path.is_symlink() or not path.is_file() or path.stat().st_size > 65536:
        raise ValueError('Committed runtime lock must be a bounded regular file')
    with path.open('rb') as stream:
        raw = stream.read(65537)
    if len(raw) > 65536:
        raise ValueError('Committed runtime lock exceeds byte budget')
    records = {}
    for line in raw.decode('ascii').splitlines():
        match = re.fullmatch(r'([a-z0-9]+(?:-[a-z0-9]+)*)==([A-Za-z0-9_.!+-]+) --hash=sha256:([0-9a-f]{64})', line)
        if not match or match[1] in records or len(records) >= 128:
            raise ValueError('Committed runtime lock must have unique canonical exact hash pins')
        records[match[1]] = {'version': match[2], 'sha256': match[3]}
    required = {'numpy', 'scipy', 'pandas', 'scikit-learn', 'pyarrow', 'xgboost-cpu', 'optuna', 'shap', 'pip', 'setuptools', 'wheel'}
    if not required.issubset(records) or 'xgboost' in records or any(name.startswith(('nvidia-', 'cuda-')) for name in records):
        raise ValueError('Committed runtime lock is missing required CPU scientific/build closure')
    canonical = ''.join(f"{name}=={record['version']} --hash=sha256:{record['sha256']}\n" for name, record in sorted(records.items())).encode('ascii')
    if raw != canonical:
        raise ValueError('Committed runtime lock must use exact canonical bytes')
    return path, records


def assert_committed_records(root, records):
    path, expected = committed_runtime_lock(root)
    actual = {name: {'version': record['version'], 'sha256': record['sha256']} for name, record in records.items()}
    if actual != expected:
        raise ValueError('Runtime artifact differs from the exact committed dependency hash pins')
    return path
