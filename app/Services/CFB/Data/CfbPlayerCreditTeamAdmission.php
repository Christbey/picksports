<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Models\CFB\SourceAssessmentRevision;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Independent team-only admission of retained raw observations; never accepts a boxscore/player component. */
final class CfbPlayerCreditTeamAdmission
{
    public const COMPONENT = 'team_projection';

    public const VERSION = 'credit-team-v1';

    private const MAP = ['total_yards' => 'totalYards', 'passing_yards' => 'passingYards', 'rushing_yards' => 'rushingYards',
        'first_downs' => 'firstDowns', 'third_down_conversions' => 'thirdDownConversions', 'third_down_attempts' => 'thirdDownAttempts',
        'fourth_down_conversions' => 'fourthDownConversions', 'fourth_down_attempts' => 'fourthDownAttempts', 'penalties' => 'penalties', 'penalty_yards' => 'penaltyYards',
        'passing_completions' => 'completions', 'passing_attempts' => 'passingAttempts', 'passing_touchdowns' => 'passingTouchdowns', 'interceptions' => 'interceptions',
        'rushing_attempts' => 'rushingAttempts', 'rushing_touchdowns' => 'rushingTouchdowns', 'fumbles' => 'fumbles', 'fumbles_lost' => 'fumblesLost', 'sacks_allowed' => 'sacksAllowed',
        'red_zone_attempts' => 'redZoneAttempts', 'red_zone_scores' => 'redZoneScores', 'time_of_possession' => 'possessionTime'];

    public function __construct(private readonly Inspection $inspection, private readonly CanonicalPayloadHasher $hasher) {}

    public function inspect(Game $game, int $rawCheckId): array
    {
        $game->load(['homeTeam', 'awayTeam']);
        $head = $this->inspection->rawHead($game);
        $this->need($head !== null && $head->raw_validator_version === CfbGameDataValidator::VERSION && $head->game_data_check_id === $rawCheckId
            && $game->status === 'STATUS_FINAL', 'Current final raw team owner required.');
        $raw = $this->inspection->check($game, $rawCheckId);
        $payload = $raw['payload'];
        $this->need(data_get($payload, 'header.competitions.0.status.type.name') === 'STATUS_FINAL', 'Final source team context required.');
        $sections = data_get($payload, 'boxscore.teams');
        $this->need(is_array($sections) && count($sections) === 2, 'Two observed team sections required.');
        $cohort = $this->inspection->teamCohort($game);
        $projection = [];
        foreach (['home', 'away'] as $side) {
            $team = $game->{$side.'Team'};
            $matches = collect($sections)->filter(fn ($r) => (string) data_get($r, 'team.id') === (string) $team->espn_id);
            $competitors = collect(data_get($payload, 'header.competitions.0.competitors', []))->where('homeAway', $side);
            $this->need($matches->count() === 1 && $competitors->count() === 1
                && (string) data_get($competitors->first(), 'team.id') === (string) $team->espn_id
                && (string) data_get($competitors->first(), 'score') === (string) $game->{$side.'_score'}, 'Team side/final differs.');
            $opponent = $game->{$side === 'home' ? 'awayTeam' : 'homeTeam'};
            $stats = app(CfbTeamStatProjection::class)->parse($matches->first()['statistics'] ?? [], $payload, (string) $team->espn_id, (string) $opponent->espn_id);
            $row = collect($cohort)->firstWhere('team_id', $team->id);
            $this->need(($row['team_type'] ?? null) === $side, 'Stored team side differs.');
            foreach (self::MAP as $field => $key) {
                $observed = $stats[$key] ?? null;
                $actual = $row[$field] ?? null;
                $this->need($actual === null ? $observed === null : $observed !== null && (string) $actual === (string) $observed, 'Stored team field lacks matching raw observation.');
                $projection[$team->id][$field] = $observed;
            }
            foreach (['total_yards', 'passing_yards', 'rushing_yards'] as $required) {
                $this->need(is_numeric($projection[$team->id][$required]), 'Required raw team yard observation missing.');
            }
            $this->need($projection[$team->id]['total_yards'] === $projection[$team->id]['passing_yards'] + $projection[$team->id]['rushing_yards'], 'Raw team yards do not reconcile.');
        }
        $this->need($this->inspection->rawHead($game)?->id === $head->id && $cohort === $this->inspection->teamCohort($game), 'Team observation drift.');
        $document = ['schema' => 'cfb-independent-team-projection-v1', 'context' => CfbOfficialPlayerCreditRepair::semanticContext($game->getRawOriginal()),
            'raw' => array_diff_key($raw, ['payload' => true]), 'raw_head_receipt_id' => $head->id, 'projection' => $projection, 'team_cohort' => $cohort,
            'authority_limit' => 'team_only_not_raw_boxscore_not_player_credit'];

        return ['document' => $document, 'decision_fingerprint' => $decision = $this->hasher->hash($document), 'execution_target' => $target = app(CfbOfficialPlayerCreditRepair::class)->executionTarget($game, self::VERSION), 'fingerprint' => $this->hasher->hash(['decision_sha256' => $decision, 'execution_target' => $target])];
    }

    /** Only an explicit console operator may graduate the independently reviewed team stage. */
    public function applyForOperator(Game $game, int $rawCheckId, array $plan): array
    {
        app(CfbPlayerCreditOperatorBoundary::class)->assert($game, 'team', $plan);
        $player = app(CfbOfficialPlayerCreditRepair::class)->currentProof($game);
        $this->need($player !== null && $player['proposal']['raw_check_id'] === $rawCheckId, 'Player stage must qualify before independent team admission.');

        return $this->applyDecision($game, $rawCheckId, $plan['fingerprint'], function (Game $locked) use ($rawCheckId, $plan): void {
            app(CfbPlayerCreditOperatorBoundary::class)->assert($locked, 'team', $plan);
            $current = app(CfbOfficialPlayerCreditRepair::class)->currentProof($locked);
            $this->need($current !== null && $current['proposal']['raw_check_id'] === $rawCheckId, 'Locked player authority changed before team admission.');
        });
    }

    public function qualifySyntheticApply(Game $game, int $rawCheckId, string $fingerprint): array
    {
        $this->need(app(CfbOfficialPlayerCreditRepair::class)->isSynthetic($game), CfbOfficialPlayerCreditRepair::BLOCK);

        return $this->applyDecision($game, $rawCheckId, $fingerprint);
    }

    /** Future operator admission delegates to this same reviewed team-only algorithm. */
    private function applyDecision(Game $game, int $rawCheckId, string $fingerprint, ?Closure $operatorFence = null): array
    {
        $this->need($game->getConnection()->transactionLevel() === 0 && ! $game->getConnection()->getPdo()->inTransaction(), 'Team admission must own the outer transaction.');
        if ($proof = $this->currentProof($game)) {
            $this->need($proof['execution_target_matches'] && $proof['execution_fingerprint'] === $fingerprint, 'Team retry differs.');

            return ['outcome' => 'qualified_retained', 'receipt_id' => $proof['receipt_id']];
        }
        $plan = $this->inspect($game, $rawCheckId);
        $this->need($plan['fingerprint'] === $fingerprint, 'Reviewed team preimage differs.');
        $json = json_encode($plan['document'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $hash = hash('sha256', $json);
        $path = "cfb/sources/{$game->id}/team_projection/{$hash}.json";
        $disk = Storage::disk(config('cfb.data.source_disk', 'local'));
        if (! $disk->exists($path)) {
            $this->need($disk->put($path, $json), 'Team candidate retention failed.');
        }
        $this->need($disk->get($path) === $json, 'Existing team candidate differs.');

        return $game->getConnection()->transaction(function () use ($game, $rawCheckId, $fingerprint, $operatorFence) {
            $locked = Game::on($game->getConnectionName())->whereKey($game->id)->lockForUpdate()->firstOrFail();
            $operatorFence?->__invoke($locked);
            $plan = $this->inspect($locked, $rawCheckId);
            $this->need($plan['fingerprint'] === $fingerprint, 'Locked team drift.');
            $check = app(CfbSourceRevision::class)->record($locked, self::COMPONENT, $plan['document'],
                ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['team_decision_sha256' => $plan['decision_fingerprint'], 'execution_target' => $plan['execution_target'], 'execution_fingerprint' => $fingerprint]], provider: 'espn', validatorVersion: self::VERSION);
            $check->update(['accepted_at' => now()]);
            $proof = $this->currentProof($locked);
            $this->need($proof !== null, 'Team receipt failed.');

            return ['outcome' => 'applied', 'receipt_id' => $proof['receipt_id']];
        });
    }

    public function currentProof(Game $game, ?CarbonInterface $asOf = null): ?array
    {
        if (! app(CfbOfficialPlayerCreditRepair::class)->isSynthetic($game) && ! app(CfbPlayerCreditSourceAdmission::class)->reviewed($game)) {
            return null;
        }
        try {
            $origin = SourceAssessmentRevision::on($game->getConnectionName())->select('cfb_source_assessment_revisions.*')
                ->join('cfb_game_data_checks as team_check', 'team_check.id', '=', 'cfb_source_assessment_revisions.game_data_check_id')
                ->where('team_check.game_id', $game->id)->where('team_check.component', self::COMPONENT)->where('evidence_kind', 'observed_assessment')
                ->orderByDesc('cfb_source_assessment_revisions.id')->first();
            if ($origin === null) {
                return null;
            }
            $verified = app(CfbOfficialPlayerCreditRepair::class)->verifiedDeclaration($game, $origin, self::COMPONENT, self::VERSION, $asOf, provider: 'espn');
            $document = $verified['document'];
            $repair = app(CfbOfficialPlayerCreditRepair::class);
            $proposal = ['raw_check_id' => $document['raw']['check_id'], 'operations' => []];
            $readEvidence = $repair->evidenceSnapshot($game, $proposal, $verified['check']->id, null, null);
            $repair->verifyCapturedAssessment($readEvidence, $verified);
            if (! app(CfbOfficialPlayerCreditRepair::class)->isSynthetic($game)) {
                $effective = app(CfbOfficialPlayerCreditRepair::class)->currentProof($game, $asOf);
                $this->need($effective !== null && $effective['raw_source_sha256'] === $document['raw']['source_sha256'], 'Reviewed effective source policy unavailable.');
            }
            $current = $this->inspect($game, $document['raw']['check_id']);
            $this->need($current['document'] === $document && data_get($verified['check']->evidence, 'team_decision_sha256') === $current['decision_fingerprint'], 'Independent team proof drift.');

            // These are the model bindings just validated against the exact raw team sections, not a fresh post-callback metadata baseline.
            $validatedTeams = [['id' => (int) $game->homeTeam->id, 'espn_id' => (string) $game->homeTeam->espn_id], ['id' => (int) $game->awayTeam->id, 'espn_id' => (string) $game->awayTeam->espn_id]];
            usort($validatedTeams, fn ($a, $b) => $a['id'] <=> $b['id']);
            $repair->sealEvidence($game, $proposal, $verified['check']->id, null, null, $readEvidence);
            $pdo = $game->getConnection()->getPdo();
            $read = static function (string $sql, array $args) use ($pdo): array {
                $q = $pdo->prepare($sql);
                $q->execute($args);

                return $q->fetchAll(\PDO::FETCH_ASSOC);
            };
            $this->need(array_map(CfbOfficialPlayerCreditRepair::semanticContext(...), $read('SELECT * FROM cfb_games WHERE id=?', [$game->id])) === [$document['context']]
                && $read('SELECT * FROM cfb_team_stats WHERE game_id=? ORDER BY team_id', [$game->id]) === $document['team_cohort']
                && $read('SELECT id,espn_id FROM cfb_teams WHERE id IN (?,?) ORDER BY id', [$game->home_team_id, $game->away_team_id]) === $validatedTeams, 'Final raw team proof drift.');
            $head = $read("SELECT r.id FROM cfb_source_assessment_revisions r JOIN cfb_game_data_checks c ON c.id=r.game_data_check_id WHERE c.game_id=? AND c.component='boxscore' AND r.evidence_kind='observed_assessment' ORDER BY r.id DESC LIMIT 1", [$game->id]);
            $this->need(count($head) === 1 && (int) $head[0]['id'] === $document['raw_head_receipt_id'], 'Final team raw head drift.');

            $executionTarget = data_get($verified['check']->evidence, 'execution_target');
            $executionFingerprint = data_get($verified['check']->evidence, 'execution_fingerprint');
            $this->need(is_array($executionTarget) && $executionFingerprint === $this->hasher->hash(['decision_sha256' => $current['decision_fingerprint'], 'execution_target' => $executionTarget]), 'Team execution attachment differs.');

            return ['execution_fingerprint' => $executionFingerprint, 'execution_target_matches' => $this->hasher->hash($executionTarget) === $this->hasher->hash($current['execution_target']), 'fingerprint' => $current['decision_fingerprint'], 'receipt_id' => $verified['head']->id, 'raw_source_sha256' => $document['raw']['source_sha256'], 'raw_accepted' => false];
        } catch (\Throwable) {
            return null;
        }
    }

    private function need(bool $condition, string $reason): void
    {
        if (! $condition) {
            throw new RuntimeException($reason);
        }
    }
}
