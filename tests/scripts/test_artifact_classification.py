"""Artifact retention accounting in disposable repositories; never boots Laravel."""
import gzip
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[2] / 'scripts/artifact-classification.py'
spec = importlib.util.spec_from_file_location('artifact_classification', SCRIPT)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class ArtifactClassificationTest(unittest.TestCase):
    def test_retention_rules_never_authorize_disposal_or_equate_untracked_to_temporary(self):
        cases = {
            'docs/.DS_Store': 'local_metadata',
            'outputs/production-readiness/private-checkpoints/failed.tar.gz': 'readiness_evidence',
            'outputs/production-readiness/private-checkpoints/private.key': 'recovery_sensitive',
            'outputs/production-readiness/private-clean-source/source/checkout/app.php': 'source_reproduction_candidate',
            'outputs/study-dataset.jsonl': 'model_historical_provenance',
            'docs/archive/old.md': 'historical_documentation',
            'docs/local-development.md': 'current_guidance',
            'outputs/unattributed.bin': 'unclassified',
        }
        for path, expected in cases.items():
            row = module.classify(path, False)
            self.assertEqual(expected, row['class'], path)
            self.assertFalse(row['disposal_authorized'])
        self.assertEqual('analysis_evidence', module.classify('outputs/report.json', True)['class'])

    def test_hashes_references_exclusions_and_manifest_output_safety(self):
        with tempfile.TemporaryDirectory(prefix='artifact-classification-') as directory:
            root = Path(directory)
            subprocess.run(['git', 'init', '--quiet', str(root)], check=True)
            for path, text in {
                'docs/guide.md': '[report](../outputs/report.json)\n',
                'outputs/report.json': '{"retained":true}',
                'outputs/no-reference.json': '{}',
                'docs/.DS_Store': 'fixture metadata',
                'outputs/production-readiness/private-clean-source/a/checkout/source.ts': 'not scanned',
                'outputs/cleanup/artifact-classification/excluded.json': 'previous generated report',
            }.items():
                p = root / path
                p.parent.mkdir(parents=True, exist_ok=True)
                p.write_text(text)
            (root / 'outputs/link').symlink_to(root / 'docs/guide.md')
            (root / 'outputs/linked-directory').symlink_to(root / 'docs', target_is_directory=True)
            subprocess.run(['git', '-C', str(root), 'add', 'docs/guide.md', 'outputs/report.json'], check=True)
            subprocess.run(['git', '-C', str(root), '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                            '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', 'commit', '--quiet', '-m', 'fixture'], check=True)
            result = module.build(root)
            rows = {row['path']: row for row in result['files']}
            self.assertTrue(result['complete'])
            self.assertEqual(5, len(rows))
            self.assertEqual(1, rows['outputs/report.json']['reference_count'])
            sources = result['reference_scan']['reference_sets'][rows['outputs/report.json']['reference_set']]
            self.assertEqual(['docs/guide.md'], sources)
            self.assertIn('sha256', result['reference_scan']['sources']['docs/guide.md'])
            self.assertIn('not_proof_of_disuse', rows['outputs/no-reference.json']['reference_status'])
            self.assertEqual(3, len(result['excluded_entries']))
            before = result['inventory_sha256']
            (root / 'outputs/report.json').write_text('{"retained":false}')
            self.assertNotEqual(before, module.build(root)['inventory_sha256'])
            with self.assertRaises(OSError):
                module.regular_bytes(root / 'outputs/link')
            bad = subprocess.run([sys.executable, str(SCRIPT), '--root', str(root), '--manifest', str(root / 'docs/overwrite.json')], capture_output=True)
            self.assertNotEqual(0, bad.returncode)
            self.assertFalse((root / 'docs/overwrite.json').exists())
            destination = root / module.REPORT_DIRECTORY / 'manifest.json.gz'
            good = subprocess.run([sys.executable, str(SCRIPT), '--root', str(root), '--manifest', str(destination)], capture_output=True, check=True)
            summary = json.loads(good.stdout)
            manifest = json.loads(gzip.decompress(destination.read_bytes()))
            self.assertEqual(summary['inventory_sha256'], manifest['inventory_sha256'])
            refused = subprocess.run([sys.executable, str(SCRIPT), '--root', str(root), '--manifest', str(destination)], capture_output=True)
            self.assertNotEqual(0, refused.returncode)
            self.assertEqual(manifest, json.loads(gzip.decompress(destination.read_bytes())))

    def test_nonregular_file_is_refused_without_waiting_for_a_writer(self):
        import os
        with tempfile.TemporaryDirectory(prefix='artifact-classification-fifo-') as directory:
            path = Path(directory) / 'pipe'
            os.mkfifo(path)
            with self.assertRaises(ValueError):
                module.regular_bytes(path, fingerprint_only=True)

    def test_hashing_is_streamed_but_reference_reads_are_bounded(self):
        with tempfile.TemporaryDirectory(prefix='artifact-classification-stream-') as directory:
            path = Path(directory) / 'archive.bin'
            path.write_bytes(b'x' * (module.MAX_REFERENCE_BYTES + 1))
            digest, metadata = module.regular_bytes(path, fingerprint_only=True)
            self.assertEqual(64, len(digest))
            self.assertEqual(module.MAX_REFERENCE_BYTES + 1, metadata.st_size)
            with self.assertRaises(ValueError):
                module.regular_bytes(path)


if __name__ == '__main__':
    unittest.main()
