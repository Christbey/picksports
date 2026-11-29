#!/usr/bin/env python3
"""PREP: existing disposable ARM CI only; never activates a production runtime."""
import argparse
import hashlib
import importlib.util
import json
import os
import platform
import re
from pathlib import Path
import shutil
import signal
import subprocess
import sys
import time
import urllib.request
import urllib.parse

sys.path.insert(0, str(Path(__file__).resolve().parent))

from ml_owned_prefix import ADMISSION_INPUTS, inventory
from ml_runtime_source import source_bindings

URL = 'https://github.com/astral-sh/python-build-standalone/releases/download/20261124/cpython-3.12.16%2B20261124-aarch64-unknown-linux-gnu-install_only_stripped.tar.gz'
SHA = '518e24b37e356775d82d5609cd9d48e27e211381a39ae416381ba696bf76c25c'
SIZE = 29463499


def asset_url_allowed(url):
    value = urllib.parse.urlsplit(url)
    return (value.scheme == 'https' and value.hostname in ['github.com', 'release-assets.githubusercontent.com']
            and value.username is None and value.password is None and value.port in [None, 443] and not value.fragment)


class BoundedGithubRedirect(urllib.request.HTTPRedirectHandler):
    hops = 0
    def redirect_request(self, request, fp, code, message, headers, newurl):
        self.hops += 1
        if self.hops > 3 or not asset_url_allowed(newurl):
            raise ValueError('asset_redirect_refused')
        return super().redirect_request(request, fp, code, message, headers, newurl)


def download_asset(archive):
    if archive.exists() or archive.is_symlink() or not asset_url_allowed(URL):
        raise ValueError('asset_destination_or_url_refused')
    if signal.getitimer(signal.ITIMER_REAL) != (0.0, 0.0):
        raise ValueError('unexpected_inherited_alarm')
    previous = signal.getsignal(signal.SIGALRM)
    def expired(signum, frame): raise TimeoutError('asset_whole_transfer_deadline')
    signal.signal(signal.SIGALRM, expired)
    signal.setitimer(signal.ITIMER_REAL, 120)
    started = time.monotonic()
    digest = hashlib.sha256(); count = 0
    try:
        request = urllib.request.Request(URL, headers={'Accept-Encoding':'identity', 'User-Agent':'picksports-owned-runtime-qualification/1'})
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), BoundedGithubRedirect())
        with opener.open(request, timeout=30) as incoming, archive.open('xb') as output:
            if incoming.status != 200 or not asset_url_allowed(incoming.geturl()):
                raise ValueError('asset_transport_refused')
            while True:
                if time.monotonic()-started >= 120:
                    raise TimeoutError('asset_whole_transfer_deadline')
                chunk = incoming.read(65536)
                if time.monotonic()-started >= 120:
                    raise TimeoutError('asset_whole_transfer_deadline')
                if not chunk: break
                count += len(chunk)
                if count > SIZE:
                    raise ValueError('asset_byte_budget')
                digest.update(chunk); output.write(chunk)
        if count != SIZE or digest.hexdigest() != SHA:
            raise ValueError('asset_identity')
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
        signal.signal(signal.SIGALRM, previous)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--source', type=Path, required=True)
    parser.add_argument('--owner', type=Path, required=True)
    parser.add_argument('--execute', action='store_true', required=True)
    args = parser.parse_args()
    if (sys.implementation.name, sys.version_info[:3], platform.system(), platform.machine()) != ('cpython', (3, 12, 16), 'Linux', 'aarch64'):
        raise ValueError('actual_disposable_ARM_31216_target_required_before_any_download')
    source = args.source.resolve(strict=True)
    owner = args.owner.absolute()
    runner_temp = Path(os.environ['RUNNER_TEMP']).resolve(strict=True)
    if owner.exists() or owner.is_symlink() or owner.parent.resolve() != runner_temp or '\n' in str(owner):
        raise ValueError('fresh_direct_runner_temp_owner_required')
    owner.mkdir(mode=0o700)
    logs = owner/'logs'; logs.mkdir()
    temporary = owner/'tmp'; temporary.mkdir()
    deadline = time.monotonic() + 840
    phases = []
    env = {'PATH': os.environ['PATH'], 'HOME': str(owner), 'TMPDIR': str(temporary), 'LANG': 'C',
           'PYTHONNOUSERSITE': '1', 'PYTHONDONTWRITEBYTECODE': '1', 'PIP_CONFIG_FILE': '/dev/null',
           'PIP_DISABLE_PIP_VERSION_CHECK': '1', 'OMP_NUM_THREADS': '1', 'OPENBLAS_NUM_THREADS': '1',
           'MKL_NUM_THREADS': '1', 'NUMBA_NUM_THREADS': '1', 'NUMBA_CACHE_DIR': str(temporary/'numba'),
           'AWS_EC2_METADATA_DISABLED': 'true'}

    provision_spec = importlib.util.spec_from_file_location('relocation_bounded_provision', source/'scripts/provision-ml-runtime.py')
    provision = importlib.util.module_from_spec(provision_spec)
    provision_spec.loader.exec_module(provision)
    os.chdir(source)

    def run(name, command, seconds, extra=None):
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise ValueError('aggregate_deadline')
        target = logs/(name+'.log')
        # Reuse the reviewed selector-based timeout/output/group-reaping boundary.
        provision.run_bounded(command, {**env, **(extra or {})}, target,
                              timeout=min(seconds, remaining), maximum=1048576)
        phases.append({'name': name, 'exit_code': 0,
                       'log_sha256': hashlib.sha256(target.read_bytes()).hexdigest()})

    archive = owner/'cpython.tar.gz'
    download_asset(archive)
    A, B = owner/'A', owner/'B'
    extract_spec = importlib.util.spec_from_file_location('pbs_extract', source/'scripts/inspect-pbs-archive.py')
    extract = importlib.util.module_from_spec(extract_spec); extract_spec.loader.exec_module(extract)
    extract.extract(archive, A)
    staged = A/'source'
    selected = set(source_bindings(source)) | set(ADMISSION_INPUTS) | {
        'scripts/prepare_nfl_ci_interop.py', 'scripts/qualify-installed-ml-provenance.py',
        'ml/nfl/tests/conftest.py', 'scripts/qualify-owned-ml-relocation.py'}
    for name in sorted(selected):
        incoming = source/name
        if incoming.is_symlink() or not incoming.is_file() or incoming.stat().st_size > 2*1024**2:
            raise ValueError('staged_input_topology_or_budget')
        output = staged/name; output.parent.mkdir(parents=True, exist_ok=True); shutil.copy2(incoming,output)
    # Existing producer performs only exact committed fixed-lock downloads/inspection.
    wheels = owner/'artifact'
    run('fixed34-producer',[sys.executable,'-I','-B',str(source/'scripts/prepare-ml-runtime-wheelhouse.py'),
                            '--source',str(staged),'--output',str(wheels),'--production'],360)
    manifest = wheels/'runtime-manifest.json'
    manifest_sha = hashlib.sha256(manifest.read_bytes()).hexdigest()
    provision.verify_inputs(manifest, manifest_sha, staged)
    prefix = A/'python'; python = prefix/'bin/python3.12'
    lock = staged/'ml/runtime/requirements-linux-aarch64-cp312.lock'
    # Existing artifact admission is repeated by the sealer before ready output.
    run('offline-fixed34-install',[str(python),'-I','-B','-m','pip','--isolated','--disable-pip-version-check',
        'install','--no-index','--find-links',str(wheels/'wheelhouse'),'--require-hashes','--only-binary=:all:',
        '--no-deps','--no-compile','--force-reinstall','-r',str(lock)],240)
    run('offline-app-install',[str(python),'-I','-B','-m','pip','--isolated','--disable-pip-version-check',
        'install','--no-index','--no-deps','--no-build-isolation','--no-compile',str(staged/'ml/nfl'),str(staged/'ml/mlb')],120,
        {'PICKSPORTS_ML_RELEASE_ROOT':str(staged)})
    fixture=A/'fixture'
    run('single-existing-synthetic-builder',[str(python),'-I','-B',str(staged/'scripts/prepare_nfl_ci_interop.py'),'--output',str(fixture)],60,
        {'PICKSPORTS_ML_RELEASE_ROOT':str(staged)})
    receipt=A/'runtime-receipt.json'
    run('seal-prefix',[str(python),'-I','-B',str(staged/'scripts/seal-owned-ml-prefix.py'),
        '--prefix',str(prefix),'--source',str(staged),'--archive',str(archive),'--manifest',str(manifest),
        '--manifest-sha256',manifest_sha,'--receipt',str(receipt)],60)
    receipt_sha=hashlib.sha256(receipt.read_bytes()).hexdigest()
    numeric = "import csv,json,sys;from pathlib import Path;import pandas as pd;from picksports_nfl_ml.inference import InferenceBundle;r=Path(sys.argv[1]);b=InferenceBundle.load(r/'run');f=(r/'dataset.csv').open(newline='');row=next(csv.DictReader(f));actual=b.predict(pd.DataFrame([row]))[0];expected=json.loads((r/'expected-output.json').read_text());assert actual==expected;print('retained numeric inference exact')"
    for label, root in [('before',A),('after',B)]:
        if label=='after':
            expected=inventory(A)
            A.rename(B)
            actual = inventory(B)
            if A.exists() or actual!=expected:
                raise ValueError('artifact_changed_or_old_root_survived')
            relocation = {'original_root_absent': True, 'entries': len(expected),
                          'before_sha256': hashlib.sha256(json.dumps(expected, sort_keys=True).encode()).hexdigest(),
                          'after_sha256': hashlib.sha256(json.dumps(actual, sort_keys=True).encode()).hexdigest()}
        python=root/'python/bin/python3.12'; staged=root/'source'
        phase_env={'PICKSPORTS_ML_RELEASE_ROOT':str(staged)}
        run(label+'-elf-loader',['/usr/bin/ldd',str(python)],30,phase_env)
        loader=(logs/(label+'-elf-loader.log')).read_text()
        if 'not found' in loader:
            raise ValueError('unresolved_elf_dependency')
        for coordinate in re.findall(r'(?<![A-Za-z0-9_])(/[^\s(]+)', loader):
            dependency=Path(coordinate).resolve(strict=True)
            if 'libpython' in dependency.name and not dependency.is_relative_to(root/'python'):
                raise ValueError('external_libpython_fallback')
            if not dependency.is_relative_to(root/'python') and not any(dependency.is_relative_to(Path(base)) for base in ['/usr/lib','/lib']):
                raise ValueError('undeclared_external_loader_dependency')
        if label=='after' and str(A) in loader:
            raise ValueError('old_prefix_loader_reference')
        run(label+'-preflight',[str(python),'-I','-B',str(staged/'scripts/check-ml-runtime.py'),
            '--source',str(staged),'--sport','nfl','--sport','mlb','--owned-prefix-receipt',str(root/'runtime-receipt.json'),
            '--owned-prefix-receipt-sha256',receipt_sha],30,phase_env)
        run(label+'-provenance',[str(python),'-I','-B',str(staged/'scripts/qualify-installed-ml-provenance.py'),'--source',str(staged)],60,phase_env)
        for sport in ['nfl','mlb']:
            run(label+'-'+sport+'-cli',[str(python),'-I','-B','-m','picksports_'+sport+'_ml','--help'],30,phase_env)
        run(label+'-retained-numeric',[str(python),'-I','-B','-c',numeric,str(root/'fixture')],60,phase_env)
    result={'status':'OWNED_PREFIX_RELOCATED_SCOPE_PASS_NOT_FLEET_ACCEPTANCE','interpreter':str(B/'python/bin/python3.12'),
            'fixture_root':str(B/'fixture'),'receipt_sha256':receipt_sha,'relocation':relocation,'phases':phases,
            'ordinary_php_interop':'Existing four-case lane step must use returned B paths and still pass its original strict catalog/events gate.'}
    (owner/'result.json').write_text(json.dumps(result,indent=2)+'\n')
    print(json.dumps(result))


if __name__=='__main__':main()
