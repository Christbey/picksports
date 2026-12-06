"""Exercise exact checkout compaction and restoration in disposable repositories."""
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[2] / 'scripts/compact-disposable-checkout.py'
spec = importlib.util.spec_from_file_location('checkout_compaction', SCRIPT)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class CheckoutCompactionTest(unittest.TestCase):
    def fixture(self, root):
        subprocess.run(['git', 'init', '--quiet', str(root)], check=True)
        owner = root / module.NAMESPACE / 'source121-nq234i5k'
        source = owner / 'checkout'
        (source / 'nested').mkdir(parents=True)
        (source / 'nested/source.php').write_text('<?php // source only\n')
        (source / 'empty').mkdir()
        (source / 'nested/source.php').chmod(0o640)
        for path in [source, *source.rglob('*')]:
            os.utime(path, ns=(1_800_000_000_123456789, 1_800_000_000_123456789))
        terminal = {'status': 'MATERIALIZED_STANDALONE_SOURCE121_INDEX_NO_COMMIT',
                    'owner': str(owner), 'commands': [{'group_absent': True}]}
        (owner / 'terminal.json').write_text(json.dumps(terminal))
        (owner / 'materialization-intent.json').write_text('{"preserve":true}')
        return owner, source

    def test_roundtrip_keeps_exact_modes_mtimes_controls_and_archived_sidecar(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory).resolve()
            owner, source = self.fixture(root)
            before = module.inventory(source)
            terminal = (owner / 'terminal.json').read_bytes()
            inactive_checks = []
            result = module.compact(root, owner.name, apply=True, check_inactive=lambda p: inactive_checks.append(p.name))
            self.assertFalse(source.exists())
            self.assertTrue(result['removed_checkout'])
            self.assertTrue(result['restore_verified'])
            self.assertEqual(['checkout', 'checkout', 'checkout.compacting'], inactive_checks)
            self.assertEqual(terminal, (owner / 'terminal.json').read_bytes())
            self.assertTrue((owner / 'materialization-intent.json').exists())
            self.assertTrue((owner / 'checkout.archived.json').exists())
            self.assertTrue((root / module.RECEIPTS / (owner.name + '-applied.json')).exists())
            self.assertTrue((root / module.RECEIPTS / (owner.name + '-prepared.json')).exists())
            archive = root / result['archive']
            module.verify_restore(archive, root / 'restored')
            self.assertEqual(before, module.inventory(root / 'restored'))
            with self.assertRaises(ValueError):
                module.verify_restore(archive, root / 'restored')

    def test_possible_credentials_and_recovery_files_are_not_archived(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory).resolve()
            owner, source = self.fixture(root)
            for name in ['.env', 'private.key', 'auth.json', 'database.sql']:
                candidate = source / name
                candidate.write_text('synthetic-sensitive-fixture')
                with self.assertRaises(ValueError):
                    module.compact(root, owner.name, check_inactive=lambda _: None)
                self.assertFalse((root / module.ARCHIVES).exists())
                candidate.unlink()

    def test_open_checkout_or_changed_source_never_removed(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory).resolve()
            owner, source = self.fixture(root)
            def active(_):
                raise ValueError('active fixture')
            with self.assertRaises(ValueError):
                module.compact(root, owner.name, apply=True, check_inactive=active)
            self.assertTrue(source.exists())
            calls = []
            def mutate_on_final_check(path):
                calls.append(path)
                if len(calls) == 2:
                    (path / 'nested/source.php').write_text('changed after restore verification')
            with self.assertRaises(ValueError):
                module.compact(root, owner.name, apply=True, check_inactive=mutate_on_final_check)
            self.assertTrue(source.exists())
            self.assertFalse((owner / 'checkout.archived.json').exists())

    def test_allowlist_symlink_tracked_and_incomplete_terminal_refusals(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory).resolve()
            owner, source = self.fixture(root)
            with self.assertRaises(ValueError):
                module.compact(root, 'unreviewed', check_inactive=lambda _: None)
            (source / 'link').symlink_to(root / 'outside')
            with self.assertRaises(ValueError):
                module.compact(root, owner.name, check_inactive=lambda _: None)
            (source / 'link').unlink()
            subprocess.run(['git', '-C', str(root), 'add', str(source.relative_to(root))], check=True)
            with self.assertRaises(ValueError):
                module.compact(root, owner.name, check_inactive=lambda _: None)
            subprocess.run(['git', '-C', str(root), 'reset', '--quiet'], check=True)
            (owner / 'terminal.json').write_text(json.dumps({'status': 'REFUSED', 'commands': [{'group_absent': False}]}))
            with self.assertRaises(ValueError):
                module.compact(root, owner.name, check_inactive=lambda _: None)


if __name__ == '__main__':
    unittest.main()
