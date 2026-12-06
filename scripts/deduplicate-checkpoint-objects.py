#!/usr/bin/env python3
"""APFS copy-on-write consolidation of exact read-only checkpoint objects, preserving paths."""
import argparse
import ctypes
from datetime import datetime, timezone
import gzip
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

PREFIX = Path('outputs/production-readiness/private-checkpoints')
MINIMUM_BYTES = 1_000_000


def digest(path):
    h = hashlib.sha256()
    with path.open('rb') as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b''):
            h.update(block)
    return h.hexdigest()


def require_apfs(path):
    if os.uname().sysname != 'Darwin':
        raise ValueError('APFS clone operation requires Darwin')
    class StatFs(ctypes.Structure):
        _fields_ = [('bsize', ctypes.c_uint32), ('iosize', ctypes.c_int32),
                    ('counts', ctypes.c_uint64 * 5), ('fsid', ctypes.c_int32 * 2),
                    ('owner', ctypes.c_uint32), ('type', ctypes.c_uint32),
                    ('flags', ctypes.c_uint32), ('subtype', ctypes.c_uint32),
                    ('name', ctypes.c_char * 16), ('tail', ctypes.c_char * 4096)]
    libc = ctypes.CDLL(None, use_errno=True)
    info = StatFs()
    if libc.statfs(os.fsencode(path), ctypes.byref(info)) != 0 or info.name != b'apfs':
        raise ValueError('APFS filesystem not established')


def clone(source, destination):
    libc = ctypes.CDLL(None, use_errno=True)
    function = libc.clonefile
    function.argtypes = [ctypes.c_char_p, ctypes.c_char_p, ctypes.c_int]
    function.restype = ctypes.c_int
    if function(os.fsencode(source), os.fsencode(destination), 0):
        raise OSError(ctypes.get_errno(), 'clonefile failed')


def inactive(*paths):
    result = subprocess.run(['/usr/sbin/lsof', '-nP', '--', *map(str, paths)], capture_output=True)
    if result.returncode != 1 or result.stdout or result.stderr:
        raise ValueError('open-file absence not established')


def metadata(path):
    s = path.lstat()
    if not path.is_file() or path.is_symlink() or s.st_nlink != 1 or s.st_mode & 0o222 or s.st_flags:
        raise ValueError('object must be read-only, single-link, regular and flag-free')
    # Empty ACLs only. Opaque xattr values are compared by digest, never exported.
    if len(subprocess.check_output(['/bin/ls', '-lde', str(path)]).splitlines()) != 1:
        raise ValueError('ACL object unsupported')
    names = subprocess.check_output(['/usr/bin/xattr', str(path)]).decode().splitlines()
    attrs = {}
    for name in names:
        value = subprocess.check_output(['/usr/bin/xattr', '-px', name, str(path)])
        attrs[name] = hashlib.sha256(bytes.fromhex(value.decode())).hexdigest()
    return {'device': s.st_dev, 'inode': s.st_ino, 'bytes': s.st_size,
            'uid': s.st_uid, 'gid': s.st_gid, 'mode': s.st_mode & 0o7777,
            'mtime_ns': s.st_mtime_ns, 'xattr_sha256': attrs, 'flags': 0, 'acl': 'none', 'nlink': 1}


def same_payload_metadata(a, b):
    return all(a[k] == b[k] for k in ['bytes', 'uid', 'gid', 'mode', 'mtime_ns', 'xattr_sha256', 'flags', 'acl', 'nlink'])


def object_path(root, relative):
    p = Path(relative)
    if p.is_absolute() or '..' in p.parts or not p.is_relative_to(PREFIX) or 'objects' not in p.parts[len(PREFIX.parts):] or not re.fullmatch('[0-9a-f]{64}', p.name):
        raise ValueError('outside checkpoint hash-object namespace')
    path = root / p
    if path.resolve() != path:
        raise ValueError('nonliteral object path')
    return path


def replace_object(root, source_relative, target_relative, expected_sha, materialize=False, check_inactive=inactive):
    source = object_path(root, source_relative)
    target = object_path(root, target_relative)
    if source == target:
        raise ValueError('source and target must be distinct paths')
    require_apfs(target)
    before_source, before_target = metadata(source), metadata(target)
    if before_source['device'] == before_target['device'] and before_source['inode'] == before_target['inode']:
        raise ValueError('source and target must have independent inodes')
    if before_source['uid'] != before_target['uid'] or before_source['gid'] != before_target['gid'] or before_source['xattr_sha256'] != before_target['xattr_sha256']:
        raise ValueError('incompatible ownership or xattrs')
    if source.name != expected_sha or target.name != expected_sha or digest(source) != expected_sha or digest(target) != expected_sha:
        raise ValueError('object hash mismatch')
    check_inactive(source, target)
    fd, tempname = tempfile.mkstemp(prefix='.cow-candidate-', dir=target.parent)
    os.close(fd)
    candidate = Path(tempname)
    candidate.unlink()
    try:
        if materialize:
            subprocess.run(['/bin/cp', '-p', str(target), str(candidate)], check=True, capture_output=True)
        else:
            clone(source, candidate)
        candidate.chmod(before_target['mode'])
        original_atime = target.stat().st_atime_ns
        os.utime(candidate, ns=(original_atime, before_target['mtime_ns']))
        after = metadata(candidate)
        if not same_payload_metadata(before_target, after) or after['inode'] in {before_source['inode'], before_target['inode']} or digest(candidate) != expected_sha:
            raise ValueError('candidate differs from target metadata or content')
        check_inactive(source, target)
        if metadata(source) != before_source or metadata(target) != before_target or digest(source) != expected_sha or digest(target) != expected_sha:
            raise ValueError('object changed during verification')
        os.utime(candidate, ns=(original_atime, before_target['mtime_ns']))
        os.replace(candidate, target)
        result = metadata(target)
        if not same_payload_metadata(before_target, result) or digest(target) != expected_sha or metadata(source) != before_source:
            raise ValueError('post-replacement verification failed')
        return {'source': source_relative, 'target': target_relative, 'sha256': expected_sha,
                'before': before_target, 'after': result, 'source_metadata': before_source,
                'operation': 'independent_copy' if materialize else 'apfs_cow_clone', 'verified': True}
    finally:
        candidate.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--root', default=str(Path(__file__).resolve().parents[1]))
    parser.add_argument('--inventory', default='outputs/cleanup/artifact-classification/manifest-2026-12-05-nba.json.gz')
    parser.add_argument('--receipt', required=True, help='New receipt; existing file is refused')
    parser.add_argument('--apply', action='store_true')
    parser.add_argument('--materialize-from', help='Applied receipt whose targets should receive independent-inode copies; physical de-sharing is not measured')
    args = parser.parse_args()
    root = Path(args.root).resolve(strict=True)
    receipt = Path(args.receipt)
    if receipt.exists() or not receipt.parent.is_dir():
        parser.error('receipt must be a new file in an existing directory')
    tracked = set(subprocess.check_output(['git', '-C', str(root), 'ls-files', '-z']).decode().split('\0'))
    pairs = []
    if args.materialize_from:
        for row in json.loads(Path(args.materialize_from).read_text())['applied']:
            pairs.append((row['source'], row['target'], row['sha256']))
    else:
        manifest = json.loads(gzip.decompress((root / args.inventory).read_bytes()))
        groups = {}
        for row in manifest['files']:
            if row['bytes'] < MINIMUM_BYTES or row['path'] in tracked:
                continue
            try:
                p = object_path(root, row['path'])
                metadata(p)
            except (ValueError, OSError, subprocess.SubprocessError):
                continue
            groups.setdefault((row['sha256'], row['bytes']), []).append(row['path'])
        for (sha, _), paths in sorted(groups.items()):
            for target in sorted(paths)[1:]:
                pairs.append((sorted(paths)[0], target, sha))
    result = {'schema_version': 1, 'observed_at_utc': datetime.now(timezone.utc).isoformat(),
              'candidate_pairs': len(pairs), 'candidates': [{'source': source, 'target': target, 'sha256': sha} for source, target, sha in pairs],
              'tool_sha256': digest(Path(__file__).resolve()), 'input_sha256': digest(Path(args.materialize_from) if args.materialize_from else root / args.inventory), 'prepared': [], 'applied': [], 'held': [], 'dry_run': not args.apply,
              'limits': 'All paths, bytes, owner/group, mode, mtime, xattrs, empty ACLs and flags retained. Inodes/ctime/birthtime change. APFS COW independent write semantics; physical allocation/free-space savings not measured. Local evidence retention remains required.'}
    with receipt.open('x') as stream:
        for source, target, sha in pairs:
            if source in tracked or target in tracked:
                result['held'].append({'target': target, 'reason': 'tracked source/target'})
                continue
            try:
                if args.apply:
                    result['prepared'].append({'source': source, 'target': target, 'sha256': sha, 'target_metadata': metadata(object_path(root, target))})
                    stream.seek(0)
                    json.dump(result, stream, indent=2, sort_keys=True)
                    stream.truncate()
                    stream.flush()
                    os.fsync(stream.fileno())
                    result['applied'].append(replace_object(root, source, target, sha, materialize=bool(args.materialize_from)))
                else:
                    inactive(object_path(root, source), object_path(root, target))
            except (ValueError, OSError, subprocess.SubprocessError) as error:
                result['held'].append({'target': target, 'reason': str(error)})
            stream.seek(0)
            json.dump(result, stream, indent=2, sort_keys=True)
            stream.truncate()
            stream.flush()
            os.fsync(stream.fileno())
        stream.seek(0)
        json.dump(result, stream, indent=2, sort_keys=True)
        stream.truncate()
    print(json.dumps({'candidate_pairs': len(pairs), 'applied': len(result['applied']), 'held': len(result['held']),
                      'clone_target_logical_bytes': sum(r['before']['bytes'] for r in result['applied']), 'receipt': str(receipt)}))


if __name__ == '__main__':
    main()
