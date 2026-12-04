# Publication snapshot fixture priming

This dated record describes clean worker-only qualification performed before adoption. The separate bound adoption receipt and repair index control actual adoption state.

The actual before trace showed a coordination conflict: the writer held its gate transaction while the older reader entered the same admission path before the parent could observe snapshot-ready and release the writer. The fixture reader now establishes its ordinary nonlocking consistent snapshot and signals readiness before invoking the unchanged publisher. The original parent test and its final durable-state assertions are unchanged. No application gate, timeout, policy, provider or production behavior is weakened.

The clean worker passed focused Pint and syntax checks and retained both original declared test identities. The separate diagnostic-after run passed two tests / 16 assertions, but used diagnostic bytes and is not evidence for this clean worker hash. A separate fresh clean native run passed two tests / 16 assertions with strict zero failures, errors or skips. Exact worker source, original test, full donor/child maps and stopped-fixture cleanup were independently verified. Adoption and later full hosted release acceptance remain separate. All earlier barrier failures and timeout epochs remain preserved.
