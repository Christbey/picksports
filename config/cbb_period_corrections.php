<?php

return [
    '401928625' => [
        'version' => 'cbb-period-correction-v2',
        'review_reference' => 'cbb7959-final-period-and-allocation-20261207-v2',
        'scope' => 'game_period_projection_only',
        'final_period_authority' => [
            'version' => 'cbb7959-derived-final-period-v1',
            'basis' => 'derived_from_reviewed_full_final_period_structure',
            'value' => 2,
            'primary' => ['sha256' => 'cb23a78e43b0e86fbb8f0e70fcc2e8c1167379dd988db57d8fd2b7fd2a4438c9', 'bytes' => 701266, 'page' => 1],
            'reviewed_printed_structure' => ['headers' => [1, 2, 'Total'], 'home_periods' => [30, 31], 'away_periods' => [35, 49], 'home_final' => 61, 'away_final' => 84, 'extra_period_columns' => []],
            'school_correspondence' => ['sha256' => 'f5dc2e33c8f307a43f0768ed80804833c509ce389e3ef4af25d7bf85c90814a3', 'bytes' => 1175585, 'pointer' => '/data/2/result/line_scores/periods', 'value' => ['1', '2', 'F'], 'verification' => 'reviewed_retained_school_structure_not_runtime_body_verification'],
            'interpretation_limit' => 'Reviewed whole final structure, not provider-observed status.period, maxPeriods configuration or runtime PDF OCR.',
        ],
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
        'compatibility' => 'only_exact_original_or_admitted_periods_at_same_final_context_preserve_admitted_terminal_period_when_provider_omits_it',
        'reason' => 'Reviewed school final PDF page1 and school publications agree on period allocation; retain contradictory ESPN observation.',
    ],
];
