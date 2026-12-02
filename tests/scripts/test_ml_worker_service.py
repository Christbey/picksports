import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch
from uuid import uuid4

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts"))
import ml_worker_service as service
from ml_worker import Worker, WorkerError, private_lock


class WorkerServiceTests(unittest.TestCase):
    def client(self, root):
        client = Worker("https://example.com", "a" * 96, ROOT, root)
        client.json_request = unittest.mock.Mock(return_value={"data": []})
        client.run = unittest.mock.Mock(return_value={"artifact_id": str(uuid4())})
        return client

    def test_idle_poll_reports_health_without_claiming_or_training(self):
        with tempfile.TemporaryDirectory() as directory:
            client = self.client(Path(directory))
            with patch("ml_worker.Reporter.send") as heartbeat:
                self.assertEqual(service.poll(client), {"status": "idle"})
                heartbeat.assert_called_once()
            client.run.assert_not_called()

    def test_pending_cycle_is_saved_before_work_and_removed_only_after_receipt(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            client, cycle = self.client(root), str(uuid4())
            client.json_request.return_value = {"data": [{"cycle_id": cycle}]}
            def run(value):
                self.assertEqual(value, cycle)
                self.assertEqual(service.read_pending(root / "pending-cycle.json"), cycle)
                return {"artifact_id": "registered"}
            client.run.side_effect = run
            self.assertEqual(service.poll(client)["artifact_id"], "registered")
            self.assertFalse((root / "pending-cycle.json").exists())

    def test_ambiguous_completion_retries_same_cycle_before_discovering_new_work(self):
        with tempfile.TemporaryDirectory() as directory:
            root, cycle = Path(directory), str(uuid4())
            client = self.client(root)
            client.json_request.return_value = {"data": [{"cycle_id": cycle}]}
            client.run.side_effect = [WorkerError("reply lost", 503), {"artifact_id": "durable"}]
            with self.assertRaises(WorkerError):
                service.poll(client)
            self.assertEqual(service.read_pending(root / "pending-cycle.json"), cycle)
            self.assertEqual(service.poll(client)["artifact_id"], "durable")
            self.assertEqual(client.run.call_args_list, [unittest.mock.call(cycle)] * 2)
            client.json_request.assert_called_once()

    def test_exhausted_cycle_is_retained_as_operator_evidence_and_does_not_block_later_work(self):
        with tempfile.TemporaryDirectory() as directory:
            root, cycle = Path(directory), str(uuid4())
            client = self.client(root)
            service.write_private(root / "pending-cycle.json", {"cycle_id": cycle})
            client.run.side_effect = WorkerError("refused", 409)
            with self.assertRaises(WorkerError):
                service.poll(client)
            self.assertFalse((root / "pending-cycle.json").exists())
            self.assertEqual(json.loads((root / ("recovery-" + cycle + ".json")).read_text())["cycle_id"], cycle)
            client.run.reset_mock(side_effect=True)
            with patch("ml_worker.Reporter.send"):
                self.assertEqual(service.poll(client), {"status": "idle"})
            client.run.assert_not_called()

    def test_recoverable_conflict_and_expired_credential_do_not_discard_pending_cycle(self):
        for status in (401, 403, 409, 429, 503):
            with self.subTest(status=status), tempfile.TemporaryDirectory() as directory:
                root, cycle = Path(directory), str(uuid4())
                client = self.client(root)
                service.write_private(root / "pending-cycle.json", {"cycle_id": cycle})
                client.json_request.return_value = {"data": [{"cycle_id": cycle}]}
                client.run.side_effect = WorkerError("refused", status)
                with self.assertRaises(WorkerError):
                    service.poll(client)
                self.assertEqual(service.read_pending(root / "pending-cycle.json"), cycle)

    def test_overlapping_service_poll_does_not_discover_or_claim_work(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            client = self.client(root)
            with private_lock(root / ".poll.lock"), self.assertRaises(WorkerError):
                service.poll(client)
            client.json_request.assert_not_called()
            client.run.assert_not_called()

    def test_worker_itself_prevents_parallel_training_even_outside_supervisor(self):
        with tempfile.TemporaryDirectory() as directory:
            client = self.client(Path(directory))
            with private_lock(client.workdir / ".worker.lock"), self.assertRaises(WorkerError):
                Worker.run(client)
            client.json_request.assert_not_called()

    def test_old_interrupted_state_temp_file_does_not_block_a_new_atomic_write(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "pending-cycle.json.old.new").write_text("interrupted")
            cycle = str(uuid4())
            service.write_private(root / "pending-cycle.json", {"cycle_id": cycle})
            self.assertEqual(service.read_pending(root / "pending-cycle.json"), cycle)
            self.assertEqual((root / "pending-cycle.json").stat().st_mode & 0o777, 0o600)

    def test_locks_refuse_symlink_redirection(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / "real").write_text("unchanged")
            (root / "link").symlink_to(root / "real")
            with self.assertRaises(OSError), private_lock(root / "link"):
                pass
            self.assertEqual((root / "real").read_text(), "unchanged")

    def test_shutdown_kills_only_its_still_running_training_process_group(self):
        with tempfile.TemporaryDirectory() as directory:
            client = self.client(Path(directory))
            process = subprocess.Popen([sys.executable, "-c", "import time; time.sleep(120)"], start_new_session=True)
            client.training_process = process
            try:
                with self.assertRaises(WorkerError):
                    client.cancel()
                self.assertLess(process.wait(timeout=3), 0)
                with patch("os.killpg") as kill:
                    with self.assertRaises(WorkerError):
                        client.cancel()
                    kill.assert_not_called()
            finally:
                if process.poll() is None:
                    process.kill()
                    process.wait()


if __name__ == "__main__":
    unittest.main()
