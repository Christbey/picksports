"""APFS COW evidence preservation and write isolation on disposable objects."""
import ctypes
import hashlib
import importlib.util
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

SCRIPT = Path(__file__).resolve().parents[2] / 'scripts/deduplicate-checkpoint-objects.py'
spec = importlib.util.spec_from_file_location('checkpoint_cow', SCRIPT)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


@unittest.skipUnless(os.uname().sysname == 'Darwin' and hasattr(ctypes.CDLL(None), 'clonefile'), 'APFS-only operation')
class CheckpointCowTest(unittest.TestCase):
    def fixture(self, root):
        content = b'content-addressed immutable evidence\n' * 30000
        sha = hashlib.sha256(content).hexdigest()
        files = []
        for index, mode in enumerate([0o444, 0o400]):
            p = root / module.PREFIX / f'fixture-{index}' / 'objects' / sha
            p.parent.mkdir(parents=True)
            p.write_bytes(content)
            p.chmod(mode)
            os.utime(p, ns=(1_800_000_000_123456789 + index, 1_800_000_000_123456789 + index))
            files.append(p)
        return sha, files

    def test_clone_preserves_each_target_metadata_and_independent_write_semantics(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory).resolve()
            sha, (source, target) = self.fixture(root)
            old_source, old_target = module.metadata(source), module.metadata(target)
            row = module.replace_object(root, str(source.relative_to(root)), str(target.relative_to(root)), sha, check_inactive=lambda *_: None)
            self.assertEqual(old_source, module.metadata(source))
            self.assertTrue(module.same_payload_metadata(old_target, module.metadata(target)))
            self.assertNotEqual(source.stat().st_ino, target.stat().st_ino)
            self.assertNotEqual(old_target['inode'], target.stat().st_ino)
            self.assertTrue(row['verified'])
            # Only disposable fixture data is written; native objects are never modified.
            target.chmod(0o600)
            with target.open('r+b') as stream:
                stream.write(b'changed copy')
            self.assertEqual(sha, module.digest(source))
            self.assertNotEqual(sha, module.digest(target))

    def test_materialization_keeps_bytes_and_metadata_in_a_new_independent_file(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory).resolve()
            sha, (source, target) = self.fixture(root)
            before = module.metadata(target)
            row = module.replace_object(root, str(source.relative_to(root)), str(target.relative_to(root)), sha, materialize=True, check_inactive=lambda *_: None)
            self.assertEqual('independent_copy', row['operation'])
            self.assertTrue(module.same_payload_metadata(before, module.metadata(target)))
            self.assertEqual(sha, module.digest(target))

    def test_active_hardlinked_mutable_and_changed_hash_objects_are_refused(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory).resolve()
            sha, (source, target) = self.fixture(root)
            old_inode = target.stat().st_ino
            def active(*_):
                raise ValueError('active fixture')
            with self.assertRaises(ValueError):
                module.replace_object(root, str(source.relative_to(root)), str(target.relative_to(root)), sha, check_inactive=active)
            self.assertEqual(old_inode, target.stat().st_ino)
            extra = target.parent / 'hardlink'
            os.link(target, extra)
            with self.assertRaises(ValueError):
                module.metadata(target)
            extra.unlink()
            target.chmod(0o600)
            with self.assertRaises(ValueError):
                module.metadata(target)
            target.write_bytes(b'changed content')
            target.chmod(0o400)
            with self.assertRaises(ValueError):
                module.replace_object(root, str(source.relative_to(root)), str(target.relative_to(root)), sha, check_inactive=lambda *_: None)
            self.assertEqual(old_inode, target.stat().st_ino)

    def test_unsupported_filesystem_namespace_symlinks_and_metadata_mismatch_are_refused(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory).resolve()
            sha, (source, target) = self.fixture(root)
            with self.assertRaises(ValueError):
                module.object_path(root, '../outside')
            with self.assertRaises(ValueError):
                module.replace_object(root, str(source.relative_to(root)), str(source.relative_to(root)), sha, check_inactive=lambda *_: None)
            with patch.object(module, 'require_apfs', side_effect=ValueError('not APFS')):
                with self.assertRaises(ValueError):
                    module.replace_object(root, str(source.relative_to(root)), str(target.relative_to(root)), sha)
            link = source.parent / ('a' * 64)
            link.symlink_to(source)
            with self.assertRaises(ValueError):
                module.object_path(root, str(link.relative_to(root)))
            actual_metadata = module.metadata
            def changed_xattrs(path):
                row = actual_metadata(path)
                if path == target:
                    row['xattr_sha256'] = {'opaque-fixture': '0' * 64}
                return row
            with patch.object(module, 'metadata', side_effect=changed_xattrs):
                with self.assertRaises(ValueError):
                    module.replace_object(root, str(source.relative_to(root)), str(target.relative_to(root)), sha, check_inactive=lambda *_: None)


if __name__ == '__main__':
    unittest.main()
