<?php

return [
    '401928625' => [
        'version' => 'cbb-period-correction-v1',
        'review_reference' => 'cbb7959-period-allocation-20261207',
        'scope' => 'game_period_projection_only',
        'original_observation' => [
            'format' => 'espn_public_gamepackage_html_v1',
            'url' => 'https://www.espn.com/mens-college-basketball/boxscore/_/gameId/401928625',
            'sha256' => '5bd06ef6d58d3b1850fd90e54ada640ee942f3d2c1a4ca8a7c7d1f3266fb144c',
            'bytes' => 412936,
            'payload_pointer' => "window['__espnfitt__'].page.content.gamepackage",
        ],
        'unavailable_api_summary' => [
            'disk' => 'provider-object-storage',
            'path' => 'diagnostics/cbb/7959/258f802b58301f19c051e6914cf7b8e089429674a7bd1e04da753b599d9e3d0e.json',
            'sha256' => '258f802b58301f19c051e6914cf7b8e089429674a7bd1e04da753b599d9e3d0e',
            'body_not_recovered_locally' => true,
            'authority' => 'reference_metadata_only_not_the_period_observation',
        ],
        'season_binding' => 'reviewed_stored_2027_and_official_2026_27_context_not_a_field_observed_in_html',
        'expected_uid' => 's:40~l:41~e:401928625',
        'expected_utc_date' => '2026-12-01T01:00Z',
        'old_home' => [30, 31], 'old_away' => [33, 51],
        'new_home' => [30, 31], 'new_away' => [35, 49],
        'compatibility' => 'only_exact_original_or_admitted_periods_at_same_final_context',
        'reason' => 'Reviewed school final PDF page1 and school publications agree on period allocation; retain contradictory ESPN observation.',
    ],
];
