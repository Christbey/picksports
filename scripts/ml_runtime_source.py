"""Standard-library release inventory shared by downloader and bare offline provisioner."""
from pathlib import Path
import hashlib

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
    inputs.append(root / 'scripts/install-ml-packages.sh')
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
