# Console wrapper/window review — November 26, 2026

ODDSWINDOW-01 is fixed locally; current full integration acceptance remains pending. Twenty-five small grade-prediction, grade-prop, odds-sync and prop-sync wrappers were fully read, with four shared command bases and four seasonal-resolution traits. The exact hash/purpose/risk coverage CSV distinguishes current reviewed evidence from inventory-only records. The batch selected25 wrappers without a current reviewed hash; generic inventory presence was not counted as full review.

## Established defect and fix

The odds CLI accepted invalid window values at its dispatch boundary. The shared command forwarded raw values to the action; MLB's automatic-season override cast values before discovery, turning fractional/garbage input into another window. The downstream action fetches provider odds before its nonpositive-to-one normalization, so invalid operator input could reach acquisition or fail through coercion rather than an intentional input refusal.

Both the shared entry and MLB override now validate an explicitly supplied positive integer before seasonal queries, action resolution or dispatch. Omission retains each original default path and valid inputs retain their prior values/algorithm. No arbitrary maximum was introduced. An explicit empty string, zero, negative, fraction or nonnumeric input is rejected; range overflow is rejected by integer validation. This is a CLI guard, not a new action-level resource ceiling.

The unchanged-runtime fake-action before matrix produced8failures/6positive controls,19assertions in1.91s. The assertions establish that invalid values were not refused at the command boundary; mocks deliberately do not certify the provider's real behavior for every malformed value. New guards pass14cases, including zero action calls and no MLB game discovery query for invalid inputs. Combined with existing MLB mixed-season and CFB coverage tests,19tests/58assertions pass2.03s. Omitted7, explicit1/14, zero-result success and existing CFB coverage failure semantics remain green. Exact3path Pint passes. No actual provider, training, calibration, production or acquired data was used.

## Review scope and remaining boundaries

Wrapper sport/action/label constants match their declared families. Grading/prop zero-result reporting remains a successful no-additional-work outcome; the shared prop path still reports skipped evidence separately. This review does not certify the underlying grading/statistics/provider implementations, the calendar-year season default for every season boundary, named-connection ownership of all consumers, operator workload capacity or malformed argument behavior outside the repaired odds window. No calibration or historical data was changed. API acquisition remains separately authorized work, not a byproduct of review.
