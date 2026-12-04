# Dependency advisory audit — November 25, 2026

Status: **not completed; advisory exposure remains unknown**. This is an access failure, not evidence of zero vulnerabilities. No dependency updates, installs, application boots, or provider calls were performed.

The current locks contain 120 Composer runtime and 51 development packages, plus 508 npm package entries (183 runtime entries and 325 development-only entries). npm entry counts include nested/optional platform packages and are not distinct package-name counts. Classification comes from the locks, not a reachability analysis. Exact lock hashes and redacted attempt metadata are in [the evidence JSON](dependency-audit-2026-11-25.json).

## Attempts and blocker

Attempted locked Composer audits for all packages and `--no-dev`, with plugins/scripts/cache disabled; both exited 100 without advisory JSON. Attempted npm `audit --package-lock-only --ignore-scripts --workspaces --include-workspace-root` for all packages and `--omit=dev`; both failed without advisory metadata. Sandbox networking prevented a completed advisory request.

The subsequent network escalation was automatically rejected: “The audit sends the repository’s dependency/package metadata to public Composer/npm advisory services, an external destination the user did not specifically authorize for that payload; use local advisory caches or obtain explicit approval for this egress.” The escalation did not execute. No indirect advisory lookup was used to bypass that rejection. Local cache directories exist, but no verified current advisory snapshot was available for a defensible offline result. Failed raw response files were removed; only allowlisted metadata remains.

## Remaining acceptance gate

Obtain explicit approval to transmit dependency names and versions to the public Composer/npm advisory services, then rerun these lock-only audits with scripts/plugins disabled. Record advisory IDs, affected packages, runtime versus development classification, fixed versions, official advisory sources, and reachability review for each high/critical finding. Retain the lock hashes so later changes cannot inherit this result. Until that succeeds, neither runtime nor development dependencies have a current verified advisory clearance.
