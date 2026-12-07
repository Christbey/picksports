<?php

use App\Models\CFB\Game;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbOfficialPlayerCreditRepair;
use App\Services\CFB\Data\CfbPlayerCreditCorrespondence;
use App\Services\CFB\Data\CfbPlayerCreditSourceAdmission;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use App\Support\CFB\CfbGameStart;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/CfbPlayerCreditFixtures.php';

function reviewedCreditAdmissionFixture(): array
{
    [$game,$proposal] = creditInspectionFixture('cfb7045');
    $root = 'cfb_player_credit_source_admission.cases.'.$game->espn_event_id;
    $policy = config($root);
    $policy['official_sha256'] = $proposal['official_sha256'];
    $policy['packet_sha256'] = $proposal['packet_sha256'];
    $oldHash = app(Inspection::class)->originalCheck($game, $proposal['operations'][0]['superseded_check_id'])['source_sha256'];
    foreach ($policy['original_source_sha256_by_field'] as &$hash) {
        $hash = $oldHash;
    }unset($hash);
    $game->update(['venue_city' => 'Albuquerque', 'venue_state' => 'NM', ...CfbGameStart::attributes('2026-12-05T02:00:00Z', [], 'espn_verified_summary', (string) $game->espn_event_id)]);
    foreach ($proposal['operations'] as &$op) {
        $op['primary_reference']['page'] = 2;
    }unset($op);
    $play = ['$ref' => 'http://sports.core.api.espn.com/v2/sports/football/leagues/college-football/events/401874049/competitions/401874049/plays/401874049592?lang=en',
        'id' => '401874049592', 'period' => ['number' => 3], 'clock' => ['displayValue' => '6:08'], 'start' => ['down' => 4, 'distance' => 3, 'yardsToEndzone' => 34],
        'end' => ['yardsToEndzone' => 31], 'statYardage' => 3, 'isPenalty' => false, 'scoringPlay' => false, 'homeScore' => 13, 'awayScore' => 20,
        'text' => '(06:18) Shotgun #10 L.Moga pass complete short right to #88 C.Keith caught at NDSU31, for 3 yards to the NDSU31 (#29 D.Givance), 1ST DOWN',
        'participants' => [['type' => 'passer', 'athlete' => ['$ref' => 'https://sports.core.api.espn.com/v2/sports/football/leagues/college-football/seasons/2026/athletes/5146726?lang=en']],
            ['type' => 'receiver', 'athlete' => ['$ref' => 'https://sports.core.api.espn.com/v2/sports/football/leagues/college-football/seasons/2026/athletes/5219572?lang=en']]]];
    $body = json_encode(['items' => [$play]], JSON_THROW_ON_ERROR);
    $body .= str_repeat(' ', 1023503 - strlen($body));
    $policy['correspondence']['provider_play_archive_sha256'] = hash('sha256', $body);
    config([$root => $policy, 'cfb_player_credit_source_admission.review_status' => 'reviewed',
        'cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.official_sha256' => $proposal['official_sha256'],
        'cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.packet_sha256' => $proposal['packet_sha256']]);
    $candidate = ['bytes' => $body, 'url' => 'https://sports.core.api.espn.com/v2/sports/football/leagues/college-football/events/401874049/competitions/401874049/plays?limit=300'];

    return [$game->fresh(), $proposal, $candidate];
}

it('verifies reviewed bounded source criteria with zero-write correspondence candidate and actual registered bytes after atomic application', function () {
    [$game,$proposal,$candidate] = reviewedCreditAdmissionFixture();
    $objects = Storage::disk('credit-inspection')->allFiles();
    $files = ProviderSourceFile::count();
    $repair = app(CfbOfficialPlayerCreditRepair::class);
    $plan = $repair->inspect($game, $proposal, correspondenceCandidate: $candidate);
    expect($plan['document']['source_admission']['correspondence']['aggregate_causality'])->toBe('not_established')
        ->and($plan['correspondence_registration']['state'])->toBe('none')
        ->and(Storage::disk('credit-inspection')->allFiles())->toBe($objects)->and(ProviderSourceFile::count())->toBe($files);
    expect($repair->qualifySyntheticApply($game, $proposal, $plan['fingerprint'], correspondenceCandidate: $candidate)['outcome'])->toBe('applied')
        ->and($repair->currentProof($game))->not->toBeNull();
    // Exercise the production READ-proof branch against this explicitly synthetic fixture; no application path is enabled.
    $priorEnvironment = app()->environment();
    app()->instance('env', 'production');
    try {
        expect($repair->currentProof($game))->not->toBeNull();
        expect(fn () => $repair->apply($game, $proposal, $plan['fingerprint']))->toThrow(RuntimeException::class, CfbOfficialPlayerCreditRepair::BLOCK);
    } finally {
        app()->instance('env', $priorEnvironment);
    }
    $file = ProviderSourceFile::where('dataset', 'cfb_plays')->firstOrFail();
    Storage::disk($file->disk)->put($file->object_key, $candidate['bytes'].'changed');
    expect($repair->currentProof($game))->toBeNull();
});

it('refuses missing kickoff duplicate matchup wrong primary locator changed original facts or unreviewed source policy', function (string $change) {
    [$game,$proposal,$candidate] = reviewedCreditAdmissionFixture();
    match ($change) {
        'kickoff' => $game->update(['kickoff_observation' => null]),
        'duplicate' => Game::factory()->create(['home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id, 'season' => 2026, 'game_date' => '2026-12-05']),
        'locator' => $proposal['operations'][0]['primary_reference']['page'] = 3,
        'old fact' => config(['cfb_player_credit_source_admission.cases.'.$game->espn_event_id.'.original_source_sha256_by_field.12842:passing_yards' => str_repeat('0', 64)]),
        'pending' => config(['cfb_player_credit_source_admission.review_status' => 'pending']),
    };
    expect(fn () => app(CfbPlayerCreditSourceAdmission::class)->verify($game->fresh(), $proposal))->toThrow(RuntimeException::class);
})->with(['kickoff', 'duplicate', 'locator', 'old fact', 'pending']);

it('refuses correspondence body tampering without registering bytes or guessing credits', function () {
    [$game,$proposal,$candidate] = reviewedCreditAdmissionFixture();
    $candidate['bytes'] = str_replace('6:08', '6:09', $candidate['bytes']);
    expect(fn () => app(CfbPlayerCreditCorrespondence::class)->inspect($game, $candidate))->toThrow(RuntimeException::class, 'exact body differs');
});
