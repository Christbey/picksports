<?php

// Separate read-proof policy. This does not change immutable adjudications or write-plan admission.
return [
    'enabled' => (bool) env('CFB_PLAYER_CREDIT_CONTINUITY_ENABLED', false),
    'version' => 'editorial-continuity-v2',
    'review_reference' => 'cfb7045-editorial-continuity-review-20261209-v2',
    'game_id' => 7045,
    'event_id' => '401874049',
    'excluded_top_level_keys' => ['news', 'article'],
    'comparison' => 'strict_typed_json_unordered_object_keys_except_exact_editorial_keys',
];
