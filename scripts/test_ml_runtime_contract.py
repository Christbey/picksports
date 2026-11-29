"""Local data-only tests: no downloaded wheel is installed or imported."""
import contextlib
import importlib.util
import io
import json
import shutil
import types
import urllib.parse
from pathlib import Path
import sys
import tempfile
import unittest
from unittest import mock
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parent))
import ml_runtime_contract as contract

spec = importlib.util.spec_from_file_location('provision_runtime', Path(__file__).with_name('provision-ml-runtime.py'))
provision = importlib.util.module_from_spec(spec)
spec.loader.exec_module(provision)
canary_spec = importlib.util.spec_from_file_location('runtime_canary', Path(__file__).with_name('qualify-ml-runtime.py'))
canary = importlib.util.module_from_spec(canary_spec)
canary_spec.loader.exec_module(canary)


probe_spec = importlib.util.spec_from_file_location('runtime_preflight', Path(__file__).with_name('check-ml-runtime.py'))
probe = importlib.util.module_from_spec(probe_spec)
probe_spec.loader.exec_module(probe)


class RuntimePreflightTest(unittest.TestCase):
    def test_lock_refuses_empty_missing_and_duplicate_canonical_names(self):
        with tempfile.TemporaryDirectory() as temporary:
            lock = Path(temporary) / 'lock'
            for empty in ['', '# comment only\n']:
                lock.write_text(empty)
                with self.assertRaisesRegex(ValueError, 'required_dependency_missing'):
                    probe.parse_lock(lock)
            valid = ''.join(name + '==1 --hash=sha256:' + 'a' * 64 + '\n' for name in sorted(probe.REQUIRED_PACKAGES))
            lock.write_text(valid)
            self.assertEqual(set(probe.parse_lock(lock)), probe.REQUIRED_PACKAGES)
            lock.write_text(valid.replace('numpy==1 --hash=sha256:' + 'a' * 64 + '\n', ''))
            with self.assertRaisesRegex(ValueError, 'required_dependency_missing'):
                probe.parse_lock(lock)
            lock.write_text(valid + 'SCIKIT_learn==1 --hash=sha256:' + 'a' * 64 + '\n')
            with self.assertRaisesRegex(ValueError, 'duplicate_dependency_identity'):
                probe.parse_lock(lock)

    def test_unsupported_host_refuses_before_any_package_lookup(self):
        with mock.patch.object(probe.platform, 'system', return_value='Darwin'), mock.patch.object(probe.importlib.metadata, 'version') as lookup:
            with self.assertRaisesRegex(ValueError, 'unsupported_interpreter'):
                probe.inspect(Path('/not-read'), ['nfl'])
            lookup.assert_not_called()

    def test_cli_failure_is_sanitized_and_does_not_import_application(self):
        with mock.patch.object(probe, 'inspect', side_effect=RuntimeError('SYNTHETIC_SECRET')), mock.patch.object(sys, 'argv', ['check', '--source', '/not-read', '--sport', 'nfl']):
            output = io.StringIO()
            with contextlib.redirect_stdout(output):
                self.assertEqual(probe.main(), 1)
            self.assertEqual(json.loads(output.getvalue()), {'status': 'refused', 'reason': 'runtime_metadata_refused'})
            self.assertNotIn('SYNTHETIC_SECRET', output.getvalue())


class ReleaseSourceInventoryTest(unittest.TestCase):
    def test_actual_source_and_config_are_release_inputs(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'scripts').mkdir()
            (root / 'scripts/install-ml-packages.sh').write_text('installer')
            (root / 'ml/runtime').mkdir(parents=True)
            (root / 'ml/runtime/requirements-linux-aarch64-cp312.lock').write_text('source-binding-only-fixture\n')
            for sport in ['mlb', 'nfl']:
                package = root / 'ml' / sport
                package.mkdir(parents=True)
                (package / 'pyproject.toml').write_text('[project]\nname="example"\nversion="1"\nrequires-python=">=3.11,<3.13"\ndependencies=[]\n[build-system]\nrequires=[]\n')
                for name in ['requirements.lock.txt', 'README.md', 'Dockerfile']:
                    (package / name).write_text('')
                (package / 'src').mkdir()
                (package / 'src/actual.py').write_text('VALUE = 1')
                (package / 'config').mkdir()
                (package / 'config/schema.json').write_text('{}')
            bindings = contract.source_roots(root)[1]
            self.assertIn('ml/nfl/src/actual.py', bindings)
            self.assertIn('ml/mlb/config/schema.json', bindings)
            before = bindings['ml/nfl/src/actual.py']
            (root / 'ml/nfl/src/actual.py').write_text('VALUE = 2')
            self.assertNotEqual(contract.source_roots(root)[1]['ml/nfl/src/actual.py'], before)
            (root / 'ml/nfl/src/alias.py').symlink_to('actual.py')
            with self.assertRaisesRegex(ValueError, 'symlink'):
                contract.source_roots(root)

    def test_producer_source_bindings_round_trip_through_provision_input_admission(self):
        # Synthetic wheel bytes isolate source/manifest plumbing, not wheel/ABI qualification.
        with tempfile.TemporaryDirectory() as temporary:
            home = Path(temporary)
            source = home / 'source'
            (source / 'scripts').mkdir(parents=True)
            (source / 'scripts/install-ml-packages.sh').write_text('installer')
            for sport in ['mlb', 'nfl']:
                package = source / 'ml' / sport
                package.mkdir(parents=True)
                (package / 'pyproject.toml').write_text('[project]\nname="example"\nversion="1"\nrequires-python=">=3.11,<3.13"\ndependencies=[]\n[build-system]\nrequires=[]\n')
                for name in ['requirements.lock.txt', 'README.md', 'Dockerfile']:
                    (package / name).write_text('')
                (package / 'src').mkdir()
                (package / 'src/main.py').write_text('VALUE = 1')
                (package / 'config').mkdir()
                (package / 'config/schema.json').write_text('{}')
            wheelhouse = home / 'wheelhouse'
            wheelhouse.mkdir()
            records = {}
            for name in ['numpy', 'scipy', 'pandas', 'scikit-learn', 'pyarrow', 'xgboost-cpu', 'optuna', 'shap', 'pip', 'setuptools', 'wheel']:
                wheel = wheelhouse / (name + '.whl')
                wheel.write_bytes(b'synthetic-not-installable')
                records[name] = {'version': '1', 'filename': wheel.name, 'sha256': provision.digest(wheel), 'bytes': wheel.stat().st_size}
            lock = home / 'requirements-linux-aarch64-cp312.lock'
            lock.write_text(''.join(f"{name}=={record['version']} --hash=sha256:{record['sha256']}\n" for name, record in sorted(records.items())))
            (source / 'ml/runtime').mkdir(parents=True)
            (source / 'ml/runtime/requirements-linux-aarch64-cp312.lock').write_bytes(lock.read_bytes())
            manifest = {'preparation_mode': 'fixed_committed_lock', 'target': contract.TARGET, 'wheels': records, 'lock_sha256': provision.digest(lock), 'source_bindings': contract.source_roots(source)[1]}
            path = home / 'runtime-manifest.json'
            path.write_text(json.dumps(manifest))
            actual = provision.verify_inputs(path, provision.digest(path), source)[0]
            self.assertEqual(actual['source_bindings'], manifest['source_bindings'])
            del manifest['source_bindings']['ml/nfl/src/main.py']
            path.write_text(json.dumps(manifest))
            with self.assertRaisesRegex(ValueError, 'exact complete'):
                provision.verify_inputs(path, provision.digest(path), source)

    def test_committed_lock_rejects_a_self_consistent_but_unreviewed_artifact(self):
        from ml_runtime_source import committed_runtime_lock, assert_committed_records
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'ml/runtime').mkdir(parents=True)
            records = {name: {'version': '1', 'sha256': 'a' * 64} for name in probe.REQUIRED_PACKAGES}
            lock = root / 'ml/runtime/requirements-linux-aarch64-cp312.lock'
            lock.write_text(''.join(f"{name}=={record['version']} --hash=sha256:{record['sha256']}\n" for name, record in sorted(records.items())))
            self.assertEqual(committed_runtime_lock(root)[1], records)
            self.assertEqual(assert_committed_records(root, records), lock)
            changed = {name: dict(record) for name, record in records.items()}
            changed['numpy']['sha256'] = 'b' * 64
            with self.assertRaisesRegex(ValueError, 'exact committed'):
                assert_committed_records(root, changed)
            changed['numpy'] = dict(records['numpy'])
            changed['numpy']['version'] = '2'
            with self.assertRaisesRegex(ValueError, 'exact committed'):
                assert_committed_records(root, changed)
            lock.write_text(lock.read_text() + lock.read_text().splitlines()[0] + '\n')
            with self.assertRaisesRegex(ValueError, 'unique canonical'):
                committed_runtime_lock(root)

    def test_supported_target_is_explicit_patch_release(self):
        self.assertEqual(contract.TARGET['python_full_version'], '3.12.16')


class RuntimeContractTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)

    def tearDown(self):
        self.temp.cleanup()

    def test_fixed_lock_producer_verifier_and_provision_input_round_trip_without_network(self):
        builder_spec = importlib.util.spec_from_file_location('runtime_builder', Path(__file__).with_name('prepare-ml-runtime-wheelhouse.py'))
        builder = importlib.util.module_from_spec(builder_spec)
        builder_spec.loader.exec_module(builder)
        verifier_spec = importlib.util.spec_from_file_location('runtime_verifier', Path(__file__).with_name('verify-ml-runtime-wheelhouse.py'))
        verifier = importlib.util.module_from_spec(verifier_spec)
        verifier_spec.loader.exec_module(verifier)
        source, output = (self.root / 'release').resolve(), (self.root / 'artifact').resolve()
        (source / 'scripts').mkdir(parents=True)
        (source / 'scripts/install-ml-packages.sh').write_text('synthetic installer')
        versions = {name: '1' for name in probe.REQUIRED_PACKAGES}
        versions.update({'pip': '26.2.2', 'setuptools': '84.1.0', 'wheel': '0.46.2'})
        records = {}
        paths = {}
        for name, version in versions.items():
            path = self.wheel(name=name.replace('-', '_'), version=version)
            records[name] = contract.inspect_wheel(path)
            paths[name] = path
        requirements = [name + '==' + version for name, version in sorted(versions.items())]
        for sport in ['nfl', 'mlb']:
            package = source / 'ml' / sport
            (package / 'src').mkdir(parents=True)
            (package / 'config').mkdir()
            (package / 'src/__init__.py').write_text('VALUE = 1')
            (package / 'config/schema.yaml').write_text('synthetic: true')
            (package / 'pyproject.toml').write_text('[project]\nname="example"\nversion="1"\nrequires-python=">=3.11,<3.13"\ndependencies=' + json.dumps(requirements) + '\n[build-system]\nrequires=["setuptools==84.1.0"]\n')
            (package / 'requirements.lock.txt').write_text('\n'.join(requirements) + '\n')
            (package / 'README.md').write_text('synthetic')
            (package / 'Dockerfile').write_text('synthetic')
        (source / 'ml/runtime').mkdir()
        lock = source / 'ml/runtime/requirements-linux-aarch64-cp312.lock'
        lock.write_text(''.join(f"{name}=={record['version']} --hash=sha256:{record['sha256']}\n" for name, record in sorted(records.items())))
        calls = []
        def fake_download(command, **kwargs):
            calls.append(command)
            self.assertIn('--require-hashes', command)
            self.assertIn('--no-deps', command)
            self.assertIn('--only-binary=:all:', command)
            self.assertEqual(command[-2:], ['-r', str(lock)])
            for path in paths.values():
                shutil.copyfile(path, output / 'wheelhouse' / path.name)
            return types.SimpleNamespace(returncode=0)
        class FakeIndex:
            def open(inner, request, timeout):
                name = urllib.parse.unquote(request.full_url.split('/')[-3])
                record = records[name]
                entry = {'filename': record['filename'], 'size': record['bytes'], 'digests': {'sha256': record['sha256']}, 'url': 'https://files.pythonhosted.org/' + record['filename']}
                return io.BytesIO(json.dumps({'urls': [entry]}).encode())
        with mock.patch.object(sys, 'argv', ['builder', '--production', '--source', str(source), '--output', str(output)]), mock.patch.object(builder.subprocess, 'run', side_effect=fake_download), mock.patch.object(builder.urllib.request, 'build_opener', return_value=FakeIndex()), contextlib.redirect_stdout(io.StringIO()):
            builder.main()
        self.assertEqual(len(calls), 1, 'production must not resolve missing mutable constraints')
        self.assertTrue(verifier.verify(output, source)['verified'])
        manifest = output / 'runtime-manifest.json'
        actual = provision.verify_inputs(manifest, provision.digest(manifest), source)[0]
        self.assertEqual(actual['preparation_mode'], 'fixed_committed_lock')
        self.assertEqual((output / lock.name).read_bytes(), lock.read_bytes())
        self.assertIn('ml/runtime/' + lock.name, actual['source_bindings'])
        proposed = dict(actual)
        proposed['preparation_mode'] = 'dependency_update'
        manifest.write_text(json.dumps(proposed))
        with self.assertRaisesRegex(ValueError, 'not an admitted production artifact'):
            provision.verify_inputs(manifest, provision.digest(manifest), source)
        manifest.write_text(json.dumps(actual))
        # A tampered artifact lock cannot be admitted merely by updating its own manifest digest.
        (output / lock.name).write_text((output / lock.name).read_text().replace('numpy==1 ', 'numpy==2 '))
        changed = json.loads(manifest.read_text())
        changed['lock_sha256'] = provision.digest(output / lock.name)
        manifest.write_text(json.dumps(changed))
        with self.assertRaisesRegex(ValueError, 'exact committed source lock bytes'):
            provision.verify_inputs(manifest, provision.digest(manifest), source)

    def wheel(self, name='example', version='1.0', tag='py3-none-any', metadata_extra='', nested=False, machine=None):
        path = self.root / f'{name}-{version}-{tag}.whl'
        prefix = f'{name}-{version}.dist-info/'
        with zipfile.ZipFile(path, 'w') as archive:
            archive.writestr(prefix + 'METADATA', f'Metadata-Version: 2.1\nName: {name}\nVersion: {version}\nRequires-Python: >=3.12,<3.13\n' + metadata_extra)
            archive.writestr(prefix + 'WHEEL', f'Wheel-Version: 1.0\nRoot-Is-Purelib: true\nTag: {tag}\n')
            archive.writestr('example/__init__.py', 'raise AssertionError("wheel payload must not be imported")\n')
            if nested:
                archive.writestr('example/_vendor/another-2.dist-info/METADATA', 'Name: another\nVersion: 2\n')
            if machine is not None:
                header = bytearray(64)
                header[:6] = b'\x7fELF\x02\x01'
                header[18:20] = machine.to_bytes(2, 'little')
                archive.writestr('example/native.so', header)
        return path

    def test_linux_architecture_and_patch_markers_do_not_use_host_defaults(self):
        self.assertTrue(contract.marker_applies(contract.Requirement('alpha; platform_machine == "aarch64" and python_full_version >= "3.12.16"')))
        self.assertFalse(contract.marker_applies(contract.Requirement('colorama; sys_platform == "win32"')))
        self.assertFalse(contract.marker_applies(contract.Requirement('xgboost; platform_system != "Linux"')))

    def test_unknown_kernel_marker_refuses_instead_of_inventing_target_metadata(self):
        with self.assertRaisesRegex(ValueError, 'cannot be qualified'):
            contract.marker_applies(contract.Requirement('alpha; platform_release >= "5"'))

    def test_extras_are_explicit(self):
        requirement = contract.Requirement('alpha; extra == "plotting"')
        self.assertFalse(contract.marker_applies(requirement))
        self.assertTrue(contract.marker_applies(requirement, ['plotting']))

    def test_direct_url_is_not_an_implicit_download_permission(self):
        with self.assertRaisesRegex(ValueError, 'Direct URL'):
            contract.marker_applies(contract.Requirement('alpha @ https://example.test/a.whl'))

    def test_valid_wheel_metadata_and_nested_vendor_identity_are_only_read_as_data(self):
        path = self.wheel(nested=True)
        inspected = contract.inspect_wheel(path)
        self.assertEqual(inspected['name'], 'example')
        self.assertEqual(inspected['version'], '1.0')
        self.assertNotIn('example', sys.modules)

    def test_x86_wheel_is_rejected(self):
        with self.assertRaisesRegex(ValueError, 'Wheel tags'):
            contract.inspect_wheel(self.wheel(tag='cp312-cp312-manylinux2014_x86_64'))

    def test_wrong_python_version_is_rejected_before_any_module_import(self):
        path = self.wheel(metadata_extra='Requires-Dist: alpha\n')
        replacement = self.root / 'replacement.whl'
        with zipfile.ZipFile(path) as old, zipfile.ZipFile(replacement, 'w') as new:
            for entry in old.infolist():
                raw = old.read(entry)
                if entry.filename.endswith('/METADATA'):
                    raw = raw.replace(b'>=3.12,<3.13', b'>=3.13')
                new.writestr(entry, raw)
        replacement.replace(path)
        with self.assertRaisesRegex(ValueError, 'Requires-Python'):
            contract.inspect_wheel(path)

    def test_two_top_level_metadata_identities_are_rejected(self):
        path = self.wheel()
        with zipfile.ZipFile(path, 'a') as archive:
            archive.writestr('second-1.dist-info/METADATA', 'Name: second\nVersion: 1\n')
        with self.assertRaisesRegex(ValueError, 'exactly one'):
            contract.inspect_wheel(path)

    def test_filename_metadata_identity_must_match(self):
        path = self.wheel()
        renamed = path.with_name('different-1.0-py3-none-any.whl')
        path.rename(renamed)
        with self.assertRaisesRegex(ValueError, 'identity disagree'):
            contract.inspect_wheel(renamed)

    def test_wheel_traversal_member_is_rejected(self):
        path = self.wheel()
        with zipfile.ZipFile(path, 'a') as archive:
            archive.writestr('../outside.py', 'nothing')
        with self.assertRaisesRegex(ValueError, 'unsafe member'):
            contract.inspect_wheel(path)

    def test_target_platform_native_payload_must_be_aarch64(self):
        valid = self.wheel(tag='py3-none-manylinux2014_aarch64', machine=183)
        self.assertEqual(contract.inspect_wheel(valid)['aarch64_elf_members'], 1)
        valid.unlink()
        with self.assertRaisesRegex(ValueError, 'not AArch64'):
            contract.inspect_wheel(self.wheel(tag='py3-none-manylinux2014_aarch64', machine=62))

    def test_universal_tag_must_not_hide_native_payload(self):
        with self.assertRaisesRegex(ValueError, 'universal'):
            contract.inspect_wheel(self.wheel(machine=183))

    def test_graph_finds_linux_only_transitive_and_ignores_windows_extra(self):
        records = {'root': {'version': '1', 'requires_dist': [
            'linux-child>=2; platform_machine == "aarch64"',
            'windows-child; sys_platform == "win32"', 'plot-child; extra == "plotting"']}}
        required, missing, edges = contract.dependency_graph(records, [contract.Requirement('root==1')])
        self.assertEqual(set(required), {'root', 'linux-child'})
        self.assertEqual(missing, {'linux-child': 'linux-child>=2'})
        self.assertEqual(len(edges), 1)

    def test_graph_detects_incompatible_selected_version(self):
        records = {'root': {'version': '1', 'requires_dist': ['child<2']},
                   'child': {'version': '3', 'requires_dist': []}}
        self.assertIn('child', contract.dependency_graph(records, [contract.Requirement('root==1')])[1])

    def test_known_target_preflight_is_explicit_not_host_assumed(self):
        with mock.patch.object(provision.platform, 'system', return_value='Linux'), \
             mock.patch.object(provision.platform, 'machine', return_value='aarch64'), \
             mock.patch.object(provision.platform, 'libc_ver', return_value=('glibc', '2.28')), \
             mock.patch.object(provision.sys, 'version_info', (3, 12, 16)), \
             mock.patch.object(provision.ctypes.util, 'find_library', return_value='libgomp.so.1'), \
             mock.patch.object(provision.os, 'geteuid', return_value=1000):
            self.assertEqual(provision.actual_target_errors(), [])

    def test_execute_wrong_host_refuses_before_directory_or_subprocess(self):
        destination = self.root / 'new-runtime'
        arguments = ['provision', '--manifest', str(self.root / 'm.json'), '--manifest-sha256', 'a' * 64,
                     '--source', str(self.root), '--destination', str(destination), '--execute']
        with mock.patch.object(sys, 'argv', arguments), \
             mock.patch.object(provision, 'verify_inputs', return_value=({}, self.root / 'lock', self.root / 'wheels')), \
             mock.patch.object(provision, 'actual_target_errors', return_value=['Wrong target']), \
             mock.patch.object(provision.subprocess, 'Popen') as process:
            with self.assertRaisesRegex(RuntimeError, 'Wrong target'):
                provision.main()
            process.assert_not_called()
        self.assertFalse(destination.exists())

    def test_plan_mode_never_installs_or_creates_destination(self):
        destination = self.root / 'new-runtime'
        arguments = ['provision', '--manifest', str(self.root / 'm.json'), '--manifest-sha256', 'a' * 64,
                     '--source', str(self.root), '--destination', str(destination)]
        with mock.patch.object(sys, 'argv', arguments), \
             mock.patch.object(provision, 'verify_inputs', return_value=({}, self.root / 'lock', self.root / 'wheels')), \
             mock.patch.object(provision, 'actual_target_errors', return_value=['Wrong target']), \
             mock.patch.object(provision.subprocess, 'Popen') as process, contextlib.redirect_stdout(io.StringIO()) as out:
            provision.main()
            process.assert_not_called()
        self.assertEqual(json.loads(out.getvalue())['mode'], 'plan_only')
        self.assertFalse(destination.exists())

    def test_child_output_is_bounded_without_executing_downloaded_code(self):
        log = self.root / 'child.log'
        with self.assertRaisesRegex(RuntimeError, 'bounded log'):
            provision.run_bounded([sys.executable, '-I', '-c', 'print("x" * 4096)'],
                                  {'PATH': '/usr/bin:/bin'}, log, timeout=5, maximum=128)
        self.assertLessEqual(log.stat().st_size, 128)

    def test_canary_plan_keeps_missing_sport_explicit_and_never_executes(self):
        data = self.root / 'input.json'
        data.write_text('[]')
        manifest = self.root / 'fixture.json'
        manifest.write_text(json.dumps({'schema': 'offline-runtime-numeric-canary-v1', 'synthetic': True,
                                        'files': {'input.json': provision.digest(data)},
                                        'cases': [{'sport': 'nfl'}]}))
        output = self.root / 'not-created'
        arguments = ['canary', '--fixture-manifest', str(manifest), '--fixture-sha256', provision.digest(manifest),
                     '--output', str(output)]
        with mock.patch.object(sys, 'argv', arguments), mock.patch.object(canary.provision, 'run_bounded') as child, \
             contextlib.redirect_stdout(io.StringIO()) as result:
            self.assertEqual(canary.main(), 0)
            child.assert_not_called()
        report = json.loads(result.getvalue())
        self.assertEqual(report['missing_sports'], ['mlb'])
        self.assertFalse(report['checks_passed'])
        self.assertFalse(output.exists())

    def test_canary_execute_wrong_host_refuses_before_import_or_output(self):
        data = self.root / 'input.json'
        data.write_text('[]')
        manifest = self.root / 'fixture.json'
        manifest.write_text(json.dumps({'schema': 'offline-runtime-numeric-canary-v1', 'synthetic': True,
                                        'files': {'input.json': provision.digest(data)}, 'cases': []}))
        arguments = ['canary', '--fixture-manifest', str(manifest), '--fixture-sha256', provision.digest(manifest),
                     '--output', str(self.root / 'not-created'), '--execute']
        with mock.patch.object(sys, 'argv', arguments), \
             mock.patch.object(canary.provision, 'actual_target_errors', return_value=['Wrong target']), \
             mock.patch.object(canary.provision, 'run_bounded') as child:
            with self.assertRaisesRegex(RuntimeError, 'actual qualified target'):
                canary.main()
            child.assert_not_called()
        self.assertFalse((self.root / 'not-created').exists())


if __name__ == '__main__':
    unittest.main()
