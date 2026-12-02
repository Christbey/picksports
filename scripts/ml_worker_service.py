#!/usr/bin/env python3
"""One supervised poll. launchd owns cadence; pending cycles survive ambiguous HTTP replies."""
from __future__ import annotations

import argparse
import json
import os
from pathlib import Path
import signal
import sys
from uuid import UUID, uuid4

from ml_worker import Worker, WorkerError, private_directory, private_lock, private_token


def read_pending(path: Path):
    if not path.exists():
        return None
    if path.is_symlink() or path.stat().st_size > 1024:
        raise WorkerError("Invalid pending-cycle state")
    info = path.stat()
    if info.st_uid != os.getuid() or info.st_mode & 0o077:
        raise WorkerError("Pending-cycle state must be private")
    value = json.loads(path.read_text())
    return str(UUID(value["cycle_id"]))


def write_private(path: Path, value):
    temporary = path.with_name(path.name + "." + str(uuid4()) + ".new")
    descriptor = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(descriptor, "w") as output:
            json.dump(value, output, sort_keys=True)
            output.flush()
            os.fsync(output.fileno())
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def poll(client: Worker):
    pending_path = client.workdir / "pending-cycle.json"
    with private_lock(client.workdir / ".poll.lock"):
        cycle = read_pending(pending_path)
        if cycle is None:
            tasks = client.json_request("GET", "/cycles")["data"]
            if not tasks:
                # Idle machines still report reachability when monitoring is enabled.
                from ml_worker import Reporter
                Reporter(client).send()
                return {"status": "idle"}
            cycle = str(UUID(tasks[0]["cycle_id"]))
            write_private(pending_path, {"cycle_id": cycle})
        try:
            receipt = client.run(cycle)
        except WorkerError as error:
            if error.http_status in (404, 409):
                offered = client.json_request("GET", "/cycles")["data"]
                if cycle not in [item["cycle_id"] for item in offered]:
                    # A final claim was attempted before retiring this local pointer. No force/replay.
                    recovery = client.workdir / ("recovery-" + cycle + ".json")
                    write_private(recovery, {"cycle_id": cycle, "status": "operator_review_required"})
                    pending_path.unlink()
            raise
        pending_path.unlink()
        return {"status": "completed", "cycle_id": cycle, "artifact_id": receipt.get("artifact_id")}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--url", required=True)
    parser.add_argument("--token-file", required=True, type=Path)
    parser.add_argument("--repo", required=True, type=Path)
    parser.add_argument("--workdir", required=True, type=Path)
    args = parser.parse_args()
    previous = {}
    try:
        private_directory(args.workdir)
        client = Worker(args.url, private_token(args.token_file), args.repo, args.workdir)
        previous = {signum: signal.getsignal(signum) for signum in (signal.SIGTERM, signal.SIGINT)}
        for signum in previous:
            signal.signal(signum, lambda *_: client.cancel())
        print(json.dumps(poll(client), sort_keys=True))
        return 0
    except (WorkerError, OSError, ValueError, KeyError, TypeError):
        print("Worker poll failed; private state retained for bounded recovery.", file=sys.stderr)
        return 1
    finally:
        for signum, handler in previous.items():
            signal.signal(signum, handler)



if __name__ == "__main__":
    raise SystemExit(main())
