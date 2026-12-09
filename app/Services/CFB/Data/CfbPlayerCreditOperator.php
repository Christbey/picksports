<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\TeamStat;
use RuntimeException;

/** Bounded console plans and readback, with separate player and team transaction stages. */
final class CfbPlayerCreditOperator
{
    public function __construct(private readonly CfbOfficialPlayerCreditRepair $players, private readonly CfbPlayerCreditTeamAdmission $teams,
        private readonly CfbPlayerCreditOperatorBoundary $boundary) {}

    public function inspect(Game $game, string $stage, string $reviewReference, ?array $proposal = null, ?array $primary = null, ?array $correspondence = null): array
    {
        $this->owner($game, $stage, $reviewReference);
        if ($stage === 'player') {
            $this->proposal($game, $proposal);
            $proof = $this->players->currentProof($game, allowContinuity: false);
            $this->need($proof !== null || ! $this->players->hasDeclaration($game), 'Unqualified existing player declaration requires separate review.');
            if ($proof !== null) {
                $this->need($proof['execution_target_matches'], 'Existing facts require separately reviewed execution reattachment.');
                $prepared = ['fingerprint' => $proof['execution_fingerprint'], 'decision_fingerprint' => $proof['fingerprint'],
                    'execution_target' => $this->players->executionTarget($game)];
            } else {
                $prepared = $this->players->inspect($game, $proposal, $primary, $correspondence);
            }
        } else {
            $this->need($proposal === null && $primary === null && $correspondence === null, 'Team stage does not accept a separate player proposal or source candidate.');
            $player = $this->players->currentProof($game, allowContinuity: false);
            $this->need($player !== null, 'Player stage must qualify before fresh team inspection.');
            $proof = $this->teams->currentProof($game, allowContinuity: false);
            $existing = GameDataCheck::on($game->getConnectionName())->where('game_id', $game->id)->where('component', CfbPlayerCreditTeamAdmission::COMPONENT)->exists();
            $this->need($proof !== null || ! $existing, 'Unqualified existing team declaration requires separate review.');
            if ($proof !== null) {
                $this->need($proof['execution_target_matches'], 'Existing team facts require separately reviewed execution reattachment.');
                $prepared = ['fingerprint' => $proof['execution_fingerprint'], 'decision_fingerprint' => $proof['fingerprint'],
                    'execution_target' => $this->players->executionTarget($game, CfbPlayerCreditTeamAdmission::VERSION)];
            } else {
                $prepared = $this->teams->inspect($game, $player['proposal']['raw_check_id']);
            }
        }
        $spec = config('cfb_player_credit_source_admission.cases.'.$game->espn_event_id);
        $plan = ['schema' => CfbPlayerCreditOperatorBoundary::SCHEMA, 'game_id' => (int) $game->id, 'event_id' => (string) $game->espn_event_id, 'stage' => $stage,
            'review_reference' => $reviewReference, 'fingerprint' => $prepared['fingerprint'], 'decision_fingerprint' => $prepared['decision_fingerprint'], 'execution_target' => $prepared['execution_target'],
            'source_pins' => ['packet_sha256' => $spec['packet_sha256'], 'official_sha256' => $spec['official_sha256'],
                'correspondence_sha256' => $spec['correspondence']['provider_play_archive_sha256'], 'raw_boxscore_sha256' => $this->boundary->rawHash($game)],
            'delta' => $stage === 'player' ? config('cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.operations') : [],
            'counts' => ['player_rows' => PlayerStat::on($game->getConnectionName())->where('game_id', $game->id)->count(), 'team_rows' => TeamStat::on($game->getConnectionName())->where('game_id', $game->id)->count()],
            'state' => $state = $proof === null ? 'inspect_only' : 'already_applied', 'footprint' => $this->boundary->footprint($game, $stage, $state)];
        $this->boundary->assert($game, $stage, $plan);

        return $plan;
    }

    public function apply(Game $game, array $plan, string $fingerprint, ?array $proposal = null, ?array $primary = null, ?array $correspondence = null): array
    {
        $stage = $plan['stage'] ?? '';
        $this->boundary->assert($game, $stage, $plan);
        $this->need(hash_equals($plan['fingerprint'], $fingerprint), 'Explicit operator fingerprint differs.');
        if ($stage === 'player') {
            $this->proposal($game, $proposal);
            $result = $this->players->applyForOperator($game, $proposal, $plan, $primary, $correspondence);
            $proof = $this->players->currentProof($game->fresh(), allowContinuity: false);
        } else {
            $this->need($proposal === null && $primary === null && $correspondence === null, 'Unexpected team-stage source arguments.');
            $player = $this->players->currentProof($game, allowContinuity: false);
            $this->need($player !== null, 'Player proof required before team application.');
            $result = $this->teams->applyForOperator($game, $player['proposal']['raw_check_id'], $plan);
            $proof = $this->teams->currentProof($game->fresh(), allowContinuity: false);
        }
        $this->need($proof !== null && $proof['execution_fingerprint'] === $fingerprint && $proof['execution_target_matches'], 'Committed stage requires explicit readback before retry.');

        return ['outcome' => $result['outcome'], 'stage' => $stage, 'game_id' => (int) $game->id, 'rows_written' => $result['rows_written'] ?? 0,
            'receipt_id' => $proof['receipt_id'], 'fingerprint' => $fingerprint, 'readback' => 'committed_stage_verified', 'raw_boxscore_acceptance_changed' => false,
            'next' => $stage === 'player' ? 'inspect_separate_team_stage' : 'ordinary_retry_stages_may_retain'];
    }

    /** Parse/owner refusal precedes any caller-provided primary/correspondence IO. */
    public function proposal(Game $game, ?array $proposal): void
    {
        $this->need(is_array($proposal), 'Explicit player proposal required.');
        $keys = array_keys($proposal);
        sort($keys);
        $expected = ['schema', 'case', 'raw_check_id', 'official_source_file_id', 'official_sha256', 'packet_sha256', 'operations', 'source_gaps'];
        sort($expected);
        $spec = config('cfb_player_credit_corrections.cases.'.$game->espn_event_id);
        $this->need($keys === $expected && is_array($spec) && $proposal['schema'] === 'cfb-player-credit-inspection-v1' && $proposal['case'] === $spec['case']
            && $proposal['packet_sha256'] === $spec['packet_sha256'] && $proposal['official_sha256'] === $spec['official_sha256']
            && is_int($proposal['raw_check_id']) && $proposal['raw_check_id'] > 0
            && ($proposal['official_source_file_id'] === null || is_int($proposal['official_source_file_id']) && $proposal['official_source_file_id'] > 0)
            && is_array($proposal['operations']) && array_is_list($proposal['operations']) && count($proposal['operations']) === 5
            && $proposal['source_gaps'] === ['event_association', 'clock_correspondence', 'retirement_precedence', 'aggregate_source_binding'], 'Unknown proposal shape/owner/pins.');
        $seen = [];
        foreach ($proposal['operations'] as $op) {
            $this->need(is_array($op), 'Typed operation required.');
            $keys = array_keys($op);
            sort($keys);
            $expected = ['player_id', 'provider_athlete_id', 'field', 'before', 'after', 'operation', 'superseded_check_id', 'primary_reference'];
            sort($expected);
            $this->need($keys === $expected && is_int($op['player_id']) && is_int($op['before']) && is_int($op['superseded_check_id']) && $op['superseded_check_id'] > 0
                && in_array([$op['player_id'], $op['field'], $op['before'], $op['after'], $op['operation']], $spec['operations'], true), 'Unknown exact proposal operation.');
            $key = $op['player_id'].':'.$op['field'];
            $this->need(! isset($seen[$key]), 'Duplicate proposal operation.');
            $seen[$key] = true;
            $ref = $op['primary_reference'];
            $this->need(is_array($ref), 'Typed primary locator required.');
            $keys = array_keys($ref);
            sort($keys);
            $this->need($keys === ['credited_player_id', 'page', 'section'] && is_int($ref['page']) && $ref['page'] > 0 && is_string($ref['section']) && strlen($ref['section']) <= 160
                && is_int($ref['credited_player_id']) && is_string($op['provider_athlete_id']) && preg_match('/\A[0-9]{1,20}\z/', $op['provider_athlete_id']) === 1, 'Unknown primary locator or athlete identity.');
        }
    }

    private function owner(Game $game, string $stage, string $reference): void
    {
        $this->boundary->context($game, $stage, $reference);
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    }
}
