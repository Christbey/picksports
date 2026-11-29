#!/usr/bin/env python3
"""Hosted/runtime-only source provenance controls; no fit or artifact loading."""
import argparse
import hashlib
import os
from pathlib import Path
import sys


def expected_source_hash(root, sport, period=False):
    package = root / 'ml' / sport
    if period:
        paths = [package / 'pyproject.toml', package / 'requirements.lock.txt', *sorted((package / 'config').glob('*.yaml')), *sorted((package / 'src').rglob('*.py'))]
    else:
        paths = [package / 'Dockerfile', package / 'pyproject.toml', package / 'requirements.lock.txt']
        if sport == 'mlb':
            paths.extend(sorted((package / 'config').rglob('*.yaml')))
        paths.extend(sorted((package / 'src').rglob('*.py')))
    digest = hashlib.sha256()
    for path in paths:
        digest.update(path.relative_to(package).as_posix().encode('utf-8'))
        digest.update(b'\0')
        digest.update(path.read_bytes())
        if period:
            digest.update(b'\0')
    return digest.hexdigest()


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--source', type=Path, required=True)
    args = parser.parse_args()
    from picksports_nfl_ml import pipeline as nfl
    from picksports_mlb_ml import pipeline as mlb
    from picksports_mlb_ml import periods
    modules = [nfl, mlb, periods]
    for module in modules:
        if not Path(module.__file__).resolve().is_relative_to(Path(sys.prefix).resolve()):
            raise ValueError('Requires actual noneditable installed modules under the selected venv')
    original = os.environ.get('PICKSPORTS_ML_RELEASE_ROOT')
    try:
        os.environ['PICKSPORTS_ML_RELEASE_ROOT'] = str(args.source.resolve())
        for module, sport, period in [(nfl, 'nfl', False), (mlb, 'mlb', False), (periods, 'mlb', True)]:
            if module._source_hash() != expected_source_hash(args.source.resolve(), sport, period):
                raise ValueError('Installed provenance differs from the independently computed release source digest')
        for invalid in [None, str(args.source / 'does-not-exist')]:
            if invalid is None:
                os.environ.pop('PICKSPORTS_ML_RELEASE_ROOT', None)
            else:
                os.environ['PICKSPORTS_ML_RELEASE_ROOT'] = invalid
            for module in modules:
                try:
                    module._source_hash()
                except ValueError:
                    continue
                raise AssertionError('Missing or wrong release root was accepted')
    finally:
        if original is None:
            os.environ.pop('PICKSPORTS_ML_RELEASE_ROOT', None)
        else:
            os.environ['PICKSPORTS_ML_RELEASE_ROOT'] = original
    print('Noneditable provenance: all three real source hashes passed; six missing/wrong-root refusals passed; no fit performed.')


if __name__ == '__main__':
    main()
