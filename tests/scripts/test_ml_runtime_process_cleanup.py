"""Stdlib process-group controls: no package install, model, network or application boot."""
import ast
import io
import os
from pathlib import Path
import selectors
import signal
import subprocess
import sys
import tempfile
import time
import types
import unittest

ROOT = Path(__file__).resolve().parents[2]


def load_boundary():
    source = ROOT / 'scripts/provision-ml-runtime.py'
    node = next(n for n in ast.parse(source.read_text()).body if isinstance(n, ast.FunctionDef) and n.name == 'run_bounded')
    scope = {'Path': Path, 'selectors': selectors, 'subprocess': subprocess, 'os': os,
             'signal': signal, 'sys': sys, 'time': time}
    exec(compile(ast.Module(body=[node], type_ignores=[]), str(source), 'exec'), scope)
    return scope


def group_alive(pgid):
    try:
        os.killpg(pgid, 0)
        return True
    except ProcessLookupError:
        return False
    # PermissionError intentionally propagates: unknown is not absent.


def guardian(leader):
    for sig in [signal.SIGTERM, signal.SIGKILL]:
        leader.poll()
        if not group_alive(leader.pid):
            leader.wait(timeout=0.5)
            return
        try:
            os.killpg(leader.pid, sig)
        except ProcessLookupError:
            pass
        until = time.monotonic() + 1.5
        while time.monotonic() < until:
            leader.poll()
            if not group_alive(leader.pid):
                leader.wait(timeout=0.5)
                return
            time.sleep(0.025)
    raise RuntimeError('Test-owned process group absence was not proven')


class ProvisioningProcessCleanupTest(unittest.TestCase):
    def exercise(self, command):
        self.assertGreaterEqual(sys.version_info[:2], (3, 11), 'The supported exception APIs require Python >=3.11')
        scope = load_boundary()
        launched, sent = [], []
        def capture(*args, **kwargs):
            self.assertIs(kwargs.get('start_new_session'), True)
            child = subprocess.Popen(*args, **kwargs)
            launched.append(child)
            return child
        def source_kill(pgid, sig):
            self.assertIn(pgid, [child.pid for child in launched])
            if sig:
                sent.append(int(sig))
            return os.killpg(pgid, sig)
        scope['subprocess'] = types.SimpleNamespace(Popen=capture, TimeoutExpired=subprocess.TimeoutExpired,
                                                  DEVNULL=subprocess.DEVNULL, PIPE=subprocess.PIPE, STDOUT=subprocess.STDOUT)
        scope['os'] = types.SimpleNamespace(read=os.read, killpg=source_kill)
        caught = None
        try:
            with tempfile.TemporaryDirectory(prefix='picksports-process-cleanup-') as directory:
                try:
                    scope['run_bounded'](command, {'PATH': '/usr/bin:/bin', 'LANG': 'C'},
                                         Path(directory) / 'combined.log', timeout=0.3, maximum=4096)
                except RuntimeError as error:
                    caught = str(error)
                self.assertEqual(len(launched), 1)
                leader = launched[0]
                observed_alive = group_alive(leader.pid)
        finally:
            for child in launched:
                guardian(child)
                self.assertFalse(group_alive(child.pid))
        return caught, observed_alive, sent

    def test_normal_leader_is_reaped(self):
        caught, alive, sent = self.exercise(['/bin/sh', '-c', 'printf "synthetic-positive\n"'])
        self.assertIsNone(caught)
        self.assertFalse(alive)

    def test_deadline_reaps_descendants_after_leader_exit(self):
        caught, alive, sent = self.exercise(['/bin/sh', '-c', '/bin/sleep 8 & exit 0'])
        self.assertEqual(caught, 'Provisioning child exceeded its deadline')
        self.assertFalse(alive)

    def test_successful_eof_reaps_redirected_descendants(self):
        caught, alive, sent = self.exercise(['/bin/sh', '-c', '/bin/sleep 8 >/dev/null 2>&1 & exit 0'])
        self.assertIsNone(caught)
        self.assertFalse(alive)

    def test_term_ignored_descendant_requires_real_kill(self):
        caught, alive, sent = self.exercise(['/bin/sh', '-c', '(trap "" TERM; /bin/sleep 8) & exit 0'])
        self.assertEqual(caught, 'Provisioning child exceeded its deadline')
        self.assertFalse(alive)
        self.assertIn(int(signal.SIGTERM), sent)
        self.assertIn(int(signal.SIGKILL), sent)

    def test_permission_error_is_not_absence(self):
        # Inert failure-path control: no real process or signal for this one case.
        scope = load_boundary()
        stream = io.BytesIO()
        child = types.SimpleNamespace(pid=1, stdout=stream, poll=lambda: 0, wait=lambda **kwargs: 0)
        selector = types.SimpleNamespace(register=lambda *args: None, get_map=lambda: {}, close=lambda: None)
        scope['selectors'] = types.SimpleNamespace(DefaultSelector=lambda: selector, EVENT_READ=selectors.EVENT_READ)
        scope['subprocess'] = types.SimpleNamespace(Popen=lambda *args, **kwargs: child,
                                                  DEVNULL=subprocess.DEVNULL, PIPE=subprocess.PIPE, STDOUT=subprocess.STDOUT)
        def denied(pgid, sig):
            raise PermissionError('synthetic denied probe; no signal sent')
        scope['os'] = types.SimpleNamespace(killpg=denied)
        with tempfile.TemporaryDirectory(prefix='picksports-process-permission-') as directory:
            with self.assertRaisesRegex(RuntimeError, 'cleanup was not proven') as caught:
                scope['run_bounded']([], {}, Path(directory) / 'combined.log', timeout=0.3, maximum=4096)
        self.assertIsInstance(caught.exception.__cause__, PermissionError)
        self.assertTrue(stream.closed)


if __name__ == '__main__':
    unittest.main()
