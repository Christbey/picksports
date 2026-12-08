#!/usr/bin/env python3
"""Conservative changed-path CI plan. Unknown/shared changes always run full CI."""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess

SPORTS = ('NFL', 'NBA', 'MLB', 'CBB', 'CFB', 'WCBB', 'WNBA')
HIGH_RISK = re.compile(r'elo|prediction|calibrat|canonical|billing|auth|payment|settle|grade|lock|concurr|migration|release|snapshot', re.I)


def plan(paths, root=Path('.'), force=False):
    paths = sorted(set(paths))
    result = {'full': force or not paths, 'reason': 'scheduled/manual or unknown diff' if force or not paths else 'affected paths', 'php': [], 'native': [], 'frontend': False, 'ml': False}
    sports = set()
    direct = set()
    symbols = set()
    for path in paths:
        if not (root / path).is_file():
            result.update(full=True, reason='deleted or unavailable path: ' + path)
            continue
        if path == 'docs/openapi-v2.json':
            result.update(full=True, reason='public API contract change: ' + path)
            continue
        if path.startswith(('docs/', 'outputs/')) or path in ('README.md', 'AGENTS.md'):
            continue
        if HIGH_RISK.search(path):
            result.update(full=True, reason='high-risk path: ' + path)
            continue
        if path.startswith(('resources/js/', 'resources/css/', 'frontend/', 'tests/frontend/', 'tests/browser/')):
            result['frontend'] = True
            continue
        if path.startswith('ml/'):
            result.update(full=True, reason='model runtime change: ' + path)
            result['ml'] = True
            continue
        match = re.match(r'app/(?:Actions/(?:ESPN/)?|Services/ESPN/)(' + '|'.join(SPORTS) + r')/', path)
        test_sport = next((s for s in SPORTS if re.search(r'(?:/|^)' + s + r'/|/' + s.title() + r'[A-Z]', path)), None)
        if HIGH_RISK.search(path) or path.startswith('tests/Integration/MySql/'):
            result.update(full=True, reason='high-risk path: ' + path)
        elif match:
            sports.add(match[1])
            source = (root / path).read_text()
            namespace = re.search(r'namespace\s+([^;]+);', source)
            if namespace:
                symbols.add(namespace[1] + '\\' + Path(path).stem)
        elif path.startswith('tests/') and path.endswith('Test.php') and test_sport:
            sports.add(test_sport)
            direct.add(path)
        else:
            result.update(full=True, reason='shared or unclassified path: ' + path)
    # Select whole sport cohorts, including flat named contracts outside sport folders.
    php, native = set(), set()
    dependent = set()
    for file in (root / 'tests').rglob('*Test.php'):
        relative = file.relative_to(root).as_posix()
        if symbols and any(symbol in file.read_text() for symbol in symbols):
            dependent.add(relative)
        if not any(re.search(r'(?:/|^)' + sport + r'/|/' + sport.title() + r'[A-Z]', relative) for sport in sports) and relative not in direct and relative not in dependent:
            continue
        if '/Integration/MySql/' not in relative:
            php.add(relative)
    # Native opt-in catalog is authoritative; include matching sport contracts on BOTH engines.
    import xml.etree.ElementTree as ET
    catalog = root / 'phpunit.mysql.xml'
    if catalog.exists():
        for node in ET.parse(catalog).findall('.//testsuite/*'):
            values = [Path(node.text)] if node.tag == 'file' else list((root / node.text).rglob('*Test.php'))
            for value in values:
                relative = value.as_posix() if not value.is_absolute() else value.relative_to(root).as_posix()
                if any(re.search(r'(?:/|^)' + sport + r'/|/' + sport.title() + r'[A-Z]', relative) for sport in sports) or relative in dependent:
                    native.add(relative)
    result['php'] = sorted(php)
    result['native'] = sorted(native)
    if sports and not php:
        result.update(full=True, reason='affected sport has no discovered tests')
    result['sports'] = sorted(sports)
    return result


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--paths-json')
    args = parser.parse_args()
    if args.paths_json:
        paths = json.loads(args.paths_json)
        force = False
    else:
        event = json.loads(Path(os.environ['GITHUB_EVENT_PATH']).read_text())
        name = os.environ['GITHUB_EVENT_NAME']
        force = name in ('schedule', 'workflow_dispatch')
        base = event.get('pull_request', {}).get('base', {}).get('sha') if name == 'pull_request' else event.get('before')
        head = event.get('pull_request', {}).get('head', {}).get('sha') if name == 'pull_request' else os.environ['GITHUB_SHA']
        try:
            if not base or set(base) == {'0'}:
                raise ValueError('unknown base')
            paths = subprocess.check_output(['git', 'diff', '--name-only', '--no-renames', base, head], text=True).splitlines()
        except (ValueError, subprocess.CalledProcessError):
            force, paths = True, []
    result = plan(paths, force=force)
    print(json.dumps(result, indent=2))
    Path('ci-plan.json').write_text(json.dumps(result))
    output = os.environ.get('GITHUB_OUTPUT')
    if output:
        with open(output, 'a') as stream:
            for key in ('full', 'frontend', 'ml'):
                stream.write(f'{key}={str(result[key]).lower()}\n')
            for key in ('php', 'native'):
                stream.write(f'{key}={str(bool(result[key])).lower()}\n')


if __name__ == '__main__':
    main()
