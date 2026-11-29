"""Resolve the real release inputs for source and noneditable installations."""
import hashlib
import os
from pathlib import Path


def release_package_root(module_file: Path, sport: str) -> Path:
    module = 'picksports_' + sport + '_ml'
    installed = module_file.resolve().parent
    configured = os.environ.get('PICKSPORTS_ML_RELEASE_ROOT')
    if configured:
        release = Path(configured)
        if not release.is_absolute() or release.is_symlink() or not release.is_dir():
            raise ValueError('A real absolute ML release root is required')
        root = release / 'ml' / sport
    else:
        root = module_file.resolve().parents[2]
        if root / 'src' / module != installed:
            raise ValueError('Installed ML packages require PICKSPORTS_ML_RELEASE_ROOT')
    for ancestor in [root, root / 'src', root / 'src' / module, root / 'config']:
        if ancestor.is_symlink() or not ancestor.is_dir():
            raise ValueError('ML release source layout is missing or symlinked')
    for name in ['Dockerfile', 'pyproject.toml', 'requirements.lock.txt']:
        path = root / name
        if path.is_symlink() or not path.is_file() or path.stat().st_size > 2 * 1024 * 1024:
            raise ValueError('ML release descriptor is missing or unbounded')

    def inventory(directory):
        records = {}
        total = 0
        for path in sorted(directory.rglob('*')):
            if path.is_symlink():
                raise ValueError('ML source inventory contains a symlink')
            if not path.is_file() or path.suffix != '.py':
                continue
            total += path.stat().st_size
            if path.stat().st_size > 2 * 1024 * 1024 or total > 32 * 1024 * 1024 or len(records) >= 128:
                raise ValueError('ML source inventory exceeds its bound')
            records[path.relative_to(directory).as_posix()] = hashlib.sha256(path.read_bytes()).hexdigest()
        if not records:
            raise ValueError('ML source inventory is empty')
        return records

    if inventory(installed) != inventory(root / 'src' / module):
        raise ValueError('Installed ML source differs from the selected release')
    # Configuration is also hashed by period provenance. Bound it before callers read.
    total = 0
    config_files = 0
    for path in (root / 'config').rglob('*'):
        if path.is_symlink():
            raise ValueError('ML release configuration contains a symlink')
        if path.is_file():
            config_files += 1
            if config_files > 128:
                raise ValueError('ML release configuration count exceeds its bound')
            total += path.stat().st_size
            if path.stat().st_size > 2 * 1024 * 1024 or total > 32 * 1024 * 1024:
                raise ValueError('ML release configuration exceeds its bound')
    if not config_files:
        raise ValueError('ML release configuration is missing')
    return root
