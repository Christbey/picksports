"""Only inert archive bytes are extracted; no interpreter or package is executed."""
import copy
import gzip
import hashlib
import importlib.util
import io
import json
from pathlib import Path
import shutil
import sys
import tarfile
import unittest
from unittest import mock

D = Path(__file__).resolve().parent
sys.path.insert(0, str(D))
import test_package_owned_ml_runtime as packages
spec = importlib.util.spec_from_file_location('runtime_extractor', D / 'extract-owned-ml-runtime.py')
extractor = importlib.util.module_from_spec(spec)
spec.loader.exec_module(extractor)


class ExtractTests(unittest.TestCase):
    def setUp(self):
        self.package_fixture = packages.PackageTests(methodName='runTest')
        self.package_fixture.setUp()
        self.root = self.package_fixture.root
        self.source = self.package_fixture.source
        shutil.copy2(D / 'package-owned-ml-runtime.py', self.source / 'scripts/package-owned-ml-runtime.py')
        self.package_fixture.package()
        self.archive = self.package_fixture.output / 'runtime.tar.gz'
        self.manifest = self.package_fixture.output / 'runtime-manifest.json'
        self.destination = self.root / 'installed'

    def tearDown(self):
        self.package_fixture.tearDown()

    def extract(self):
        return extractor.extract(self.archive, self.manifest, self.source, self.destination)

    def repin(self, payload=None, entries=None, file_bytes=None):
        if payload is not None:
            self.archive.write_bytes(payload)
        manifest = json.loads(self.manifest.read_text())
        manifest['archive']['sha256'] = hashlib.sha256(self.archive.read_bytes()).hexdigest()
        manifest['archive']['bytes'] = self.archive.stat().st_size
        if entries is not None:
            manifest['archive']['entries'] = entries
        if file_bytes is not None:
            manifest['archive']['expanded_file_bytes'] = file_bytes
        self.manifest.write_text(json.dumps(manifest))

    def append(self, name, kind=tarfile.REGTYPE, link='', mode=0o600, size=None):
        rows = []
        with tarfile.open(self.archive, 'r:gz') as incoming:
            for member in incoming:
                rows.append((copy.copy(member), incoming.extractfile(member).read() if member.isfile() else None))
        extra = tarfile.TarInfo(name)
        extra.type, extra.linkname, extra.mode = kind, link, mode
        extra.size = (1 if size is None else size) if kind == tarfile.REGTYPE else 0
        rows.append((extra, b'x' if extra.size == 1 else None))
        output = io.BytesIO()
        with tarfile.open(fileobj=output, mode='w:gz') as archive:
            for member, data in rows:
                archive.addfile(member, None if data is None else io.BytesIO(data))
        self.repin(output.getvalue(), len(rows), sum(member.size for member, _ in rows if member.isfile()))

    def assert_no_publication(self):
        self.assertFalse(self.destination.exists())

    def test_exact_inert_prefix_and_receipt_are_preserved_after_real_exclusive_publication(self):
        expected = packages.packer.inventory(self.package_fixture.prefix)
        result = self.extract()
        self.assertEqual(packages.packer.inventory(self.destination / 'python'), expected)
        self.assertEqual((self.destination / 'runtime-receipt.json').read_bytes(), self.package_fixture.receipt.read_bytes())
        self.assertEqual(result['status'], 'extracted_hash_verified_not_activated')
        self.assertFalse(result['activation_performed'])
        self.assertEqual(json.loads((self.destination / 'extraction-result.json').read_text()), result)

    def test_internal_relative_link_survives_extraction_and_receipt_verification(self):
        fixture = self.package_fixture
        (fixture.prefix / 'bin/python3').symlink_to('python3.12')
        fixture.receipt.write_text(json.dumps(packages.fixtures.owned.receipt_data(fixture.prefix, self.source, 'a' * 64)))
        pin = hashlib.sha256(fixture.receipt.read_bytes()).hexdigest()
        fixture.change_result(lambda d: d.update(receipt_sha256=pin))
        shutil.rmtree(fixture.output)
        fixture.package()
        self.extract()
        link = self.destination / 'python/bin/python3'
        self.assertTrue(link.is_symlink())
        self.assertEqual(str(link.readlink()), 'python3.12')

    def test_destination_cannot_be_inside_a_release_source_package(self):
        self.destination = self.source / 'ml/nfl/new-runtime'
        with self.assertRaisesRegex(ValueError, 'overlaps_release_root'):
            self.extract()
        self.assert_no_publication()

    def test_wrong_actual_host_refuses_before_destination_or_staging(self):
        with mock.patch.object(extractor.platform, 'machine', return_value='x86_64'):
            with self.assertRaisesRegex(ValueError, 'linux_arm_bootstrap'):
                self.extract()
        self.assert_no_publication()
        self.assertEqual(list(self.root.glob('installed.staging-*')), [])

    def test_archive_pin_mismatch_refuses_before_writing(self):
        self.archive.write_bytes(self.archive.read_bytes() + b'changed')
        with self.assertRaisesRegex(ValueError, 'archive_pin_mismatch'):
            self.extract()
        self.assert_no_publication()

    def test_release_source_drift_refuses_before_writing(self):
        (self.source / 'ml/nfl/Dockerfile').write_text('different release')
        with self.assertRaisesRegex(ValueError, 'manifest_release_mismatch'):
            self.extract()
        self.assert_no_publication()

    def test_existing_runtime_is_never_replaced(self):
        self.destination.mkdir()
        (self.destination / 'marker').write_text('original')
        with self.assertRaisesRegex(ValueError, 'new_owned_runtime_destination'):
            self.extract()
        self.assertEqual((self.destination / 'marker').read_text(), 'original')

    def test_runtime_created_after_admission_is_preserved_by_native_exclusive_rename(self):
        original = extractor.publish_noreplace
        def appeared(staging, destination):
            destination.mkdir()
            (destination / 'marker').write_text('concurrent original')
            original(staging, destination)
        with mock.patch.object(extractor, 'publish_noreplace', appeared):
            with self.assertRaises(FileExistsError):
                self.extract()
        self.assertEqual(list(self.destination.iterdir()), [self.destination / 'marker'])
        self.assertEqual((self.destination / 'marker').read_text(), 'concurrent original')

    def test_privileged_mode_traversal_hardlink_and_absolute_link_are_rejected(self):
        original_archive = self.archive.read_bytes()
        original_manifest = self.manifest.read_bytes()
        cases = [('../escape', tarfile.REGTYPE, '', 0o600),
                 ('python/hard', tarfile.LNKTYPE, 'python/bin/python3.12', 0o600),
                 ('python/absolute', tarfile.SYMTYPE, '/etc/passwd', 0o777),
                 ('python/privileged', tarfile.REGTYPE, '', 0o4755),
                 ('python/fifo', tarfile.FIFOTYPE, '', 0o600)]
        for name, kind, link, mode in cases:
            with self.subTest(name=name):
                self.archive.write_bytes(original_archive)
                self.manifest.write_bytes(original_manifest)
                self.append(name, kind, link, mode)
                with self.assertRaises(ValueError):
                    self.extract()
                self.assert_no_publication()
                self.assertEqual(list(self.root.glob('installed.staging-*')), [])

    def test_duplicate_members_are_rejected_before_writing(self):
        self.append('python/bin/python3.12')
        with self.assertRaisesRegex(ValueError, 'member_path_or_count'):
            self.extract()
        self.assert_no_publication()

    def test_oversized_extended_header_refuses_before_allocating_body(self):
        info = tarfile.TarInfo('pax')
        info.type, info.size = tarfile.XHDTYPE, 65537
        self.repin(gzip.compress(info.tobuf(format=tarfile.USTAR_FORMAT)))
        with self.assertRaisesRegex(ValueError, 'extended_header_budget'):
            self.extract()
        with self.assertRaisesRegex(ValueError, 'extended header budget'):
            packages.fixtures.extractor.inspect(self.archive.read_bytes())
        self.assert_no_publication()

    def test_sparse_metadata_is_refused_before_stdlib_sparse_map_processing(self):
        cases = [({}, tarfile.GNUTYPE_SPARSE),
                 ({'GNU.sparse.major': '1', 'GNU.sparse.minor': '0', 'GNU.sparse.name': 'python/sparse'}, tarfile.REGTYPE),
                 ({'GNU.sparse.map': '0,1'}, tarfile.REGTYPE),
                 ({'GNU.sparse.size': '1'}, tarfile.REGTYPE)]
        for headers, kind in cases:
            with self.subTest(headers=headers, kind=kind):
                info = tarfile.TarInfo('python/sparse')
                info.type, info.size, info.pax_headers = kind, 0, headers
                payload = gzip.compress(info.tobuf(format=tarfile.PAX_FORMAT) + b'1000000000\n'.ljust(512, b'\0'))
                self.repin(payload)
                with mock.patch.object(tarfile.TarInfo, '_proc_sparse', side_effect=AssertionError('base sparse reader ran')), mock.patch.object(tarfile.TarInfo, '_proc_gnusparse_10', side_effect=AssertionError('base sparse map reader ran')):
                    with self.assertRaisesRegex(ValueError, 'runtime_tar_.*unsupported'):
                        self.extract()
                    with self.assertRaisesRegex(ValueError, 'runtime_tar_.*unsupported'):
                        packages.fixtures.extractor.inspect(payload)
                self.assert_no_publication()
                self.assertEqual(list(self.root.glob('installed.staging-*')), [])

    def test_wrong_receipt_pin_never_publishes_extracted_code(self):
        manifest = json.loads(self.manifest.read_text())
        manifest['receipt_sha256'] = '0' * 64
        self.manifest.write_text(json.dumps(manifest))
        with self.assertRaisesRegex(ValueError, 'receipt_hash_mismatch'):
            self.extract()
        self.assert_no_publication()

    def test_free_space_reserve_refusal_precedes_any_destination_write(self):
        with mock.patch.object(extractor.shutil, 'disk_usage', return_value=type('Disk', (), {'free': 1})()):
            with self.assertRaisesRegex(ValueError, 'free_space_reserve'):
                self.extract()
        self.assert_no_publication()
        self.assertEqual(list(self.root.glob('installed.staging-*')), [])


if __name__ == '__main__':
    unittest.main()
