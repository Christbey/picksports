#!/usr/bin/env python3
"""Read-only filesystem metadata inventory; never infer disposal authority."""

import argparse
import json
import os
from pathlib import Path
import subprocess
import sys
from datetime import datetime, timezone


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', default=str(Path(__file__).resolve().parents[1]))
    parser.add_argument('--paths', nargs='+', default=['docs', 'outputs'])
    parser.add_argument('--top', type=int, default=20)
    parser.add_argument('--files', action='store_true', help='Include every file metadata record')
    args = parser.parse_args()
    if args.top < 0:
        parser.error('--top must be nonnegative')
    root = Path(args.root).resolve(strict=True)
    tracked = set(subprocess.check_output(['git', '-C', str(root), 'ls-files', '-z']).decode().split('\0'))
    records, errors, seen = [], [], set()
    for selected in args.paths:
        relative = Path(selected)
        if relative.is_absolute() or '..' in relative.parts:
            parser.error('--paths must be repository-relative without parent traversal')
        target = root / relative
        if target.is_symlink() or not target.resolve().is_relative_to(root):
            parser.error('Inventory roots must be inside the repository and not symlinks')
        if not target.is_dir():
            parser.error(f'Inventory directory does not exist: {selected}')
        def onerror(error):
            errors.append({'path': os.path.relpath(error.filename, root), 'error': error.strerror})
        for directory, dirs, files in os.walk(target, followlinks=False, onerror=onerror):
            dirs[:] = sorted(d for d in dirs if not (Path(directory) / d).is_symlink())
            for name in sorted(files):
                path = Path(directory) / name
                key = path.relative_to(root).as_posix()
                if key in seen:
                    continue
                seen.add(key)
                try:
                    stat = path.lstat()
                    if path.is_symlink() or not path.is_file():
                        continue
                    records.append({'path': key, 'bytes': stat.st_size, 'tracked': key in tracked,
                                    'modified_at_utc': datetime.fromtimestamp(stat.st_mtime, timezone.utc).isoformat()})
                except OSError as error:
                    errors.append({'path': key, 'error': error.strerror})
    groups = {}
    for record in records:
        group = '/'.join(record['path'].split('/')[:2])
        totals = groups.setdefault(group, {'files': 0, 'bytes': 0, 'tracked_files': 0})
        totals['files'] += 1
        totals['bytes'] += record['bytes']
        totals['tracked_files'] += int(record['tracked'])
    result = {'observed_at_utc': datetime.now(timezone.utc).isoformat(), 'paths': args.paths,
              'scope': 'File metadata only; no content, reference analysis, retention classification, deletion or symlink traversal. Byte counts are logical file sizes, not allocated disk usage. Concurrent changes can affect observations.',
              'complete': not errors, 'errors': errors, 'total_files': len(records),
              'total_bytes': sum(r['bytes'] for r in records),
              'tracked_files': sum(r['tracked'] for r in records),
              'groups': dict(sorted(groups.items())),
              'largest_files': sorted(records, key=lambda r: (-r['bytes'], r['path']))[:args.top]}
    if args.files:
        result['files'] = sorted(records, key=lambda r: r['path'])
    print(json.dumps(result, indent=2))
    return 0 if not errors else 1


if __name__ == '__main__':
    sys.exit(main())
