# CFB publication hash repair — September 19, 2026

Two production drafts (games 225 and 229) calculated successfully but failed the publication integrity check. Replaying their frozen production snapshots and release configurations reproduced both original calculation hashes exactly. There was no calculator nondeterminism.

Both outputs contained `home_margin = -0.0`, encoded by PHP as JSON `-0`. Decoding persisted JSON converts that value to numeric `0`. The canonical payload hasher previously distinguished these numerically identical representations. Each complete replayed payload equals its stored payload after a JSON roundtrip.

The repair normalizes floating signed zero recursively before canonical hashing. It does not round nonzero numbers or weaken the publication integrity comparison. Existing immutable predictions, drafts, and calculation hashes are preserved. New CFB release 1.4.1 creates a new calculation lineage for regeneration.

Verification: a full generate-and-publish regression test now passes with signed zero in nested metadata and spread output. A separate hash test verifies that a nonzero change remains distinguishable. Existing draft-tampering and immutable-publication tests remain intact. Both exported production outputs now hash identically to their stored market/metadata payloads.
