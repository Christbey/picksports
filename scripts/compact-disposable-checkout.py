#!/usr/bin/env python3
"""Archive only the two reviewed disposable checkouts; never remove retained controls."""
import argparse
import configparser
from datetime import datetime, timezone
import gzip
import hashlib
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import tarfile
import tempfile
from urllib.parse import urlsplit

NAMESPACE = Path('outputs/production-readiness/private-clean-source')
ALLOWED = {'source121-nq234i5k', 'source121-zb435rnz'}
ARCHIVES = Path('outputs/production-readiness/private-checkpoints/artifact-cleanup')
RECEIPTS = Path('outputs/cleanup/artifact-disposition')


def digest(path):
    h = hashlib.sha256()
    with path.open('rb') as handle:
        for block in iter(lambda: handle.read(1024 * 1024), b''):
            h.update(block)
    return h.hexdigest()


def encoded(value):
    return json.dumps(value, sort_keys=True, separators=(',', ':')).encode()


def inventory(root):
    """Capture contents, modes and nanosecond modification times; refuse links/devices."""
    records = []
    for path in sorted([root, *root.rglob('*')]):
        metadata = path.lstat()
        if not stat.S_ISREG(metadata.st_mode) and not stat.S_ISDIR(metadata.st_mode):
            raise ValueError('unsupported filesystem entry')
        row = {'path': path.relative_to(root).as_posix(), 'kind': 'directory' if path.is_dir() else 'file',
               'mode': stat.S_IMODE(metadata.st_mode), 'mtime_ns': metadata.st_mtime_ns}
        if row['kind'] == 'file':
            row.update(bytes=metadata.st_size, sha256=digest(path))
            after = path.lstat()
            if (metadata.st_ino, metadata.st_size, metadata.st_mtime_ns, metadata.st_mode) != (after.st_ino, after.st_size, after.st_mtime_ns, after.st_mode):
                raise ValueError('source changed during inventory')
        records.append(row)
    return records


def safe_path(value):
    path = Path(value)
    if path.is_absolute() or '..' in path.parts or value not in {'.', path.as_posix()}:
        raise ValueError('unsafe archive path')
    return path


def verify_restore(archive, destination):
    """Restore data without extractall or executing any checkout file."""
    if destination.exists():
        raise ValueError('restore destination already exists')
    with tarfile.open(archive, 'r:gz') as package:
        members = package.getmembers()
        names = [member.name for member in members]
        if len(names) != len(set(names)) or 'MANIFEST.json' not in names:
            raise ValueError('duplicate or missing archive manifest')
        manifest_member = package.getmember('MANIFEST.json')
        if not manifest_member.isfile() or manifest_member.size > 16 * 1024 * 1024:
            raise ValueError('invalid archive manifest')
        records = json.load(package.extractfile(manifest_member))
        paths = [row['path'] for row in records]
        if len(paths) != len(set(paths)) or paths.count('.') != 1:
            raise ValueError('invalid path catalog')
        expected = {'MANIFEST.json'} | {'checkout' if row['path'] == '.' else 'checkout/' + row['path'] for row in records}
        if set(names) != expected:
            raise ValueError('archive catalog differs from manifest')
        for row in records:
            safe_path(row['path'])
            member = package.getmember('checkout' if row['path'] == '.' else 'checkout/' + row['path'])
            if (row['kind'] == 'directory' and not member.isdir()) or (row['kind'] == 'file' and not member.isfile()):
                raise ValueError('unsupported archive member')
            if member.mode != row['mode'] or (row['kind'] == 'file' and member.size != row['bytes']):
                raise ValueError('archive metadata mismatch')
        destination.mkdir()
        for row in sorted(records, key=lambda row: (row['kind'] != 'directory', len(Path(row['path']).parts), row['path'])):
            target = destination / safe_path(row['path'])
            if row['kind'] == 'directory':
                target.mkdir(exist_ok=True)
            else:
                member = package.getmember('checkout/' + row['path'])
                with package.extractfile(member) as source, target.open('xb') as output:
                    shutil.copyfileobj(source, output, 1024 * 1024)
                if digest(target) != row['sha256']:
                    raise ValueError('restored file hash mismatch')
            target.chmod(row['mode'])
        for row in sorted(records, key=lambda row: len(Path(row['path']).parts), reverse=True):
            target = destination / row['path']
            os.utime(target, ns=(row['mtime_ns'], row['mtime_ns']))
        if inventory(destination) != records:
            raise ValueError('restored catalog differs from original')
    return records


def archive_tree(source, destination, records):
    with destination.open('xb') as output:
        with gzip.GzipFile(fileobj=output, mode='wb', filename='', mtime=0) as compressed:
            with tarfile.open(fileobj=compressed, mode='w', format=tarfile.PAX_FORMAT) as package:
                manifest = encoded(records)
                info = tarfile.TarInfo('MANIFEST.json')
                info.size = len(manifest)
                info.mode = 0o600
                import io
                package.addfile(info, io.BytesIO(manifest))
                for row in records:
                    path = source / row['path']
                    name = 'checkout' if row['path'] == '.' else 'checkout/' + row['path']
                    info = tarfile.TarInfo(name)
                    info.mode = row['mode']
                    info.mtime = row['mtime_ns'] // 1_000_000_000
                    if row['kind'] == 'directory':
                        info.type = tarfile.DIRTYPE
                        package.addfile(info)
                    else:
                        info.size = row['bytes']
                        with path.open('rb') as handle:
                            package.addfile(info, handle)


def assert_inactive(source):
    result = subprocess.run(['/usr/sbin/lsof', '-nP', '+D', str(source)], capture_output=True)
    if result.returncode != 1 or result.stdout or result.stderr:
        raise ValueError('checkout open-file absence not established')


def compact(root, name, apply=False, check_inactive=assert_inactive):
    if name not in ALLOWED:
        raise ValueError('checkout is outside reviewed allowlist')
    root = root.resolve(strict=True)
    owner = root / NAMESPACE / name
    source = owner / 'checkout'
    if source.is_symlink() or not source.is_dir() or source.resolve() != source:
        raise ValueError('checkout must be an existing literal directory')
    terminal_path = owner / 'terminal.json'
    terminal = json.loads(terminal_path.read_text())
    if terminal.get('owner') != str(owner) or not terminal.get('commands') or terminal['status'] not in {'REFUSED', 'MATERIALIZED_STANDALONE_SOURCE121_INDEX_NO_COMMIT'} or not all(row.get('group_absent') is True for row in terminal['commands']):
        raise ValueError('terminal ownership evidence is incomplete')
    tracked = subprocess.check_output(['git', '-C', str(root), 'ls-files', '-z', '--', str(source.relative_to(root))])
    if tracked:
        raise ValueError('tracked checkout cannot be compacted')
    check_inactive(source)
    records = inventory(source)
    for row in records:
        basename = Path(row['path']).name
        if (basename.startswith('.env') and basename != '.env.example') or basename in {'auth.json', 'credentials', 'credentials.json'} or Path(basename).suffix.lower() in {'.key', '.pem', '.sql', '.sqlite', '.dump'}:
            raise ValueError('possible sensitive or recovery file in checkout')
    config = configparser.ConfigParser()
    config.read(source / '.git/config')
    if any(urlsplit(config[section]['url']).username or urlsplit(config[section]['url']).password for section in config.sections() if 'url' in config[section]):
        raise ValueError('credential-bearing remote configuration')
    store = root / ARCHIVES
    receipts = root / RECEIPTS
    store.mkdir(parents=True, exist_ok=True)
    receipts.mkdir(parents=True, exist_ok=True)
    if store.resolve() != store or receipts.resolve() != receipts:
        raise ValueError('archive and receipt directories must be literal repository paths')
    receipt_path = receipts / (name + ('-applied' if apply else '-verified') + '.json')
    if receipt_path.exists():
        raise ValueError('receipt already exists')
    # Terminal/control/intent bytes remain at their original paths.
    controls = {p.relative_to(owner).as_posix(): digest(p) for p in owner.rglob('*') if p.is_file() and not p.is_relative_to(source)}
    with tempfile.TemporaryDirectory(prefix='picksports-checkout-archive-') as scratch:
        scratch = Path(scratch)
        temporary = scratch / 'candidate.tar.gz'
        archive_tree(source, temporary, records)
        archive_hash = digest(temporary)
        archive = store / (archive_hash + '.tar.gz')
        if archive.exists():
            if archive.is_symlink() or digest(archive) != archive_hash:
                raise ValueError('archive destination mismatch')
        else:
            with temporary.open('rb') as incoming, archive.open('xb') as output:
                shutil.copyfileobj(incoming, output, 1024 * 1024)
            archive.chmod(0o600)
        if digest(archive) != archive_hash:
            raise ValueError('archive copy failed verification')
        verify_restore(archive, scratch / 'restored')
        if inventory(source) != records:
            raise ValueError('source changed after archive restoration')
        receipt = {'schema_version': 1, 'observed_at_utc': datetime.now(timezone.utc).isoformat(),
                   'source': source.relative_to(root).as_posix(), 'terminal_status': terminal['status'],
                   'inventory_sha256': hashlib.sha256(encoded(records)).hexdigest(),
                   'source_files': sum(row['kind'] == 'file' for row in records),
                   'source_bytes': sum(row.get('bytes', 0) for row in records),
                   'archive': archive.relative_to(root).as_posix(), 'archive_sha256': archive_hash,
                   'archive_bytes': archive.stat().st_size, 'restore_verified': True,
                   'preserved_control_hashes': controls, 'removed_checkout': False,
                   'limits': 'Local machine-dependent archive, not offsite recovery. Content, paths, file/directory modes and nanosecond mtimes verified; ownership, ACLs and extended attributes not certified.'}
        if apply:
            if (owner / 'checkout.archived.json').exists():
                raise ValueError('archive sidecar already exists')
            with (receipts / (name + '-prepared.json')).open('x') as handle:
                json.dump(receipt, handle, indent=2, sort_keys=True)
                handle.write('\n')
            check_inactive(source)
            if inventory(source) != records:
                raise ValueError('source changed before removal')
            # Rename prevents new opens at the original path; verify again before unlink.
            tombstone = owner / 'checkout.compacting'
            if tombstone.exists():
                raise ValueError('compaction destination already exists')
            source.rename(tombstone)
            try:
                check_inactive(tombstone)
                if inventory(tombstone) != records:
                    raise ValueError('renamed checkout changed')
            except Exception:
                tombstone.rename(source)
                raise
            for row in sorted(records, key=lambda row: (len(Path(row['path']).parts), row['kind'] == 'file'), reverse=True):
                target = tombstone / row['path']
                if row['kind'] == 'file':
                    target.unlink()
                elif row['path'] != '.':
                    target.rmdir()
            tombstone.rmdir()
            receipt['removed_checkout'] = True
            for relative, expected_hash in controls.items():
                if digest(owner / relative) != expected_hash:
                    raise ValueError('retained control changed')
            sidecar = {key: receipt[key] for key in ['source', 'archive', 'archive_sha256', 'inventory_sha256', 'restore_verified', 'removed_checkout', 'limits']}
            with (owner / 'checkout.archived.json').open('x') as handle:
                json.dump(sidecar, handle, indent=2)
                handle.write('\n')
        with receipt_path.open('x') as handle:
            json.dump(receipt, handle, indent=2, sort_keys=True)
            handle.write('\n')
    return receipt


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('checkout', choices=sorted(ALLOWED))
    parser.add_argument('--root', default=str(Path(__file__).resolve().parents[1]))
    parser.add_argument('--apply', action='store_true', help='Remove only the verified disposable checkout body after restoration checks')
    parser.add_argument('--restore', metavar='EMPTY_DESTINATION', help='Restore from the original archive sidecar without executing source')
    args = parser.parse_args()
    root = Path(args.root).resolve(strict=True)
    if args.restore:
        sidecar = json.loads((root / NAMESPACE / args.checkout / 'checkout.archived.json').read_text())
        archive = root / sidecar['archive']
        if digest(archive) != sidecar['archive_sha256']:
            raise ValueError('archive checksum mismatch')
        rows = verify_restore(archive, Path(args.restore))
        print(json.dumps({'restored_files': sum(row['kind'] == 'file' for row in rows), 'verified': True}))
    else:
        print(json.dumps(compact(root, args.checkout, args.apply), indent=2, sort_keys=True))


if __name__ == '__main__':
    main()
