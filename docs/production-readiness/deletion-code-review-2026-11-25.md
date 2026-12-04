# Deleted PHP source disposition — November 25, 2026

The assignment names **four**, not five, PHP paths: one action and three services. All four are unstaged working-tree deletions. Their index bytes equal HEAD exactly. I read each complete preimage and searched current app/routes/tests/documentation references, plus HEAD app/routes/tests references. Both HEAD and current application searches found no consumers of these four class names; HEAD matches were their declarations only. This establishes absence of direct in-repository consumers, not signed deletion intent, absence of dynamically constructed names, or compatibility of external callers.

No files were restored, no runtime changed, and no tests/processes/network requests were started during this review. The exact SHA256/git-blob receipts are in [deletion-code-review-coverage.csv](deletion-code-review-coverage.csv). Their `reviewed` status refers to deleted HEAD/index preimages and disposition only, not a current file or approval to delete it.

| Deleted path | Preimage behavior and current disposition |
| --- | --- |
| `app/Actions/CBB/TunePossessionCoefficient.php` | Offline coefficient grid search against supplied KenPom values, calculating team efficiencies from box scores. No direct caller in HEAD or current source. No equivalent tuning successor found. `app/Actions/CBB/CalculatePossessionMetrics.php` is a current play-possession metric calculation, not a replacement grid search. `config/cbb.php:149` retains the configured possession coefficient. Removing unused tuning does not remove that setting or establish calibration completion. If external/manual workflows invoke this class, that feature has been removed; user intent remains unverified. |
| `app/Services/NotificationTemplatePreviewService.php` | Constructed an in-memory alert template, selected a legacy game/prediction example or synthetic sample, rendered Markdown/Blade email and replaced branding. No direct caller in HEAD/current app/routes/tests; no equivalent preview successor located. `NotificationTemplateDefaultService` and `NotificationTemplate` still support template selection/rendering, but are not preview replacements. The old preview executed Blade from template bodies, so blindly restoring it would also restore that security-sensitive behavior. Removal of preview capability needs explicit product disposition; this source audit does not certify template rendering security. |
| `app/Services/TeamLogoStorage.php` | Empty compatibility subclass of `SportsAssetStorage`; no extra behavior. Concrete current successor for its behavior is `app/Services/SportsAssetStorage.php`, already used by sync commands, ESPN sync actions and URL concerns. `SyncTeamLogosCommand` and `ResolvesTeamLogoUrls` explicitly inject/resolve the successor. Existing test sources `tests/Feature/TeamLogos/SyncTeamLogosCommandTest.php` and `SyncSportsAssetsCommandTest.php` cover that supported surface, but were not run for this disposition review. Removing this alias can still break external/dynamic consumers; no evidence of such consumers or signed deletion intent was available. |
| `app/Services/TeamMetrics/TeamRecordService.php` | Attached derived wins/losses to arbitrary metric collections, including season/type aliases. No direct caller even in HEAD. Current `SportTeamMetricQuery::preparedRecords` supplies a narrower MLB missing-record fallback and is actually called by `SportTeamMetricController`; it is not an equivalent generic seven-sport replacement. Other sports expose their stored metric records. The deleted implementation treated ties as losses and accepted final rows without complete-score guards, so restoration is not automatically a correctness improvement. A requirement to retain this unused generic API remains unverified. |

No accidental direct-reference class-resolution break was found for these four deletions. Two removed utilities have no equivalent successor (tuning and notification preview), one is a redundant alias, and one is an unreferenced generic derivation helper with a narrower current MLB path. Do not convert this into a blanket statement that all deletions are intentional or that the application feature scope is complete. A release owner must accept the removed public/manual compatibility surfaces or supply evidence that they were never supported; this work leaves that decision visible.

## Current related source fingerprints

These are targeted successor/capability evidence, not claims of complete semantic review of every related file:

| Current path | SHA256 |
| --- | --- |
| `app/Services/SportsAssetStorage.php` | `67c2908bb39b07faf41666aec0f914ccef6505f3e3863d43a7dc3d66cc4f9bf8` |
| `app/Console/Commands/SyncTeamLogosCommand.php` | `2949f4f0cc8b32fba311f71b7a1be20bb4acf96f77e9f196b359abc561fa3976` |
| `app/Models/Concerns/ResolvesTeamLogoUrls.php` | `cf56c302c1fa5935dbb35d03b8e99513d99a3a7ed61fd2c23fa0d8e972d615ba` |
| `app/Services/Api/V2/SportTeamMetricQuery.php` | `0bc256fedd6a02338d5cc3f12de50e360e138cd17167a6d9c7f395a91704713c` |
| `app/Http/Controllers/Api/V2/SportTeamMetricController.php` | `2990335a34ff64c02105a9ce454d6a237d47cf4c0e68b885333035f2d4293fd1` |
| `app/Services/NotificationTemplateDefaultService.php` | `d10897d6b89c558c9bbe019ad741efea7113345c777d2fe56e84b95ba5d7ba59` |
| `app/Models/NotificationTemplate.php` | `24b7adbcc26528d47ee2aac3f7155959c1d63669a04fca0fa557855296acb591` |
| `app/Actions/CBB/CalculatePossessionMetrics.php` | `5a4d8cd76d52c031850a40dec65c55449ee2cadc54056c41038b65be1ff3882e` |
| `config/cbb.php` | `228c0f38910b637671227b5a953cd53761f43a636ed8aeb92c024122c74c8851` |
