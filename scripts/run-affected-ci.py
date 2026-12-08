#!/usr/bin/env python3
"""Run selected canonical tests with the existing execution-completeness guard."""
import argparse
import json
from pathlib import Path
import subprocess

parser = argparse.ArgumentParser()
parser.add_argument('engine', choices=('php', 'native'))
args = parser.parse_args()
plan = json.loads(Path('ci-plan.json').read_text())
paths = plan[args.engine]
if not paths or len(paths) != len(set(paths)):
    raise SystemExit('Empty/duplicate selection refused')
for path in paths:
    if not path.startswith('tests/') or not path.endswith('Test.php') or '..' in Path(path).parts or not Path(path).is_file():
        raise SystemExit('Invalid selection refused')
directory = Path('storage/framework/testing/affected-' + args.engine)
directory.mkdir(parents=True, exist_ok=True)
command = ['php', '-d', 'memory_limit=1536M', 'vendor/bin/pest']
if args.engine == 'native':
    command += ['--configuration=phpunit.mysql.xml']
excluded = 'ci-isolated-interop,sqlite-engine-only-contract' if args.engine == 'native' else 'ci-isolated-interop'
command += ['--exclude-group=' + excluded]
command += paths
subprocess.run(command + ['--list-tests-xml=' + str(directory / 'full.xml'), '--do-not-cache-result'], check=True)
(directory / 'planned-1.xml').write_bytes((directory / 'full.xml').read_bytes())
import os
environment = dict(os.environ, PICKSPORTS_PHP_CI_EVENTS=str(directory / 'events-1.jsonl'))
subprocess.run(command + ['--bootstrap=scripts/php-ci-bootstrap.php', '--log-junit=' + str(directory / 'junit-1.xml'), '--fail-on-empty-test-suite', '--do-not-cache-result', '--compact'], env=environment, check=True)
subprocess.run(['python3', 'scripts/verify-php-ci-results.py', str(directory), '--shards=1'], check=True)
