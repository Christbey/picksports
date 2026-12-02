#!/usr/bin/env python3
"""Extract a release-pinned runtime into a fresh destination; never execute or activate it."""
from __future__ import annotations

import argparse
from contextlib import contextmanager
import ctypes
import gzip
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import platform
import posixpath
import re
import shutil
import sys
import tarfile
import time
from uuid import uuid4

sys.path.insert(0, str(Path(__file__).resolve().parent))
from ml_owned_prefix import PREFIX_FILE_LIMIT, RECEIPT_LIMIT, sha_file, verify
from ml_runtime_source import source_bindings
from ml_worker import source_hash
from ml_runtime_tar import BoundedRuntimeTarInfo

ARCHIVE_LIMIT = 512 * 1024**2
FILE_BYTES_LIMIT = 2 * 1024**3 + RECEIPT_LIMIT
STREAM_LIMIT = FILE_BYTES_LIMIT + 128 * 1024**2
ENTRY_LIMIT = 40002
TARGET = {'implementation': 'cpython', 'version': '3.12.16', 'system': 'Linux', 'machine': 'aarch64'}


def bounded_json(path, limit):
    if path.is_symlink() or not path.is_file() or path.stat().st_size > limit:
        raise ValueError('runtime_manifest_topology_or_budget')
    return json.loads(path.read_bytes())


def digest(value):
    return isinstance(value, str) and re.fullmatch('[a-f0-9]{64}', value) is not None


def admit_manifest(path, source):
    manifest = bounded_json(path, 65536)
    archive = manifest.get('archive', {})
    if (manifest.get('schema') != 1 or manifest.get('kind') != 'complete_owned_pbs_runtime_archive_v1'
            or manifest.get('target') != TARGET or manifest.get('activation_performed') is not False
            or not digest(manifest.get('receipt_sha256')) or not digest(manifest.get('qualification_result_sha256'))
            or not digest(archive.get('sha256'))
            or type(archive.get('bytes')) is not int or not 1 <= archive['bytes'] <= ARCHIVE_LIMIT
            or type(archive.get('expanded_file_bytes')) is not int or not 1 <= archive['expanded_file_bytes'] <= FILE_BYTES_LIMIT
            or type(archive.get('entries')) is not int or not 3 <= archive['entries'] <= ENTRY_LIMIT):
        raise ValueError('runtime_manifest_contract_refused')
    if (manifest.get('source_bindings') != source_bindings(source)
            or manifest.get('packager_sha256') != sha_file(source / 'scripts/package-owned-ml-runtime.py', 65536)
            or manifest.get('model_source_hashes') != {sport: source_hash(source / 'ml' / sport, sport) for sport in ['nfl', 'mlb']}):
        raise ValueError('runtime_manifest_release_mismatch')
    return manifest


def verify_archive(path, manifest, deadline):
    if (path.is_symlink() or not path.is_file() or path.stat().st_size != manifest['archive']['bytes']
            or sha_file(path, ARCHIVE_LIMIT, deadline) != manifest['archive']['sha256']):
        raise ValueError('runtime_archive_pin_mismatch')


class BoundedTarInfo(BoundedRuntimeTarInfo):
    pass

@contextmanager
def open_tar(path, deadline):
    class Limited:
        total = 0
        def __init__(self, stream):
            self.stream = stream
        def read(self, size=-1):
            if not 0 <= size <= PREFIX_FILE_LIMIT or time.monotonic() > deadline:
                raise ValueError('runtime_archive_stream_deadline_or_request')
            data = self.stream.read(size)
            self.total += len(data)
            if self.total > STREAM_LIMIT or time.monotonic() > deadline:
                raise ValueError('runtime_archive_expansion_budget_or_deadline')
            return data
    with path.open('rb') as stream, gzip.GzipFile(fileobj=stream, mode='rb') as expanded:
        with tarfile.open(fileobj=Limited(expanded), mode='r|', tarinfo=BoundedTarInfo) as archive:
            yield archive


def identity(member):
    return (member.name.rstrip('/'), member.type, member.mode, member.size, member.linkname)


def inspect_archive(path, manifest, deadline):
    entries = {}
    file_bytes = 0
    with open_tar(path, deadline) as archive:
        for member in archive:
            name = member.name.rstrip('/')
            parts = PurePosixPath(name)
            if (not name or len(name) > 4096 or '\\' in name or re.search('[\x00-\x1f\x7f]', name)
                    or parts.is_absolute() or '..' in parts.parts or str(parts) != name
                    or (name != 'runtime-receipt.json' and parts.parts[0] != 'python')
                    or name in entries or len(entries) >= ENTRY_LIMIT):
                raise ValueError('runtime_archive_member_path_or_count')
            if member.mode & ~0o777 or not (member.isfile() or member.isdir() or member.issym()):
                raise ValueError('runtime_archive_member_type_or_mode')
            if name == 'runtime-receipt.json' and not member.isfile():
                raise ValueError('runtime_archive_receipt_must_be_regular')
            if member.isfile():
                maximum = RECEIPT_LIMIT if name == 'runtime-receipt.json' else PREFIX_FILE_LIMIT
                if not 0 <= member.size <= maximum:
                    raise ValueError('runtime_archive_member_size')
                file_bytes += member.size
                if file_bytes > manifest['archive']['expanded_file_bytes']:
                    raise ValueError('runtime_archive_file_bytes_exceeded')
            if member.issym():
                target = member.linkname
                resolved = posixpath.normpath(posixpath.join(str(parts.parent), target))
                if (not target or len(target) > 4096 or target.startswith('/') or '\\' in target
                        or re.search('[\x00-\x1f\x7f]', target) or not resolved.startswith('python/')):
                    raise ValueError('runtime_archive_symlink_escape')
            entries[name] = member
    if len(entries) != manifest['archive']['entries'] or file_bytes != manifest['archive']['expanded_file_bytes']:
        raise ValueError('runtime_archive_inventory_mismatch')
    if 'python' not in entries or not entries['python'].isdir() or 'runtime-receipt.json' not in entries or 'python/bin/python3.12' not in entries:
        raise ValueError('runtime_archive_required_entries_missing')
    for name, member in entries.items():
        for parent in PurePosixPath(name).parents:
            if str(parent) == '.':
                continue
            if str(parent) not in entries or not entries[str(parent)].isdir():
                raise ValueError('runtime_archive_parent_must_be_explicit_directory')
        if member.issym():
            seen = {name}
            target = posixpath.normpath(posixpath.join(str(PurePosixPath(name).parent), member.linkname))
            while target in entries and entries[target].issym():
                if target in seen or len(seen) > 32:
                    raise ValueError('runtime_archive_symlink_cycle')
                seen.add(target)
                target = posixpath.normpath(posixpath.join(str(PurePosixPath(target).parent), entries[target].linkname))
            if target not in entries or not entries[target].isfile():
                raise ValueError('runtime_archive_symlink_target_must_be_regular')
    return entries


def publish_noreplace(staging, destination):
    """Use the host's exclusive atomic directory rename; there is no replacing fallback."""
    libc = ctypes.CDLL(None, use_errno=True)
    if sys.platform == 'linux':
        function = getattr(libc, 'renameat2', None)
        if function is None:
            raise ValueError('exclusive_runtime_publication_unavailable')
        function.argtypes = [ctypes.c_int, ctypes.c_char_p, ctypes.c_int, ctypes.c_char_p, ctypes.c_uint]
        function.restype = ctypes.c_int
        result = function(-100, os.fsencode(staging), -100, os.fsencode(destination), 1)
    elif sys.platform == 'darwin':
        # Native inert archive tests use Darwin's equivalent; actual runtime admission requires Linux.
        function = getattr(libc, 'renamex_np', None)
        if function is None:
            raise ValueError('exclusive_runtime_publication_unavailable')
        function.argtypes = [ctypes.c_char_p, ctypes.c_char_p, ctypes.c_uint]
        function.restype = ctypes.c_int
        result = function(os.fsencode(staging), os.fsencode(destination), 4)
    else:
        raise ValueError('exclusive_runtime_publication_unavailable')
    if result != 0:
        code = ctypes.get_errno()
        raise OSError(code, os.strerror(code))


def extract(archive_path, manifest_path, source, destination):
    if (sys.implementation.name != 'cpython' or sys.version_info[:2] < (3, 9)
            or platform.system() != 'Linux' or platform.machine() != 'aarch64'):
        raise ValueError('actual_linux_arm_bootstrap_required')
    source = source.resolve(strict=True)
    destination = destination.absolute()
    if destination.exists() or destination.is_symlink() or not destination.parent.is_dir() or destination.parent.is_symlink():
        raise ValueError('new_owned_runtime_destination_required')
    destination = destination.parent.resolve(strict=True) / destination.name
    if (destination == source or source.is_relative_to(destination)
            or (destination.is_relative_to(source) and destination != source / '.ml-runtime')):
        raise ValueError('runtime_destination_overlaps_release_root')
    manifest_pin = sha_file(manifest_path, 65536)
    manifest = admit_manifest(manifest_path, source)
    deadline = time.monotonic() + 180
    verify_archive(archive_path, manifest, deadline)
    entries = inspect_archive(archive_path, manifest, deadline)
    reserve = 2684354560
    if shutil.disk_usage(destination.parent).free < manifest['archive']['expanded_file_bytes'] + reserve:
        raise ValueError('runtime_extraction_free_space_reserve')
    os.umask(0o077)
    staging = destination.with_name(destination.name + '.staging-' + str(uuid4()))
    staging.mkdir(mode=0o700)
    with open_tar(archive_path, deadline) as archive:
        observed = set()
        for member in archive:
            name = member.name.rstrip('/')
            if name not in entries or identity(member) != identity(entries[name]) or name in observed:
                raise ValueError('runtime_archive_changed_between_passes')
            observed.add(name)
            target = staging / name
            if member.isdir():
                target.mkdir(mode=0o700)
            elif member.isfile():
                total = 0
                with archive.extractfile(member) as incoming, target.open('xb') as output:
                    while True:
                        if time.monotonic() > deadline:
                            raise ValueError('runtime_extraction_deadline')
                        block = incoming.read(min(1048576, member.size - total + 1))
                        if not block:
                            break
                        total += len(block)
                        if total > member.size:
                            raise ValueError('runtime_extraction_file_budget')
                        output.write(block)
                if total != member.size:
                    raise ValueError('runtime_extraction_short_member')
                target.chmod(member.mode)
        if set(observed) != set(entries):
            raise ValueError('runtime_archive_member_disappeared')
    # Links are created only after every regular file and directory has been admitted.
    for name, member in entries.items():
        if member.issym():
            (staging / name).symlink_to(member.linkname)
    for name, member in sorted(entries.items(), reverse=True):
        if member.isdir():
            (staging / name).chmod(member.mode)
    verify(staging / 'python', source, staging / 'runtime-receipt.json', manifest['receipt_sha256'], full_inventory=True)
    verify_archive(archive_path, manifest, deadline)
    if destination.exists() or destination.is_symlink() or time.monotonic() > deadline:
        raise ValueError('runtime_destination_changed_or_deadline')
    result = {'status': 'extracted_hash_verified_not_activated', 'archive_sha256': manifest['archive']['sha256'],
              'receipt_sha256': manifest['receipt_sha256'], 'manifest_sha256': manifest_pin,
              'interpreter': str(destination / 'python/bin/python3.12'), 'activation_performed': False}
    with (staging / 'extraction-result.json').open('x') as stream:
        json.dump(result, stream, sort_keys=True)
        stream.write('\n')
        stream.flush()
        os.fsync(stream.fileno())
    if sha_file(manifest_path, 65536) != manifest_pin:
        raise ValueError('runtime_release_pin_changed')
    publish_noreplace(staging, destination)
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--archive', required=True, type=Path)
    parser.add_argument('--manifest', required=True, type=Path)
    parser.add_argument('--source', required=True, type=Path)
    parser.add_argument('--destination', required=True, type=Path)
    args = parser.parse_args()
    print(json.dumps(extract(args.archive, args.manifest, args.source, args.destination)))


if __name__ == '__main__':
    main()
