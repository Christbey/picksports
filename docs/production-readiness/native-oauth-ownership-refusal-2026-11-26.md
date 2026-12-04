# Native OAuth inconsistent-ownership refusal — November 26, 2026

NATIVE-PKCE-02 fixes a newly confirmed edge of the candidate S256 policy. The first S256 receipt's45/235 acceptance remains historical and did not cover malformed ownership at the server boundary. This follow-up passes53tests/284assertions in4.51s, with exact2path Pint passing; current full integration remains pending.

## Confirmed behavior and repair

Passport classifies first-party clients using empty-valued ownership semantics. A public authorization-code row with owner_id=0, or a non-null owner_type paired with null owner_id, therefore appeared first-party but failed our stricter unowned-native predicate. The initial server policy returned false and accidentally selected the owned-client compatibility exemption.

Actual synthetic keyless flows reproduced8semantic failures/28assertions in2.54s: both metadata variants accepted plain and S256 authorization GETs, completed cached plain consent into codes, and exchanged previously issued plain codes into tokens. This is evidence about the local candidate, not a claim that production contains such rows or that an external caller can modify ownership.

The authoritative policy now refuses public authorization-code clients that Passport calls first-party but that do not satisfy strict-null native ownership. Such rows are neither native clients nor an owned-public exemption. The check runs through the existing initial authorization, cached completion and exchange policy calls. No owner relationship is resolved, arbitrary owner_type is never instantiated, and no metadata is guessed, repaired or backfilled.

## Preserved behavior and evidence limits

The full53-case replay includes all8new negative controls, normal native S256, old weak-code refusal, denial, client-credentials/confidential compatibility, browser authentication, Sanctum and native-session tests. The valid owned-public plain positive now completes actual authorization→consent→code exchange rather than stopping at GET. Static strict-ownership/CLI refusals remain intact. The standard Passport/League cryptography, redirect validation, scopes and persistence remain delegated; no vendor mutation or route registration change was needed.

No actual RSA keys, production rows, providers or customer data were used. The test response substitutes signing while standard grant/router/repositories execute with synthetic symmetric encryption. This is not production signing, current-state concurrent ownership mutation, native SQL or fleet acceptance. Private before/after logs and exact hashes are in the companion receipt. No access/refresh revocation, ownership migration or activation action occurred.
