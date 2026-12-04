# Private CFB artifact source-clock repair — November 27, 2026

Four synthetic before controls demonstrated that missing, unqualified, relative and invalid-calendar `max_source_available_at` values were admitted as source evidence by permissive timestamp parsing. They failed with the original private merged implementation (four failures/four assertions).

The private candidate now uses the existing strict explicit-offset instant parser. Unknown or malformed availability is refused for both recorded-time and research loads. Research permission still only relaxes the recorded-time evidence-mode policy; it does not manufacture source availability. Valid UTC and offset/fractional instants remain accepted and payload timestamps retain their original representation. Existing integrity, retrospective and future-evidence checks remain covered.

The new controls plus existing scoring workflow pass **11 tests / 50 assertions** at a 128 MiB PHP limit in 2.45 seconds of reported test time. Relevant application/test/config/route/bootstrap hashes were unchanged during the run. Pint passed the two changed files. The [receipt](private-cfb-artifact-clock-2026-11-27.json) binds the exact private bytes and retained failing attempt. Independent backend source review found no new defect in this narrow delta; it did not rerun the cohort.

This repair exists only in the private resolution tree. No production settings, artifacts, approvals or stored forecasts changed. CFB full-object reads and dense JSON allocation limits remain a separate open finding; this clock repair does not close it.
