#!/usr/bin/env python3
"""Verify all owned executable/stdlib bytes using the trusted bootstrap, before executing them."""
from __future__ import annotations

import argparse
import json
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parent))
from ml_owned_prefix import verify


def check(prefix, source, receipt, pin):
    if prefix.is_symlink() or prefix.parent.is_symlink() or not prefix.is_dir():
        raise ValueError('owned_runtime_envelope_root_alias_refused')
    data = verify(prefix, source, receipt, pin, full_inventory=True)
    return {'status': 'envelope_verified_without_runtime_execution', 'receipt_sha256': pin,
            'prefix_entries': len(data['prefix_inventory']),
            'scope': 'data_only_no_owned_interpreter_or_scientific_import'}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--prefix', required=True, type=Path)
    parser.add_argument('--source', required=True, type=Path)
    parser.add_argument('--receipt', required=True, type=Path)
    parser.add_argument('--receipt-sha256', required=True)
    args = parser.parse_args()
    try:
        result = check(args.prefix, args.source, args.receipt, args.receipt_sha256)
    except Exception:
        print(json.dumps({'status': 'refused', 'reason': 'owned_runtime_envelope_refused'}))
        return 1
    print(json.dumps(result))
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
