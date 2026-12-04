# Redis and MySQL contract integration

The portable `scripts/test-redis-pruning.py` runner reuses the reviewed private-fixture protocol instead of requiring an operator to select a Redis target. It runs the existing command mocks and actual Lua contracts with an owned socket-only child, verifies PID/run ID/TCP identity, shuts down that child and removes its private directory. A timeout or failed test also enters cleanup; it never kills a discovered unrelated PID or connects to application Redis configuration.

Local verification on Redis 7.4.7 passed **9 mocked tests / 54 assertions** and **9 native Redis tests / 37 assertions**, exit zero. The runner reported identity verified, TCP disabled, server stopped and owned directory removed. Python AST, MySQL PHPUnit XML and workflow YAML parsed successfully. This is local evidence, not hosted CI execution or a live Redis certificate.

The dedicated `redis-pruning` workflow job installs fixture binaries and the PHP Redis extension, uses a testing SQLite target for command contracts, and invokes the same portable runner. The MySQL profile now includes export-publication, matchup publication, MLB observation, WNBA replay and basketball producer feature contracts, alongside automatic discovery of the guarded actual-MySQL directory. Later Elo/billing contracts need addition when their source and target profiles are complete. Existing default SQLite integration remains independently discovered.

Source hashes are retained in the adjacent coverage ledger; later changes invalidate that review. No dependency advisory request, production server change, provider call or deployment was made by this integration.
