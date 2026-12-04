# Native push and token lifecycle review

Two regressions reproduced before remediation: a stale session object registered push delivery after its family was revoked, and registering a known provider token silently reassigned another account's registration. Current session/registration/owner locking reads now enforce revocation and account ownership. Same-account session moves remain supported. The implementation avoids `updateOrCreate`'s unique-race fallback; conflicting inserts fail after rollback rather than becoming ownership transfers. Relation-based revokes retain the selected session connection.

A further connection regression proved issuance accepted a differently connected user until attempting token writes outside the default transaction. Token lifecycle operations now reject mismatched participating connections before mutations. Issuance/refresh responses explicitly prevent token caching.

Focused SQLite verification after the connection guard passed **13 tests / 97 assertions**. Earlier actual MySQL verification passed **14 / 103**, including two independent-connection REPEATABLE READ tests: post-snapshot session revocation and post-snapshot registration owner changes are both observed and refused. That MySQL checkpoint preceded the final connection guard; the expanded MySQL profile includes these tests for integrated verification. Formatting passed on exact owned paths; no provider or production operations occurred.

See [operational boundaries](../operations/native-device-sessions.md) and [independent review](native-push-independent-review-2026-11-25.md). Cross-session lock cycles, concurrent unique-insert scheduling, cross-account device switching, actual provider delivery and complete multi-connection authentication support are not certified by these scoped checks.

## Related login token response review

Password and passkey login token responses now also carry private/no-store headers. Both desired cache-header assertions failed before the change; their two complete test files then passed 7 tests / 50 assertions, with exact-path Pint passing. Their legacy wildcard/no-expiry policy is unchanged and explicitly distinguished from expiring native sessions in the API reference. A migration/rotation policy remains open; this is a source-verified default, not proof of production token settings or a claimed new privilege bypass.
