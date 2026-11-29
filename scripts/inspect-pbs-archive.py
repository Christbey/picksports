"""PREP ONLY: validate/extract one pinned PBS archive into a new owned prefix."""
import argparse
import hashlib
import io
import gzip
from contextlib import contextmanager
import json
import os
from pathlib import Path, PurePosixPath
import posixpath
import tarfile

EXPECTED_BYTES = 29463499
EXPECTED_SHA256 = '518e24b37e356775d82d5609cd9d48e27e211381a39ae416381ba696bf76c25c'
MAX_ENTRIES = 20000
MAX_TOTAL = 536870912
MAX_FILE = 67108864


class BoundedTarInfo(tarfile.TarInfo):
    @classmethod
    def frombuf(cls, buf, encoding, errors):
        member = super().frombuf(buf, encoding, errors)
        if member.type in [tarfile.XHDTYPE, tarfile.XGLTYPE, tarfile.GNUTYPE_LONGNAME, tarfile.GNUTYPE_LONGLINK] and member.size > 65536:
            raise ValueError('extended header budget')
        return member


@contextmanager
def open_tar(payload):
    class Limited:
        total = 0
        def __init__(self, stream): self.stream = stream
        def read(self, size=-1):
            if size < 0 or size > MAX_FILE:
                raise ValueError('archive read request budget')
            data = self.stream.read(size)
            self.total += len(data)
            if self.total > 600 * 1024 ** 2:
                raise ValueError('expanded stream budget')
            return data
    with gzip.GzipFile(fileobj=io.BytesIO(payload), mode='rb') as expanded:
        with tarfile.open(fileobj=Limited(expanded), mode='r|', tarinfo=BoundedTarInfo) as archive:
            yield archive


def load(archive):
    if archive.is_symlink() or not archive.is_file() or archive.stat().st_size != EXPECTED_BYTES:
        raise ValueError('archive topology/size mismatch')
    with archive.open('rb') as stream:
        payload = stream.read(EXPECTED_BYTES + 1)
    if len(payload) != EXPECTED_BYTES or hashlib.sha256(payload).hexdigest() != EXPECTED_SHA256:
        raise ValueError('archive hash/size mismatch')
    return payload


def inspect(payload):
    entries = {}
    total = 0
    with open_tar(payload) as tar:
        for member in tar:
            name = member.name.rstrip('/')
            path = PurePosixPath(name)
            if not name or len(name) > 4096 or path.is_absolute() or '..' in path.parts or str(path) != name or path.parts[0] != 'python':
                raise ValueError('member path refused')
            if name in entries or len(entries) >= MAX_ENTRIES:
                raise ValueError('duplicate/member budget')
            if member.mode & 0o7000 or not (member.isfile() or member.isdir() or member.issym()):
                raise ValueError('special/hardlink/setid member refused')
            if member.isfile():
                if not 0 <= member.size <= MAX_FILE:
                    raise ValueError('file budget')
                total += member.size
                if total > MAX_TOTAL:
                    raise ValueError('aggregate budget')
            if member.issym():
                target = member.linkname
                if not target or target.startswith('/') or '\\' in target or len(target) > 4096:
                    raise ValueError('link target refused')
                resolved = posixpath.normpath(posixpath.join(str(path.parent), target))
                if not resolved.startswith('python/'):
                    raise ValueError('link escape refused')
            entries[name] = member
        for name in entries:
            for parent in PurePosixPath(name).parents:
                if str(parent) == '.':
                    continue
                if str(parent) in entries and not entries[str(parent)].isdir():
                    raise ValueError('non-directory parent refused')
        for name, member in entries.items():
            if not member.issym():
                continue
            seen = {name}
            target = posixpath.normpath(posixpath.join(str(PurePosixPath(name).parent), member.linkname))
            while target in entries and entries[target].issym():
                if target in seen or len(seen) > 32:
                    raise ValueError('cyclic link refused')
                seen.add(target)
                target = posixpath.normpath(posixpath.join(str(PurePosixPath(target).parent), entries[target].linkname))
            if target not in entries or not entries[target].isfile():
                raise ValueError('link must resolve to archive regular file')
    if 'python/bin/python3.12' not in entries:
        raise ValueError('required interpreter missing')
    return entries, total


def extract(archive, destination):
    payload = load(archive)
    entries, total = inspect(payload)
    if destination.exists() or destination.is_symlink() or not destination.parent.is_dir() or destination.parent.is_symlink():
        raise ValueError('new destination required')
    destination.mkdir(mode=0o700)
    with open_tar(payload) as tar:
        for member in tar:
            name = member.name.rstrip('/')
            target = destination / name
            target.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
            if member.isdir():
                target.mkdir(mode=0o700, exist_ok=True)
            elif member.isfile():
                count = 0
                source = tar.extractfile(member)
                with target.open('xb') as output:
                    while True:
                        data = source.read(min(1024 * 1024, member.size - count + 1))
                        if not data:
                            break
                        count += len(data)
                        if count > member.size:
                            raise ValueError('expanded file size mismatch')
                        output.write(data)
                if count != member.size:
                    raise ValueError('short expanded file')
                target.chmod(0o700 if member.mode & 0o111 else 0o600)
        for name, member in entries.items():
            if member.issym():
                (destination / name).symlink_to(member.linkname)
    return {'archive_sha256': EXPECTED_SHA256, 'members': len(entries), 'expanded_regular_bytes': total,
            'activation': False, 'execution': False}


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--archive', type=Path, required=True)
    parser.add_argument('--destination', type=Path)
    args = parser.parse_args()
    if args.destination is None:
        entries, total = inspect(load(args.archive))
        print(json.dumps({'members': len(entries), 'expanded_regular_bytes': total, 'extracted': False}))
    else:
        print(json.dumps(extract(args.archive, args.destination)))


if __name__ == '__main__':
    main()
