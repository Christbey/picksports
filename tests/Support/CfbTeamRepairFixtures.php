<?php

use App\Models\CFB\TeamStat;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\CFB\Data\CfbTeamStatObservation;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use App\Services\Predictions\CanonicalPayloadHasher;

require_once __DIR__.'/CfbPlayerCreditFixtures.php';

/** Actual reviewed thirty before/after scalars in a visibly synthetic, locally hashed source wrapper. */
function teamRepairFixture(): array
{
    [$game, $proposal] = creditInspectionFixture('cfb7045');
    $operations = config('cfb_team_repairs.401874049.operations');
    $payload = app(Inspection::class)->check($game, $proposal['raw_check_id'])['payload'];
    foreach ([114 => '167', 547 => '2449'] as $id => $provider) {
        $before = $after = array_fill_keys(array_diff((new TeamStat)->getFillable(), ['game_id', 'team_id', 'team_type']), null);
        foreach ($operations as $op) {
            if ($op['team_id'] === $id) {
                $before[$op['field']] = $op['before'];
                $after[$op['field']] = $op['after'];
            }
        }
        TeamStat::where('game_id', 7045)->where('team_id', $id)->update($before);
        $stats = [];
        foreach (['total_yards' => 'totalYards', 'passing_yards' => 'netPassingYards', 'rushing_yards' => 'rushingYards', 'first_downs' => 'firstDowns', 'rushing_attempts' => 'rushingAttempts', 'interceptions' => 'interceptions', 'time_of_possession' => 'possessionTime'] as $field => $name) {
            if ($after[$field] !== null) {
                $stats[] = ['name' => $name, 'displayValue' => (string) $after[$field]];
            }
        }
        foreach (['thirdDownEff' => ['third_down_conversions', 'third_down_attempts'], 'fourthDownEff' => ['fourth_down_conversions', 'fourth_down_attempts'], 'completionAttempts' => ['passing_completions', 'passing_attempts'], 'totalPenaltiesYards' => ['penalties', 'penalty_yards']] as $name => [$a, $b]) {
            $stats[] = ['name' => $name, 'displayValue' => $after[$a].'/'.$after[$b]];
        }
        $payload['boxscore']['teams'][] = ['team' => ['id' => $provider], 'statistics' => $stats];
    }
    // Explicit opponent defensive aggregate; never an individual-player sum or inferred zero.
    $payload['boxscore']['players'][0]['statistics'][] = ['name' => 'defensive', 'keys' => ['sacks'], 'totals' => ['3'], 'athletes' => []];
    $raw = app(CfbSourceRevision::class)->record($game, 'boxscore', $payload, ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['synthetic_team_repair' => true]]);
    $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    config(['cfb_team_repairs.401874049.source_sha256' => hash('sha256', $json), 'cfb_team_repairs.401874049.source_bytes' => strlen($json)]);

    $observation = app(CfbTeamStatObservation::class)->observe($game, $raw->id);
    $file = ProviderSourceFile::where('provider', 'espn')->where('dataset', 'cfb_boxscore')->where('sha256', $raw->source_hash)->firstOrFail();
    config(['cfb_team_repairs.401874049.reviewed_reference' => ['check_id' => $raw->id, 'receipt_id' => $observation['raw']['receipt_id'],
        'file_id' => $file->id, 'validator_version' => '3', 'sha256' => $raw->source_hash, 'bytes' => strlen($json),
        'context_sha256' => $observation['raw']['context_sha256'],
        'projection_sha256' => app(CanonicalPayloadHasher::class)->hash($observation['projection'])]]);

    $proposal['raw_check_id'] = $raw->id;

    return [$game->fresh(), $raw, $payload, $proposal];
}
