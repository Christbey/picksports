# Supplementary 2020 CFB observations

The keys in reviewed-epa-2020.json are exact down, distance and field position buckets. Each nested key is a 2020 ESPN event ID. Its array contains the regulation scoring observations from the CFB baseline trainer in play order. Keep repeated observations within a game. The original retained archive omitted these five buckets because each had fewer than 20 samples.

The Southern Miss–UTSA game (401207185) passed the validator and trainer after restoring Kevin Perkins' missing rushing credit of 4 attempts for 13 yards from the [official game book](https://southernmiss.com/sports/football/stats/2020/utsa/boxscore/8637). The first-and-five snap at the UTSA 47 supplied the twentieth observation for 1|4-6|41-50. Its 2020 sum is 68 points across 20 observations.

Only transitions carrying reviewedStart can use the supplement. Check the regular map and existing pool first. Replace the 2020 bucket when needed, exclude the target and all later seasons, and require at least 20 samples. Changes to the accepted play revision, normalized identity or scoring conditions require a new review. Never use the outcome of a target game to price its states.

## Extended history

For reviewed transitions still missing an exact price, reviewed-epa-history.json supplies per-event regulation samples for eight buckets. The new 2018 and 2019 samples came from 722 and 720 validated FBS matchups respectively. Each game passed the play and box score validators and scoring ledger before the historical trainer ran. The file also includes previously unreported 2020 buckets from the validated training cohort. Only contributing events are listed.

Preserve the existing map and qualified historical estimates first. Replace overlapping season buckets rather than adding repeated observations. The target season and later years are always excluded. A terminal touchdown has zero remaining expected points and takes its points from that play's verified ledger delta. The 53 kicks without reliable starting states are excluded.

## 2016 and 2017 extensions

For the two remaining first-down buckets with four to six yards to go, reviewed-epa-2016-17.json retains observations by season, bucket and event from 723 validated 2017 and 687 validated 2016 FBS games. Add 2017 first, then 2016 only if still below 20 samples. For 2021 this gives 24 observations at 81–90 yards and 23 at 91–100. Established prices take precedence.

The 53 previously deferred kickoffs now use their recorded starting buckets. The accepted end position and receiving possession determine the signed value after the kick. Never replace their starting states with a generic first-and-ten price.
