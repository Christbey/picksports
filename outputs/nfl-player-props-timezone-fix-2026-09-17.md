# NFL player-prop kickoff display fix

- Production commit: `2ff06432cfbd3cdf4d6a91814b732b2dfc7d9e27`.
- Successful deployment: `depl-a2c566ab-036e-4f2f-b4f0-c9bf0595dc14`.
- Verified September 17, 2026 at 6:21 PM America/Chicago.

## Cause and changes

`NFL/PlayerProps.vue` delegates to `SportPlayerPropsShell.vue`. The shell displayed a server-generated matchup label built by parsing the raw UTC clock as local time. NFL filters also used the UTC calendar date.

The board now combines the stored UTC date/time before converting to `sports.business_timezone`. Matchup options and card payloads share explicit UTC `starts_at`, local dates, and CDT/CST labels. The shell renders the supplied kickoff label without browser-dependent reparsing. Local-date filtering applies consistently to recommendation reads, diagnostics, markets, and matchup options. Default slate selection uses the business timezone.

## Verification

- Before deployment, production command `comm-a2c5666c-4800-4737-96e3-30518abfafc5` confirmed DET–BUF under Friday September 18 at 12:15 AM and Sunday early games at 5:00 PM.
- After deployment, command `comm-a2c5678a-941b-4f42-a46c-cc84314a0783` exited 0 and verified DET–BUF under Thursday September 17 at **7:15 PM CDT**, absent from the Friday filter.
- Sunday's 14 matchup options correctly showed noon, 3:05 PM, 3:25 PM, and 7:20 PM CDT.
- The deployed board controller payload confirmed the corrected Thursday date and matchup label. It returned zero recommendation cards at verification time, so live card rendering was not visually verified; the card serialization path is covered by the endpoint regression test.
- **401 tests passed, 2,605 assertions.** These include midnight rollover, date-filter boundaries, recommendation-card timestamps, winter CST, spring DST transition, and missing kickoff handling.
- TypeScript, targeted ESLint/Prettier, PHP formatting, production frontend build, and diff checks passed.

No prediction values or source game times were changed. Unrelated CFB working-tree edits were not included in the deployment.
