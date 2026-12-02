#!/usr/bin/env python3
"""Package an already qualified owned runtime; never install, activate or train."""
from __future__ import annotations

import argparse
import gzip
import hashlib
import json
import os
from pathlib import Path
import platform
import re
import stat
import sys
import tarfile
import time

sys.path.insert(0, str(Path(__file__).resolve().parent))
from ml_owned_prefix import RECEIPT_LIMIT, inventory, sha_file, verify
from ml_runtime_source import source_bindings
from ml_worker import source_hash

ARCHIVE_LIMIT = 512 * 1024**2
EXPANDED_LIMIT = 2 * 1024**3 + RECEIPT_LIMIT
PHASES = ['fixed34-producer', 'offline-fixed34-install', 'offline-app-install',
          'single-existing-synthetic-builder', 'seal-prefix'] + [
    label + '-' + phase for label in ['before', 'after']
    for phase in ['elf-loader', 'preflight', 'provenance', 'nfl-cli', 'mlb-cli', 'retained-numeric']]


def bounded_json(path, maximum):
    if path.is_symlink() or not path.is_file() or path.stat().st_size > maximum:
        raise ValueError('runtime_packaging_json_budget_or_topology')
    return json.loads(path.read_bytes())


class ArchiveSink:
    def __init__(self, stream):
        self.stream = stream
        self.bytes = 0
        self.digest = hashlib.sha256()

    def write(self, data):
        if self.bytes + len(data) > ARCHIVE_LIMIT:
            raise ValueError('runtime_archive_compressed_budget')
        count = self.stream.write(data)
        if count != len(data):
            raise ValueError('runtime_archive_short_write')
        self.bytes += count
        self.digest.update(data)
        return count

    def flush(self):
        self.stream.flush()


class CheckedReader:
    def __init__(self, stream, deadline):
        self.stream = stream
        self.deadline = deadline
        self.bytes = 0
        self.digest = hashlib.sha256()

    def read(self, size):
        if time.monotonic() > self.deadline or not 0 <= size <= 1024**2:
            raise ValueError('runtime_archive_read_budget')
        data = self.stream.read(size)
        self.bytes += len(data)
        self.digest.update(data)
        return data


def qualified_root(source, result_path):
    result = bounded_json(result_path, 65536)
    root = result_path.parent / 'B'
    if result.get('status') != 'OWNED_PREFIX_RELOCATED_SCOPE_PASS_NOT_FLEET_ACCEPTANCE':
        raise ValueError('scoped_runtime_qualification_required')
    if result.get('interpreter') != str(root / 'python/bin/python3.12') or (root.parent / 'A').exists() or (root.parent / 'A').is_symlink():
        raise ValueError('actual_relocated_runtime_required')
    relocation = result.get('relocation', {})
    digest = relocation.get('before_sha256')
    if (relocation.get('original_root_absent') is not True
            or not isinstance(digest, str) or re.fullmatch('[a-f0-9]{64}', digest) is None
            or relocation.get('after_sha256') != digest
            or not isinstance(relocation.get('entries'), int) or not 1 <= relocation['entries'] <= 40000):
        raise ValueError('runtime_relocation_receipt_refused')
    phases = result.get('phases', [])
    if not isinstance(phases, list) or [p.get('name') for p in phases] != PHASES:
        raise ValueError('complete_runtime_qualification_phases_required')
    for phase in phases:
        if phase.get('exit_code') != 0 or sha_file(root.parent / 'logs' / (phase['name'] + '.log'), 1048576) != phase.get('log_sha256'):
            raise ValueError('runtime_qualification_log_mismatch')
    pin = result.get('receipt_sha256', '')
    receipt = root / 'runtime-receipt.json'
    verify(root / 'python', source, receipt, pin, full_inventory=True)
    return root, receipt, pin


def package(source, result_path, output):
    if (sys.implementation.name, sys.version_info[:3], platform.system(), platform.machine()) != ('cpython', (3, 12, 16), 'Linux', 'aarch64'):
        raise ValueError('actual_qualified_arm_runtime_target_required')
    source = source.resolve(strict=True)
    result_path = result_path.absolute()
    output = output.absolute()
    if output.exists() or output.is_symlink() or output.parent.is_symlink() or not output.parent.is_dir():
        raise ValueError('new_runtime_package_destination_required')
    root, receipt, receipt_pin = qualified_root(source, result_path)
    output = output.parent.resolve(strict=True) / output.name
    if output.is_relative_to(root.parent.resolve()) or output.is_relative_to(source):
        raise ValueError('runtime_package_must_not_mutate_qualified_source')
    prefix = root / 'python'
    expected = inventory(prefix)
    expanded = sum(v.get('bytes', 0) for v in expected.values()) + receipt.stat().st_size
    if expanded > EXPANDED_LIMIT:
        raise ValueError('runtime_archive_expanded_budget')
    os.umask(0o077)
    output.mkdir(mode=0o700)
    archive = output / 'runtime.tar.gz'
    deadline = time.monotonic() + 180
    with archive.open('xb') as stream:
        sink = ArchiveSink(stream)
        with gzip.GzipFile(filename='', mode='wb', fileobj=sink, mtime=0, compresslevel=6) as compressed:
            with tarfile.open(fileobj=compressed, mode='w|', format=tarfile.PAX_FORMAT) as tar:
                entries = [('python', prefix, {'kind': 'directory', 'mode': stat.S_IMODE(prefix.stat().st_mode)})]
                entries.extend(('python/' + name, prefix / name, record) for name, record in sorted(expected.items()))
                entries.append(('runtime-receipt.json', receipt, {'kind': 'file', 'mode': 0o600,
                                'bytes': receipt.stat().st_size, 'sha256': receipt_pin}))
                for name, path, record in entries:
                    if time.monotonic() > deadline:
                        raise ValueError('runtime_archive_deadline')
                    info = tarfile.TarInfo(name)
                    info.mode = record.get('mode', 0o777)
                    info.mtime = info.uid = info.gid = 0
                    if record['kind'] == 'directory':
                        info.type = tarfile.DIRTYPE
                        tar.addfile(info)
                    elif record['kind'] == 'symlink':
                        info.type = tarfile.SYMTYPE
                        info.linkname = record['target']
                        tar.addfile(info)
                    else:
                        descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW)
                        with os.fdopen(descriptor, 'rb') as incoming:
                            current = os.fstat(incoming.fileno())
                            if not stat.S_ISREG(current.st_mode) or current.st_size != record['bytes'] or stat.S_IMODE(current.st_mode) != record['mode']:
                                raise ValueError('runtime_archive_source_changed')
                            info.size = record['bytes']
                            reader = CheckedReader(incoming, deadline)
                            tar.addfile(info, reader)
                            if reader.bytes != record['bytes'] or reader.digest.hexdigest() != record['sha256']:
                                raise ValueError('runtime_archive_source_hash_changed')
        sink.flush()
        os.fsync(stream.fileno())
    if inventory(prefix) != expected or sha_file(receipt, RECEIPT_LIMIT) != receipt_pin:
        raise ValueError('runtime_archive_source_changed')
    manifest = {'schema': 1, 'kind': 'complete_owned_pbs_runtime_archive_v1',
                'archive': {'sha256': sink.digest.hexdigest(), 'bytes': sink.bytes,
                            'expanded_file_bytes': expanded, 'entries': len(entries)},
                'receipt_sha256': receipt_pin,
                'source_bindings': source_bindings(source),
                'model_source_hashes': {sport: source_hash(source / 'ml' / sport, sport) for sport in ['nfl', 'mlb']},
                'qualification_result_sha256': sha_file(result_path, 65536),
                'packager_sha256': sha_file(Path(__file__), 65536),
                'target': {'implementation': 'cpython', 'version': '3.12.16', 'system': 'Linux', 'machine': 'aarch64'},
                'scope': 'qualified_runtime_packaging_only_not_production_or_fleet_acceptance',
                'activation_performed': False}
    with (output / 'runtime-manifest.json.part').open('x') as stream:
        json.dump(manifest, stream, sort_keys=True, indent=2)
        stream.write('\n')
        stream.flush()
        os.fsync(stream.fileno())
    os.replace(output / 'runtime-manifest.json.part', output / 'runtime-manifest.json')
    return manifest


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source', required=True, type=Path)
    parser.add_argument('--qualification-result', required=True, type=Path)
    parser.add_argument('--output', required=True, type=Path)
    args = parser.parse_args()
    result = package(args.source, args.qualification_result, args.output)
    print(json.dumps({'status': 'packaged_not_activated', 'archive': result['archive'],
                      'receipt_sha256': result['receipt_sha256']}))


if __name__ == '__main__':
    main()
