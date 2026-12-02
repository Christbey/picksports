"""Inert archive fixtures exercise admission and exact bytes, never execute a runtime."""
import hashlib
import importlib.util
import json
from pathlib import Path
import sys
import tarfile
import unittest
from unittest import mock

D = Path(__file__).resolve().parent
sys.path.insert(0, str(D))
import test_ml_owned_prefix as fixtures
spec = importlib.util.spec_from_file_location('runtime_packager', D / 'package-owned-ml-runtime.py')
packer = importlib.util.module_from_spec(spec)
spec.loader.exec_module(packer)


class PackageTests(unittest.TestCase):
    def setUp(self):
        self.fixture = fixtures.PrefixTests(methodName='runTest')
        self.fixture.setUp()
        self.root = self.fixture.root
        (self.root / 'A').rename(self.root / 'B')
        self.source = self.root / 'B/source'
        self.prefix = self.root / 'B/python'
        self.receipt = self.root / 'B/runtime-receipt.json'
        self.receipt.chmod(0o600)
        self.logs = self.root / 'logs'
        self.logs.mkdir()
        phases = []
        for name in packer.PHASES:
            log = self.logs / (name + '.log')
            log.write_text('inert fixture phase; no executable or numeric qualification\n')
            phases.append({'name': name, 'exit_code': 0, 'log_sha256': hashlib.sha256(log.read_bytes()).hexdigest()})
        self.result = self.root / 'result.json'
        self.result.write_text(json.dumps({'status': 'OWNED_PREFIX_RELOCATED_SCOPE_PASS_NOT_FLEET_ACCEPTANCE',
            'interpreter': str(self.prefix / 'bin/python3.12'), 'receipt_sha256': self.fixture.pin,
            'relocation': {'original_root_absent': True, 'entries': 10,
                          'before_sha256': 'a' * 64, 'after_sha256': 'a' * 64}, 'phases': phases}))
        self.output = self.root.parent / (self.root.name + '-package')
        self.target = mock.patch.multiple(packer.sys, version_info=(3, 12, 16))
        self.target.start()
        self.system = mock.patch.object(packer.platform, 'system', return_value='Linux')
        self.machine = mock.patch.object(packer.platform, 'machine', return_value='aarch64')
        self.system.start()
        self.machine.start()

    def tearDown(self):
        self.machine.stop()
        self.system.stop()
        self.target.stop()
        if self.output.exists():
            import shutil
            shutil.rmtree(self.output)
        self.fixture.tearDown()

    def package(self):
        return packer.package(self.source, self.result, self.output)

    def change_result(self, callback):
        result = json.loads(self.result.read_text())
        callback(result)
        self.result.write_text(json.dumps(result))

    def test_actual_inert_archive_matches_every_admitted_file_and_receipt(self):
        before = packer.inventory(self.prefix)
        manifest = self.package()
        archive = self.output / 'runtime.tar.gz'
        self.assertEqual(manifest['archive']['sha256'], hashlib.sha256(archive.read_bytes()).hexdigest())
        self.assertEqual(manifest['archive']['bytes'], archive.stat().st_size)
        with tarfile.open(archive, 'r:gz') as tar:
            names = tar.getnames()
            self.assertEqual(len(names), len(set(names)))
            self.assertEqual(set(names), {'python', 'runtime-receipt.json'} | {'python/' + n for n in before})
            for member in tar:
                if member.isfile():
                    expected = self.receipt.read_bytes() if member.name == 'runtime-receipt.json' else (self.prefix / member.name.removeprefix('python/')).read_bytes()
                    self.assertEqual(tar.extractfile(member).read(), expected)
        self.assertEqual(packer.inventory(self.prefix), before)
        self.assertFalse(manifest['activation_performed'])
        self.assertTrue((self.output / 'runtime-manifest.json').is_file())

    def test_admitted_internal_symlink_stays_a_relative_symlink(self):
        (self.prefix / 'bin/python3').symlink_to('python3.12')
        data = fixtures.owned.receipt_data
        self.receipt.write_text(json.dumps(data(self.prefix, self.source, 'a' * 64)))
        pin = hashlib.sha256(self.receipt.read_bytes()).hexdigest()
        self.change_result(lambda d: d.update(receipt_sha256=pin))
        self.package()
        with tarfile.open(self.output / 'runtime.tar.gz', 'r:gz') as archive:
            member = archive.getmember('python/bin/python3')
            self.assertTrue(member.issym())
            self.assertEqual(member.linkname, 'python3.12')

    def test_compressed_budget_failure_never_publishes_manifest(self):
        with mock.patch.object(packer, 'ARCHIVE_LIMIT', 16):
            with self.assertRaisesRegex(ValueError, 'compressed_budget'):
                self.package()
        self.assertFalse((self.output / 'runtime-manifest.json').exists())

    def test_wrong_actual_target_refuses_before_creating_output(self):
        with mock.patch.object(packer.platform, 'machine', return_value='x86_64'):
            with self.assertRaisesRegex(ValueError, 'actual_qualified_arm'):
                self.package()
        self.assertFalse(self.output.exists())

    def test_changed_qualified_dependency_refuses_before_creating_output(self):
        (self.prefix / 'bin/python3.12').write_bytes(b'changed executable; never executed')
        with self.assertRaises(ValueError):
            self.package()
        self.assertFalse(self.output.exists())

    def test_missing_numeric_phase_refuses_even_with_other_success_labels(self):
        self.change_result(lambda d: d['phases'].pop())
        with self.assertRaisesRegex(ValueError, 'complete_runtime_qualification'):
            self.package()
        self.assertFalse(self.output.exists())

    def test_changed_numeric_log_refuses_before_packaging(self):
        (self.logs / 'after-retained-numeric.log').write_text('changed')
        with self.assertRaisesRegex(ValueError, 'qualification_log_mismatch'):
            self.package()
        self.assertFalse(self.output.exists())

    def test_output_inside_source_or_qualification_owner_is_refused(self):
        for output in [self.source / 'package', self.root / 'package']:
            with self.assertRaisesRegex(ValueError, 'must_not_mutate_qualified_source'):
                packer.package(self.source, self.result, output)
            self.assertFalse(output.exists())

    def test_existing_output_is_preserved(self):
        self.output.mkdir()
        marker = self.output / 'marker'
        marker.write_text('user data')
        with self.assertRaisesRegex(ValueError, 'new_runtime_package_destination'):
            self.package()
        self.assertEqual(marker.read_text(), 'user data')

    def test_changed_during_stream_never_publishes_manifest(self):
        original = packer.os.open
        target = self.prefix / 'bin/python3.12'
        changed = False
        def change_before_open(path, flags, *args, **kwargs):
            nonlocal changed
            if Path(path) == target and not changed:
                changed = True
                data = target.read_bytes()
                target.write_bytes(b'x' + data[1:])
            return original(path, flags, *args, **kwargs)
        with mock.patch.object(packer.os, 'open', change_before_open):
            with self.assertRaisesRegex(ValueError, 'source_hash_changed'):
                self.package()
        self.assertFalse((self.output / 'runtime-manifest.json').exists())


if __name__ == '__main__':
    unittest.main()
