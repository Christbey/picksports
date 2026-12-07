<?php

// Evidence proposals only. This release has no production application capability.
return [
    'cases' => [
        '401858315' => ['game_id' => 856, 'case' => 'cfb856', 'primary' => ['url' => 'https://dxbhsrqyrr690.cloudfront.net/sidearm.nextgen.sites/calberk.sidearmsports.com/stats/football/2026/pdf/20261201020247-48048.pdf', 'bytes' => 667209],
            'packet_sha256' => '88dd9b37a44efa8764ce5314af837ce2d8c4814667c2452ccfca8ed89acaf6c8',
            'official_sha256' => '41c05dd03306bf601265b88872d854fa817f2bf63c6082ef85ad06d263d9c54e',
            'operations' => [[543, 'receptions', 1, null, 'retire'], [543, 'receiving_yards', 1, null, 'retire'], [543, 'receiving_touchdowns', 0, null, 'retire'], [528, 'receptions', 5, 6, 'replace'], [528, 'receiving_yards', 51, 52, 'replace']],
            'historical_sources' => ['ebcbbf276553a269ade07c6f4aa27a234a16a62cb71128317cf599968bd17abb' => ['validator_version' => '2', 'history_kinds' => ['observed_assessment', 'imported_unknown_baseline'], 'bytes' => 527866]],
            'fields' => [528 => ['receptions', 'receiving_yards'], 543 => ['receptions', 'receiving_yards', 'receiving_touchdowns']]],
        '401874049' => ['game_id' => 7045, 'case' => 'cfb7045', 'primary' => ['url' => 'https://storage.googleapis.com/golobos-prod/2026/12/05/SwFv95LCwuPt50wwQbzovjOrQegDg12pd8c5Ls8E.pdf', 'bytes' => 729744],
            'packet_sha256' => 'a3dcec21d0e253dd0aecb2abe48bfd141855ab5b6180de94c366c4294f7603f3',
            'official_sha256' => '069bbe5ce85090fa401177ea0335bb2490ba0d54a6e7c9bfbcb9b3008524e66a',
            'operations' => [[12842, 'passing_completions', 1, null, 'retire'], [12842, 'passing_attempts', 1, null, 'retire'], [12842, 'passing_yards', 3, null, 'retire'], [12842, 'passing_touchdowns', 0, null, 'retire'], [12842, 'interceptions_thrown', 0, null, 'retire']],
            'historical_sources' => ['133efab4906715bbc247fda90af22c2aecc5552cfe07a4f9c0533d5d2c2b572c' => ['validator_version' => '3', 'history_kinds' => ['observed_assessment', 'imported_unknown_baseline'], 'bytes' => 401192]],
            'fields' => [12842 => ['passing_completions', 'passing_attempts', 'passing_yards', 'passing_touchdowns', 'interceptions_thrown']]],
    ],
];
