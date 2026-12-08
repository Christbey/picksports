import importlib.util
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('select_ci', Path(__file__).with_name('select-ci.py'))
selector = importlib.util.module_from_spec(spec)
spec.loader.exec_module(selector)


class SelectionTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        files = {
            'app/Actions/ESPN/CBB/SyncGameDetails.php': '<?php namespace App\\Actions\\ESPN\\CBB; class SyncGameDetails {}',
            'tests/Feature/CBB/DetailsTest.php': '<?php',
            'tests/Feature/ESPN/SharedDetailsTest.php': '<?php use App\\Actions\\ESPN\\CBB\\SyncGameDetails;',
            'tests/Feature/NFL/DetailsTest.php': '<?php',
            'tests/Integration/MySql/CbbDetailsTest.php': '<?php',
            'phpunit.mysql.xml': '<phpunit><testsuites><testsuite><directory>tests/Integration/MySql</directory></testsuite></testsuites></phpunit>',
            'docs/example.md': 'docs',
            'docs/openapi-v2.json': '{}',
            'resources/js/pages/CBB/Game.vue': 'vue',
            'resources/js/pages/auth/Login.vue': 'auth',
            'database/migrations/example.php': 'migration',
            'app/Models/CBB/Game.php': 'model',
            'app/Actions/CBB/GeneratePrediction.php': 'prediction',
            'app/Actions/ESPN/AbstractSyncGameDetails.php': 'shared',
            'ml/nfl/model.py': 'model',
            '.github/workflows/tests.yml': 'workflow',
        }
        for name, content in files.items():
            file = self.root / name
            file.parent.mkdir(parents=True, exist_ok=True)
            file.write_text(content)

    def test_routine_selects_sport_and_importing_contracts_on_both_engines(self):
        result = selector.plan(['app/Actions/ESPN/CBB/SyncGameDetails.php'], self.root)
        self.assertFalse(result['full'])
        self.assertEqual(result['php'], ['tests/Feature/CBB/DetailsTest.php', 'tests/Feature/ESPN/SharedDetailsTest.php'])
        self.assertEqual(result['native'], ['tests/Integration/MySql/CbbDetailsTest.php'])

    def test_high_risk_and_unclassified_changes_get_full_suite(self):
        for path in ['database/migrations/example.php', 'app/Models/CBB/Game.php', 'app/Actions/CBB/GeneratePrediction.php', 'app/Actions/ESPN/AbstractSyncGameDetails.php', 'ml/nfl/model.py', '.github/workflows/tests.yml', 'resources/js/pages/auth/Login.vue', 'docs/openapi-v2.json']:
            with self.subTest(path=path):
                self.assertTrue(selector.plan([path], self.root)['full'])

    def test_documentation_only_does_not_start_database_tests(self):
        result = selector.plan(['docs/example.md'], self.root)
        self.assertFalse(result['full'])
        self.assertEqual(result['php'], [])
        self.assertEqual(result['native'], [])

    def test_frontend_gets_frontend_checks(self):
        result = selector.plan(['resources/js/pages/CBB/Game.vue'], self.root)
        self.assertTrue(result['frontend'])
        self.assertFalse(result['full'])

    def test_unknown_deleted_and_empty_diffs_fail_closed(self):
        self.assertTrue(selector.plan([], self.root)['full'])
        self.assertTrue(selector.plan(['deleted.php'], self.root)['full'])

    def test_schedule_and_manual_force_full(self):
        self.assertTrue(selector.plan(['docs/example.md'], self.root, force=True)['full'])


if __name__ == '__main__':
    unittest.main()
