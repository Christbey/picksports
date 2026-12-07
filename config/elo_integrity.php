<?php

return [
    'enabled' => (bool) env('SPORT_ELO_INTEGRITY_ENABLED', false),
    // The global flag retains its existing all-sport behavior; a scoped flag permits a reviewed pilot.
    'enabled_sports' => [
        'nfl' => env('SPORT_ELO_NFL_INTEGRITY_ENABLED', false),
        'nba' => env('SPORT_ELO_NBA_INTEGRITY_ENABLED', false),
        'mlb' => env('SPORT_ELO_MLB_INTEGRITY_ENABLED', false),
        'cbb' => env('SPORT_ELO_CBB_INTEGRITY_ENABLED', false),
        'wcbb' => env('SPORT_ELO_WCBB_INTEGRITY_ENABLED', false),
        'wnba' => env('SPORT_ELO_WNBA_INTEGRITY_ENABLED', false),
    ],
    'protocol_version' => 1,
    // Admission validates actual used PDOs; this does not change any open SQL session.
    'sql_clock' => ['mysql_session_timezone' => '+00:00', 'reconnect' => 'fresh_admission_required'],
    // Reviewed authoritative write-target hashes; empty denies every active publication.
    'write_target_fingerprints' => [
        'nfl' => env('SPORT_ELO_NFL_WRITE_TARGET_FINGERPRINT'),
        'nba' => env('SPORT_ELO_NBA_WRITE_TARGET_FINGERPRINT'),
        'mlb' => env('SPORT_ELO_MLB_WRITE_TARGET_FINGERPRINT'),
        'cbb' => env('SPORT_ELO_CBB_WRITE_TARGET_FINGERPRINT'),
        'wcbb' => env('SPORT_ELO_WCBB_WRITE_TARGET_FINGERPRINT'),
        'wnba' => env('SPORT_ELO_WNBA_WRITE_TARGET_FINGERPRINT'),
    ],
    'calculation_versions' => [
        'nfl' => 'nfl-elo-v2-candidate', 'nba' => 'nba-elo-v2-candidate', 'mlb' => 'mlb-elo-v2-candidate',
        'cbb' => 'cbb-elo-v2-candidate', 'wcbb' => 'wcbb-elo-v2-candidate', 'wnba' => 'wnba-elo-v2-candidate',
    ],
];
