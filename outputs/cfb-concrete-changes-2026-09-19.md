# Concrete CFB decision changes — September 19, 2026

Deployed commit `7dbcf8d699dc9a552914d54a884eba558a35b6b9`; decision policy `cfb-spread-decisions-2`. Score calculator remains 1.5.1.

- Directional picks no longer disappear solely because the edge is below three points or calibration is unavailable.
- Fresh paired bookmaker quotes retain line and price independently of wagering thresholds.
- The card shows the pick, actual price and provisional status, with specific component-level reasons under “Why this status.”
- Explicit injury conflicts retain a blocked selection; missing essential model inputs remain unavailable; exact ties have no forced side.
- New provisional decisions are automatically recorded by the existing forecast workflow, with policy version and immutable entry price. Historical records remain unchanged; no actual wagers placed.

Validation: 263 backend tests / 1,290 assertions; targeted ESLint; Vite production build; formatting and diff checks. Regression cases include Auburn +2.5, away-underdog signs, exact ties, injury conflicts, missing inputs, API output and provisional decision recording.

Live verification at 2:08 p.m. Central: 38 provisional picks, 14 unavailable because of essential input gaps, one blocked and one without a market signal. Zero false missing-price reports. Across 54 comparable forecasts, no stored margins or totals changed. Auburn's original prediction 7424 now displays **AUB +2.5 — provisional lean, edge +2.5 points**, preserving the actual -115 quote and identifying both teams' unverified head-coach continuity rather than generic sample holds.

Deployment: `depl-a2c91238-7222-4d45-8f0a-2032911e2946`.

Final refresh at 2026-09-19T14:11:14-05:00: 54 forecasts succeeded, zero failed. Live statuses: {"provisional": 38, "unavailable": 14, "blocked": 1, "no_market_signal": 1}. Automatically recorded new-policy decisions: {"provisional_candidate": {"count": 38, "bets": 0, "priced": 38}, "held_candidate": {"count": 15, "bets": 0, "priced": 15}}. False missing-price reports: 0.

Final audit: `cfb-concrete-final-audit-2026-09-19.json`; command `comm-a2c913fb-d580-4138-ac02-aadfdcf59ffd`.
