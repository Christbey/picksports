<?php

return [
    'disk' => 'provider-object-storage',
    'team_totals' => [
        '401928625' => [
            'version' => 'cbb-primary-team-totals-v1',
            'review_reference' => 'cbb7959-primary-team-totals-20261207',
            'game_id' => 7959,
            'season' => 2027,
            'game_date' => '2026-12-01',
            'game_time' => '01:00:00',
            'primary' => [
                'url' => 'https://dxbhsrqyrr690.cloudfront.net/sidearm.nextgen.sites/missouristatebears.com/stats/mbball/2026/pdf/20261130090714-MSUMBB26-07.pdf',
                'sha256' => 'cb23a78e43b0e86fbb8f0e70fcc2e8c1167379dd988db57d8fd2b7fd2a4438c9',
                'bytes' => 701266,
                'page' => 1,
                'method' => 'reviewed_direct_printed_totals',
            ],
            'publication_provenance' => [
                ['url' => 'https://missouristatebears.com/sports/mens-basketball/stats/2026/lindenwood/boxscore/8045', 'sha256' => '559b41596fb45109a59baab039e479ea064103637d670a4325516dba36a7a8cd'],
                ['url' => 'https://lindenwoodlions.com/sports/mens-basketball/stats/2026-27/missouri-state-university/boxscore/28036', 'sha256' => 'f5dc2e33c8f307a43f0768ed80804833c509ce389e3ef4af25d7bf85c90814a3'],
            ],
            'publication_independence' => 'school_publications_may_share_sidearm_scorebook',
            'official_date' => '2026-11-30',
            'official_local_time' => '19:00:00 America/Chicago',
            'official_season' => '2026-27',
            'official_venue' => 'Great Southern Bank Arena, Springfield, MO',
            'official_attendance' => 2267,
            'home' => [
                'team_id' => 176, 'espn_id' => '2623', 'points' => 61,
                'totals' => ['field_goals_made' => 20, 'field_goals_attempted' => 67, 'three_point_made' => 4, 'three_point_attempted' => 22, 'free_throws_made' => 17, 'free_throws_attempted' => 24, 'offensive_rebounds' => 16, 'defensive_rebounds' => 20, 'rebounds' => 36, 'assists' => 10, 'turnovers' => 9, 'blocks' => 3, 'steals' => 9, 'fouls' => 12, 'points' => 61],
            ],
            'away' => [
                'team_id' => 373, 'espn_id' => '2815', 'points' => 84,
                'totals' => ['field_goals_made' => 33, 'field_goals_attempted' => 64, 'three_point_made' => 8, 'three_point_attempted' => 28, 'free_throws_made' => 10, 'free_throws_attempted' => 16, 'offensive_rebounds' => 13, 'defensive_rebounds' => 34, 'rebounds' => 47, 'assists' => 15, 'turnovers' => 13, 'blocks' => 7, 'steals' => 7, 'fouls' => 18, 'points' => 84],
            ],
            'period_conflict' => ['retained_home' => [30, 31], 'retained_away' => [33, 51], 'official_home' => [30, 31], 'official_away' => [35, 49], 'resolved' => false],
        ],
    ],
];
