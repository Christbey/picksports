"""Prove the OS bootstrap verifies inert owned bytes without executing the alleged runtime."""
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import unittest
from unittest import mock

D = Path(__file__).resolve().parent
sys.path.insert(0, str(D))
import test_ml_owned_prefix as fixtures


class EnvelopeTests(unittest.TestCase):
    def setUp(self):
        self.fixture = fixtures.PrefixTests(methodName='runTest')
        self.fixture.setUp()
        self.prefix = self.fixture.prefix
        self.receipt = self.fixture.receipt
        self.pin = self.fixture.pin
        self.marker = self.fixture.root / 'must-not-execute'

    def tearDown(self):
        self.fixture.tearDown()

    def seal_fixture(self):
        self.receipt.write_text(json.dumps(fixtures.owned.receipt_data(self.prefix, self.fixture.source, 'a' * 64)))
        self.pin = hashlib.sha256(self.receipt.read_bytes()).hexdigest()

    def run_check(self, prefix=None, pin=None):
        return subprocess.run([sys.executable, '-I', '-B', '-S', str(D / 'check-owned-runtime-envelope.py'),
            '--prefix', str(prefix or self.prefix), '--source', str(self.fixture.source),
            '--receipt', str(self.receipt), '--receipt-sha256', pin or self.pin],
            env={'PATH': '/usr/bin:/bin', 'LANG': 'C', 'PYTHONPATH': str(self.prefix / 'lib')},
            capture_output=True, text=True, timeout=20)

    def test_valid_data_envelope_does_not_need_an_executable_interpreter(self):
        self.assertEqual(self.prefix.joinpath('bin/python3.12').stat().st_mode & 0o111, 0)
        result = self.run_check()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(result.stdout)['status'], 'envelope_verified_without_runtime_execution')

    def test_alleged_stdlib_is_read_as_data_even_with_injected_pythonpath(self):
        (self.prefix / 'lib').mkdir()
        (self.prefix / 'lib/json.py').write_text('from pathlib import Path;Path(' + repr(str(self.marker)) + ').touch()')
        self.seal_fixture()
        self.assertEqual(self.run_check().returncode, 0)
        self.assertFalse(self.marker.exists())

    def test_changed_executable_is_rejected_without_running_it(self):
        executable = self.prefix / 'bin/python3.12'
        executable.write_text('#!/bin/sh\ntouch ' + str(self.marker) + '\necho forged-ready\n')
        executable.chmod(0o700)
        result = self.run_check()
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(self.marker.exists())
        self.assertNotIn('forged-ready', result.stdout)

    def test_modified_stdlib_is_rejected_from_the_trusted_bootstrap(self):
        (self.prefix / 'lib').mkdir()
        stdlib = self.prefix / 'lib/json.py'
        stdlib.write_text('inert original')
        self.seal_fixture()
        stdlib.write_text('changed, could otherwise forge a self-check')
        self.assertNotEqual(self.run_check().returncode, 0)

    def test_external_receipt_pin_is_mandatory(self):
        self.assertNotEqual(self.run_check(pin='0' * 64).returncode, 0)

    def test_alias_root_is_not_an_owned_prefix(self):
        alias = self.fixture.root / 'alias'
        alias.symlink_to(self.prefix, target_is_directory=True)
        self.assertNotEqual(self.run_check(prefix=alias).returncode, 0)

    def test_release_admission_code_drift_is_rejected(self):
        (self.fixture.source / 'scripts/ml_owned_prefix.py').write_text('changed admission code')
        self.assertNotEqual(self.run_check().returncode, 0)


class ArchiveReplayGuardTests(unittest.TestCase):
    def test_wrong_actual_host_cannot_move_or_execute_a_runtime(self):
        spec = importlib.util.spec_from_file_location('archive_replay_guard', D / 'qualify-owned-runtime-archive.py')
        runner = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(runner)
        with fixtures.tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            argv = ['runner', '--source', str(D.parent), '--qualification-result', str(root / 'result.json'),
                    '--package', str(root / 'package'), '--destination', str(root / 'destination'), '--logs', str(root / 'logs')]
            with mock.patch.object(runner.sys, 'argv', argv), mock.patch.object(runner.platform, 'system', return_value='Darwin'), mock.patch.object(runner, 'module') as loader:
                with self.assertRaisesRegex(ValueError, 'actual_qualified_linux_arm_target'):
                    runner.main()
                loader.assert_not_called()
                self.assertEqual(list(root.iterdir()), [])


if __name__ == '__main__':
    unittest.main()
