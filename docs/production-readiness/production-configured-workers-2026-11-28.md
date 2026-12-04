# Configured production workers — November 28, 2026

Read-only Cloud control-plane queries completed at 09:28:18 UTC. Environment and deployment identity matched before and after; deployment remains `depl-a3520bf3-045b-49e3-8fac-8bc491150648`. No code, schema, configuration or process was changed.

The App instance has one configured replica, scheduler enabled and no listed background process. Bulk sync has one configured replica, scheduler disabled and two configured single-process workers: sync queue (1,800-second timeout, 3 tries, 30-second backoff, 768 MiB, recycle after 100 jobs or 3,600 seconds); default queue (120-second timeout, 3 tries, 15-second backoff, 384 MiB, recycle after 500 jobs or 3,600 seconds). Both specify a 1-second sleep. Raw commands and credentials are withheld; recognized fields and command hashes are in the [sanitized receipt](production-configured-workers-2026-11-28.json).

No dedicated nba-sources worker appears in these two configured process lists. Its activation must remain gated until the matching consumer is provisioned and verified. Configuration metadata does not establish OS process liveness, running release, scheduler completion, queue authentication/TLS, delivery or dead-letter recovery. These remain separate release gates.
