import hashlib
import importlib.util
import io
import json
from pathlib import Path
import shutil
import sys
import tarfile
import tempfile
import unittest
from unittest import mock
import types
import encodings
import pathlib

D = Path(__file__).resolve().parent
C = D.parent
sys.path.insert(0, str(D))
import ml_owned_prefix as owned
from ml_runtime_source import source_bindings
spec = importlib.util.spec_from_file_location('extractor', D/'inspect-pbs-archive.py')
extractor = importlib.util.module_from_spec(spec)
spec.loader.exec_module(extractor)


class PrefixTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.source = self.root/'A/source'
        self.source.mkdir(parents=True)
        for sport in ['nfl', 'mlb']:
            base = self.source/'ml'/sport
            (base/'src/pkg').mkdir(parents=True)
            (base/'config').mkdir()
            for name in ['pyproject.toml','requirements.lock.txt','README.md','Dockerfile']:
                (base/name).write_text('synthetic')
            (base/'src/pkg/__init__.py').write_text('synthetic = True')
            (base/'config/settings.json').write_text('{}')
        (self.source/'ml/runtime').mkdir()
        shutil.copy2(C/'ml/runtime/requirements-linux-aarch64-cp312.lock',self.source/'ml/runtime/requirements-linux-aarch64-cp312.lock')
        (self.source/'scripts').mkdir()
        self.names = [Path(name).name for name in owned.ADMISSION_INPUTS] + ['install-ml-packages.sh']
        for name in self.names:
            (self.source/'scripts'/name).write_text('synthetic source '+name)
        self.prefix = self.root/'A/python'
        (self.prefix/'bin').mkdir(parents=True)
        (self.prefix/'bin/python3.12').write_bytes(b'synthetic inert interpreter; NEVER EXECUTED')
        self.receipt = self.root/'A/runtime-receipt.json'
        self.data = owned.receipt_data(self.prefix, self.source, 'a'*64)
        self.pin = self.write()
    def tearDown(self): self.temp.cleanup()
    def write(self):
        self.receipt.write_text(json.dumps(self.data))
        return hashlib.sha256(self.receipt.read_bytes()).hexdigest()
    def check(self): return owned.verify(self.prefix,self.source,self.receipt,self.pin,full_inventory=True)
    def test_positive_then_real_A_to_B_rename(self):
        self.check()
        (self.root/'A').rename(self.root/'B')
        self.assertFalse((self.root/'A').exists())
        self.prefix=self.root/'B/python'
        self.source=self.root/'B/source'
        self.receipt=self.root/'B/runtime-receipt.json'
        self.check()
    def test_exact192MiB_sparse_member_admitted_without_reading_payload(self):
        large=self.prefix/'libllvmlite.so'
        with large.open('wb') as stream:stream.truncate(owned.PREFIX_FILE_LIMIT)
        with mock.patch.object(owned,'sha_file',return_value='a'*64):
            self.assertEqual(owned.inventory(self.prefix)['libllvmlite.so']['bytes'],201326592)
    def test_over192MiB_sparse_member_refuses_before_hashing(self):
        large=self.prefix/'libllvmlite.so'
        with large.open('wb') as stream:stream.truncate(owned.PREFIX_FILE_LIMIT+1)
        with mock.patch.object(owned,'sha_file',return_value='a'*64):
            with self.assertRaisesRegex(ValueError,'file_budget'):owned.inventory(self.prefix)
    def test_modified_interpreter_refuses(self):
        (self.prefix/'bin/python3.12').write_text('changed')
        with self.assertRaises(ValueError):self.check()
    def test_changed_regular_library_refuses(self):
        (self.prefix/'other.py').write_text('late addition')
        with self.assertRaises(ValueError):self.check()
    def test_wrong_receipt_pin_refuses(self):
        self.pin='0'*64
        with self.assertRaises(ValueError):self.check()
    def test_wrong_archive_binding_refuses(self):
        self.data['archive']['sha256']='0'*64;self.pin=self.write()
        with self.assertRaises(ValueError):self.check()
    def test_tampered_lock_refuses_even_rehashed_receipt(self):
        self.data['lock_sha256']='0'*64;self.pin=self.write()
        with self.assertRaises(ValueError):self.check()
    def test_changed_admission_source_refuses(self):
        (self.source/'scripts/ml_owned_prefix.py').write_text('changed')
        with self.assertRaises(ValueError):self.check()
    def load_probe(self):
        spec=importlib.util.spec_from_file_location('owned_probe',D/'check-ml-runtime.py')
        module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
        return module
    def target(self, probe):
        return mock.patch.multiple(probe.sys, prefix=str(self.prefix), base_prefix=str(self.prefix), version_info=(3,12,16), executable=str(self.prefix/'bin/python3.12'))
    def test_system_prefix_without_receipt_still_refuses(self):
        probe=self.load_probe()
        with self.target(probe),mock.patch.object(probe.platform,'system',return_value='Linux'),mock.patch.object(probe.platform,'machine',return_value='aarch64'):
            with self.assertRaisesRegex(ValueError,'isolated_versioned_venv_required'):probe.inspect(self.source,['nfl'])
    def test_owned_mode_bad_receipt_stops_before_dependency_lookup(self):
        probe=self.load_probe()
        with self.target(probe),mock.patch.object(probe.platform,'system',return_value='Linux'),mock.patch.object(probe.platform,'machine',return_value='aarch64'),mock.patch.object(probe,'validate_installed_closure') as lookup:
            with self.assertRaisesRegex(ValueError,'receipt_hash_mismatch'):probe.inspect(self.source,['nfl'],self.receipt,'0'*64)
            lookup.assert_not_called()
    def test_owned_mode_rejects_global_stdlib_origin(self):
        probe=self.load_probe()
        with self.target(probe),mock.patch.object(probe.platform,'system',return_value='Linux'),mock.patch.object(probe.platform,'machine',return_value='aarch64'):
            with self.assertRaisesRegex(ValueError,'stdlib_or_interpreter_escape'):probe.inspect(self.source,['nfl'],self.receipt,self.pin)
    def test_actual_inspect_rejects_installed_file_drift_before_metadata(self):
        probe=self.load_probe()
        library=self.prefix/'dependency-code.py'
        library.write_text('original')
        self.data=owned.receipt_data(self.prefix,self.source,'a'*64);self.pin=self.write()
        library.write_text('tampered')
        with self.target(probe),mock.patch.object(probe.platform,'system',return_value='Linux'),mock.patch.object(probe.platform,'machine',return_value='aarch64'),mock.patch.object(probe,'validate_installed_closure') as lookup:
            with self.assertRaisesRegex(ValueError,'inventory_changed'):probe.inspect(self.source,['nfl'],self.receipt,self.pin)
            lookup.assert_not_called()
    def test_owned_mode_synthetic_origins_and_real_receipt_positive(self):
        probe=self.load_probe()
        package='picksports_nfl_ml'
        expected=self.source/'ml/nfl/src'/package;expected.mkdir();(expected/'__init__.py').write_text('synthetic=True')
        installed=self.prefix/'lib/python3.12/site-packages'/package;installed.mkdir(parents=True);shutil.copy2(expected/'__init__.py',installed/'__init__.py')
        for name in ['encodings.py','json.py','pathlib.py']:(self.prefix/name).write_text('inert stdlib identity fixture')
        self.data['source_bindings']=source_bindings(self.source);self.data['prefix_inventory']=owned.inventory(self.prefix);self.pin=self.write()
        with self.target(probe),mock.patch.object(probe.platform,'system',return_value='Linux'),mock.patch.object(probe.platform,'machine',return_value='aarch64'),mock.patch.object(encodings,'__file__',str(self.prefix/'encodings.py')),mock.patch.object(json,'__file__',str(self.prefix/'json.py')),mock.patch.object(pathlib,'__file__',str(self.prefix/'pathlib.py')),mock.patch.object(probe,'validate_installed_closure') as closure,mock.patch.object(probe.importlib.util,'find_spec',return_value=types.SimpleNamespace(origin=str(installed/'__init__.py'))):
            self.assertEqual(probe.inspect(self.source,['nfl'],self.receipt,self.pin)['status'],'ready')
            closure.assert_called_once()
    def test_outside_symlink_refuses(self):
        (self.prefix/'outside').symlink_to('/usr/bin/python3')
        with self.assertRaises(ValueError):owned.inventory(self.prefix)


class ArchiveTests(unittest.TestCase):
    def payload(self,members):
        data=io.BytesIO()
        with tarfile.open(fileobj=data,mode='w:gz') as archive:
            for name,kind,target in members:
                info=tarfile.TarInfo(name)
                if kind=='file':info.size=1;archive.addfile(info,io.BytesIO(b'x'))
                elif kind=='link':info.type=tarfile.SYMTYPE;info.linkname=target;archive.addfile(info)
                elif kind=='hard':info.type=tarfile.LNKTYPE;info.linkname=target;archive.addfile(info)
        return data.getvalue()
    def test_safe_internal_symlink(self):
        entries,total=extractor.inspect(self.payload([('python/bin/python3.12','file',''),('python/bin/python3','link','python3.12')]))
        self.assertEqual(len(entries),2);self.assertEqual(total,1)
    def test_traversal(self):
        with self.assertRaises(ValueError):extractor.inspect(self.payload([('../escape','file','')]))
    def test_hardlink(self):
        with self.assertRaises(ValueError):extractor.inspect(self.payload([('python/bin/python3.12','hard','outside')]))
    def test_absolute_symlink(self):
        with self.assertRaises(ValueError):extractor.inspect(self.payload([('python/bin/python3.12','file',''),('python/out','link','/etc/passwd')]))
    def test_duplicate(self):
        with self.assertRaises(ValueError):extractor.inspect(self.payload([('python/bin/python3.12','file',''),('python/bin/python3.12','file','')]))
    def test_file_under_symlink(self):
        with self.assertRaises(ValueError):extractor.inspect(self.payload([('python/bin/python3.12','file',''),('python/link','link','bin/python3.12'),('python/link/child','file','')]))


class RunnerContractTest(unittest.TestCase):
    def test_wrong_actual_target_refuses_before_owner_or_network(self):
        spec=importlib.util.spec_from_file_location('owned_relocation_runner',D/'qualify-owned-ml-relocation.py')
        runner=importlib.util.module_from_spec(spec);spec.loader.exec_module(runner)
        with tempfile.TemporaryDirectory() as tmp:
            owner=Path(tmp)/'must-not-exist'
            with mock.patch.object(runner.sys,'argv',['runner','--source',str(D),'--owner',str(owner),'--execute']),mock.patch.object(runner.platform,'system',return_value='Darwin'),mock.patch.object(runner.urllib.request,'build_opener') as network:
                with self.assertRaisesRegex(ValueError,'target_required_before_any_download'):runner.main()
                network.assert_not_called();self.assertFalse(owner.exists())


class DownloadContractTest(unittest.TestCase):
    def setUp(self):
        spec=importlib.util.spec_from_file_location('transport_runner',D/'qualify-owned-ml-relocation.py')
        self.runner=importlib.util.module_from_spec(spec);spec.loader.exec_module(self.runner)
    def test_redirect_host_scheme_credentials_and_hop_limit(self):
        runner=self.runner
        for url in ['http://github.com/asset','https://evil.example/asset','https://user:password@github.com/asset']:
            self.assertFalse(runner.asset_url_allowed(url))
        handler=runner.BoundedGithubRedirect()
        request=runner.urllib.request.Request(runner.URL)
        for _ in range(3):handler.redirect_request(request,None,302,'found',{},'https://release-assets.githubusercontent.com/asset')
        with self.assertRaises(ValueError):handler.redirect_request(request,None,302,'found',{},'https://github.com/asset')
    def transport(self, payload, size, digest, times=None):
        runner=self.runner
        class Response(io.BytesIO):
            status=200
            def geturl(self):return 'https://release-assets.githubusercontent.com/asset'
        opener=types.SimpleNamespace(open=lambda *a,**k:Response(payload))
        with tempfile.TemporaryDirectory() as tmp,mock.patch.object(runner.urllib.request,'build_opener',return_value=opener),mock.patch.object(runner,'SIZE',size),mock.patch.object(runner,'SHA',digest):
            path=Path(tmp)/'asset.tar.gz'
            if times is None:
                runner.download_asset(path)
            else:
                with mock.patch.object(runner.time,'monotonic',side_effect=times):runner.download_asset(path)
            self.assertEqual(path.read_bytes(),payload)
    def test_exact_synthetic_transport_positive(self):
        payload=b'inert transport bytes, never extracted or executed'
        self.transport(payload,len(payload),hashlib.sha256(payload).hexdigest())
    def test_overlong_and_wrong_digest_transport_refuse(self):
        for size,digest in [(1,'a'*64),(3,'0'*64)]:
            with self.assertRaises(ValueError):self.transport(b'abc',size,digest)
    def test_final_read_after_deadline_cannot_pass(self):
        with self.assertRaises(TimeoutError):self.transport(b'abc',3,hashlib.sha256(b'abc').hexdigest(),[0,0,121])


if __name__=='__main__':unittest.main()
