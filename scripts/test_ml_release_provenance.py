"""Data-only noneditable/source-layout provenance regression controls."""
import importlib.util
import os
import json
import subprocess
from pathlib import Path
import tempfile
import unittest
from unittest import mock

ROOT = Path(__file__).resolve().parents[1]


class ReleaseProvenanceTest(unittest.TestCase):
    def test_composer_does_not_invoke_installer_automatically(self):
        scripts = json.loads((ROOT / 'composer.json').read_text())['scripts']
        self.assertFalse(any('install-ml-packages' in command for command in scripts['post-autoload-dump']))
        self.assertEqual(scripts['install-ml-packages'], 'bash scripts/install-ml-packages.sh')

    def test_installer_requires_explicit_runtime_and_missing_optional_is_not_success(self):
        for env, arguments in [({'PATH': '/usr/bin:/bin'}, []), ({'PATH': '/usr/bin:/bin', 'ML_PYTHON_BINARY': '/does-not-exist/python'}, ['--if-available'])]:
            result = subprocess.run(['/bin/bash', str(ROOT / 'scripts/install-ml-packages.sh'), *arguments], env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=3)
            self.assertEqual(result.returncode, 78)
            self.assertNotIn(b'packages are ready', result.stdout)

    def exercise(self, sport, mutate=None, configured=True, source_layout=False):
        spec = importlib.util.spec_from_file_location('release_helper', ROOT / f'ml/{sport}/src/picksports_{sport}_ml/release_provenance.py')
        helper = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(helper)
        with tempfile.TemporaryDirectory() as temporary:
            home = Path(temporary)
            root = home / 'release'
            package = root / 'ml' / sport
            source = package / 'src' / f'picksports_{sport}_ml'
            installed = home / 'venv/lib/site-packages' / f'picksports_{sport}_ml'
            source.mkdir(parents=True)
            installed.mkdir(parents=True)
            for directory in [source, installed]:
                (directory / 'pipeline.py').write_text('VALUE = 1\n')
            (package / 'config').mkdir()
            (package / 'config/schema.yaml').write_text('schema: synthetic\n')
            for name in ['Dockerfile', 'pyproject.toml', 'requirements.lock.txt']:
                (package / name).write_text('synthetic\n')
            if mutate:
                mutate(package, source, installed)
            with mock.patch.dict(os.environ, {'PICKSPORTS_ML_RELEASE_ROOT': str(root)} if configured else {}, clear=True):
                return helper.release_package_root((source if source_layout else installed) / 'pipeline.py', sport), package

    def test_noneditable_source_match_for_both_packages(self):
        for sport in ['nfl', 'mlb']:
            actual, expected = self.exercise(sport)
            self.assertEqual(actual.resolve(), expected.resolve())

    def test_original_source_layout_still_resolves_without_environment(self):
        for sport in ['nfl', 'mlb']:
            actual, expected = self.exercise(sport, configured=False, source_layout=True)
            self.assertEqual(actual.resolve(), expected.resolve())

    def test_noneditable_missing_root_refuses(self):
        with self.assertRaisesRegex(ValueError, 'require PICKSPORTS_ML_RELEASE_ROOT'):
            self.exercise('nfl', configured=False)

    def test_wrong_installed_source_refuses(self):
        with self.assertRaisesRegex(ValueError, 'differs'):
            self.exercise('nfl', lambda package, source, installed: (installed / 'pipeline.py').write_text('VALUE = 2'))

    def test_extra_installed_source_refuses(self):
        with self.assertRaisesRegex(ValueError, 'differs'):
            self.exercise('mlb', lambda package, source, installed: (installed / 'unexpected.py').write_text('VALUE = 2'))

    def test_missing_descriptor_refuses_instead_of_empty_hash(self):
        with self.assertRaisesRegex(ValueError, 'descriptor'):
            self.exercise('mlb', lambda package, source, installed: (package / 'Dockerfile').unlink())

    def test_configuration_file_count_is_bounded(self):
        def excessive(package, source, installed):
            for index in range(128):
                (package / 'config' / f'extra-{index}.yaml').write_text('x: 1')
        with self.assertRaisesRegex(ValueError, 'configuration count'):
            self.exercise('mlb', excessive)

    def test_source_symlink_refuses(self):
        with self.assertRaisesRegex(ValueError, 'symlink'):
            self.exercise('nfl', lambda package, source, installed: (source / 'alias.py').symlink_to(source / 'pipeline.py'))


if __name__ == '__main__':
    unittest.main()
