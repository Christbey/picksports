<?php

namespace App\Services\CFB\Data\PlayerCredit;

use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Player;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\SourceAssessmentRevision;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\CfbGameDataValidator;
use App\Services\CFB\Data\CfbSourceAssessmentRecorder;
use App\Services\ESPN\FootballPlayerStatParser;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** No registration, storage write, acceptance, provider request or application path. */
final class Inspection
{
    private const CASES = [
        'cfb856' => [856, '401858315', 16, 145, [528 => ['receptions', 'receiving_yards'], 543 => ['receptions', 'receiving_yards', 'receiving_touchdowns']], '25', '221', 41, 17],
        'cfb7045' => [7045, '401874049', 114, 547, [12842 => ['passing_completions', 'passing_attempts', 'passing_yards', 'passing_touchdowns', 'interceptions_thrown']], '167', '2449', 30, 27],
    ];

    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    public function inspect(Game $game, array $proposal, ?array $primaryCandidate = null): array
    {
        $this->keys($proposal, ['schema', 'case', 'raw_check_id', 'official_source_file_id', 'official_sha256', 'packet_sha256', 'operations', 'source_gaps']);
        $case = self::CASES[$proposal['case']] ?? null;
        $this->require($proposal['schema'] === 'cfb-player-credit-inspection-v1' && $case !== null, 'Unknown proposal schema/case.');
        $this->require((int) $game->id === $case[0] && $game->espn_event_id === $case[1] && (int) $game->season === 2026
            && (int) $game->home_team_id === $case[2] && (int) $game->away_team_id === $case[3] && $game->status === 'STATUS_FINAL', 'Proposal game owner differs.');
        $this->require(preg_match('/\A[a-f0-9]{64}\z/', $proposal['packet_sha256']) === 1, 'Packet hash required.');
        $this->require(is_array($proposal['source_gaps']) && $proposal['source_gaps'] === ['event_association', 'clock_correspondence', 'retirement_precedence', 'aggregate_source_binding'], 'All unadmitted evidence gaps must remain explicit.');
        $game->load(['homeTeam', 'awayTeam']);
        $this->require((string) $game->homeTeam->espn_id === $case[5] && (string) $game->awayTeam->espn_id === $case[6] && (int) $game->home_score === $case[7] && (int) $game->away_score === $case[8], 'Case provider sides/finals differ.');
        $context = $game->fresh()->getRawOriginal();
        $this->require($context === $game->getRawOriginal(), 'Supplied game context is stale.');
        $before = $this->cohort($game);
        $teams = $this->teamCohort($game);
        $head = $this->rawHead($game);
        $this->require($head !== null && $head->raw_validator_version === CfbGameDataValidator::VERSION, 'Latest observed boxscore validator family is unsupported.');
        $this->require((int) $head->game_data_check_id === $proposal['raw_check_id'], 'Proposed raw check is not the current observed raw head.');
        $raw = $this->check($game, $proposal['raw_check_id']);
        $this->require($raw['context_sha256'] === $this->hasher->hash(app(CfbSourceAssessmentRecorder::class)->context($game)), 'Current observed context differs.');
        $this->require(data_get($raw['payload'], 'header.competitions.0.status.type.name') === 'STATUS_FINAL', 'Current raw observation is not a final context.');
        foreach (['home', 'away'] as $side) {
            $competitor = collect(data_get($raw['payload'], 'header.competitions.0.competitors'))->firstWhere('homeAway', $side);
            $this->require(is_numeric($competitor['score'] ?? null) && (string) $competitor['score'] === (string) $game->{$side.'_score'}, 'Current raw final differs.');
        }
        if ($primaryCandidate === null) {
            $primary = ProviderSourceFile::on($game->getConnectionName())->findOrFail($proposal['official_source_file_id']);
            $this->require($primary->content_type === 'application/pdf' && $primary->provider === 'school_official' && $primary->dataset === 'cfb_gamebook' && $primary->sha256 === $proposal['official_sha256'] && (int) data_get($primary->metadata, 'game_id') === (int) $game->id, 'Official retained source owner differs.');
            $this->require(str_starts_with($this->body($primary), '%PDF-'), 'Pinned retained PDF required; publication interpretation remains separately reviewed.');
            $registration = ['state' => 'verified_existing', 'source_file_id' => $primary->id];
        } else {
            $this->keys($primaryCandidate, ['bytes', 'url']);
            $pin = config('cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.primary');
            $this->require($proposal['official_source_file_id'] === null && is_array($pin)
                && is_string($primaryCandidate['bytes']) && strlen($primaryCandidate['bytes']) === $pin['bytes']
                && hash('sha256', $primaryCandidate['bytes']) === $proposal['official_sha256'] && $primaryCandidate['url'] === $pin['url']
                && str_starts_with($primaryCandidate['bytes'], '%PDF-'), 'Exact unregistered primary candidate differs.');
            $primary = (object) ['sha256' => $proposal['official_sha256']];
            $registration = ['state' => 'none', 'source_file_id' => null];
        }
        $this->require(is_array($proposal['operations']) && array_is_list($proposal['operations']) && count($proposal['operations']) === 5, 'Exact five-field proposal required.');
        $post = $before;
        $fields = [];
        foreach ($proposal['operations'] as $operation) {
            $this->keys($operation, ['player_id', 'provider_athlete_id', 'field', 'before', 'after', 'operation', 'superseded_check_id', 'primary_reference']);
            $id = $operation['player_id'];
            $field = $operation['field'];
            $this->require(is_int($id) && in_array($field, $case[4][$id] ?? [], true) && ! isset($fields[$id.':'.$field]), 'Unknown or duplicate proposal field.');
            $row = $before[$id] ?? null;
            $player = Player::on($game->getConnectionName())->whereKey($id)->first();
            $this->require($row !== null && $player !== null && (string) $player->espn_id === $operation['provider_athlete_id']
                && Player::on($game->getConnectionName())->where('espn_id', $operation['provider_athlete_id'])->count() === 1
                && $row['team_id'] === $case[2], 'Ambiguous player/provider/historical team binding.');
            $this->require(is_int($operation['before']) && $row[$field] !== null && (string) $row[$field] === (string) $operation['before'], 'Current proposed field preimage differs.');
            $old = $this->originalCheck($game, $operation['superseded_check_id']);
            $oldValue = $this->observation($old['payload'], $operation['provider_athlete_id'], $field, (string) $game->homeTeam->espn_id);
            $this->require($oldValue !== null && (string) $oldValue === (string) $operation['before'], 'Original field observation is not independently retained.');
            $reference = $operation['primary_reference'];
            $this->keys($reference, ['page', 'section', 'credited_player_id']);
            $this->require(is_int($reference['page']) && $reference['page'] > 0 && $reference['page'] <= 100 && is_string($reference['section']) && $reference['section'] !== '' && strlen($reference['section']) <= 160
                && in_array($reference['credited_player_id'], $case[0] === 856 ? [528] : [12832], true), 'Reviewed primary locator/binding required; it is not automatic interpretation authority.');
            $retire = $id !== 528;
            $this->require($operation['operation'] === ($retire ? 'retire' : 'replace') && ($retire ? $operation['after'] === null : is_int($operation['after']) && $operation['after'] >= 0), 'Unknown retirement/replacement semantics.');
            $evidence = ['superseded_check_id' => $old['check_id'], 'superseded_receipt_id' => $old['receipt_id'], 'superseded_source_sha256' => $old['source_sha256'], 'original_value' => $oldValue, 'superseded_context_sha256' => $old['context_sha256'], 'official_sha256' => $primary->sha256, 'primary_reference' => $reference, 'primary_interpretation' => 'unreviewed_proposal_locator_not_admitted_credit'];
            $observed = $this->observation($raw['payload'], $operation['provider_athlete_id'], $field, (string) $game->homeTeam->espn_id);
            $fields[$id.':'.$field] = ['player_id' => $id, 'field' => $field, 'raw' => (new FieldAuthority($observed === null ? FieldState::Unavailable : FieldState::Observed, $observed, 'raw', $observed === null ? [] : ['check_id' => $raw['check_id'], 'receipt_id' => $raw['receipt_id'], 'source_sha256' => $raw['source_sha256']]))->toArray(), 'proposed_effective' => (new FieldAuthority($retire ? FieldState::Retired : FieldState::Corrected, $operation['after'], 'proposed_effective', $evidence))->toArray()];
            $post[$id][$field] = $operation['after'];
        }
        $finalCohort = $this->cohort($game);
        $finalTeams = $this->teamCohort($game);
        $finalContext = $game->fresh()->getRawOriginal();
        $finalHead = $this->rawHead($game);
        $this->require($finalCohort === $before && $finalTeams === $teams && $finalContext === $context
            && $finalHead?->id === $head->id && $finalHead?->game_data_check_id === $head->game_data_check_id
            && $finalHead?->raw_validator_version === $head->raw_validator_version, 'Inspection context/cohort/global head changed while reading.');
        $plan = ['schema' => 'cfb-player-credit-inspection-v1', 'case' => $proposal['case'], 'context' => $game->getRawOriginal(), 'packet_sha256' => $proposal['packet_sha256'], 'raw' => array_diff_key($raw, ['payload' => true]), 'official_source_sha256' => $primary->sha256, 'team_cohort' => $teams, 'current_raw_head_receipt_id' => $head->id, 'before_cohort' => $before, 'proposed_cohort' => $post, 'fields' => array_values($fields), 'source_gaps' => $proposal['source_gaps'], 'limits' => ['no_play_credit_or_clock_change', 'identity_rows_are_not_appearances', 'no_raw_source_acceptance', 'no_effective_admission', 'consumer_guards_not_qualified']];

        return ['primary_registration' => $registration, 'outcome' => 'inspection_only', 'admitted' => false, 'apply_available' => false, 'fingerprint' => $this->hasher->hash($plan), 'plan' => $plan];
    }

    public function cohort(Game $game): array
    {
        $rows = PlayerStat::on($game->getConnectionName())->where('game_id', $game->id)->orderBy('player_id')->limit(501)->get();
        $this->require($rows->count() > 0 && $rows->count() <= 500 && $rows->pluck('player_id')->unique()->count() === $rows->count(), 'Bounded unique complete cohort required.');
        $out = [];
        foreach ($rows as $row) {
            $this->require(in_array((int) $row->team_id, [(int) $game->home_team_id, (int) $game->away_team_id], true), 'Foreign cohort team.');
            $out[$row->player_id] = $row->getRawOriginal();
            $out[$row->player_id]['team_id'] = (int) $row->team_id;
        }

        return $out;
    }

    public function teamCohort(Game $game): array
    {
        $rows = $game->getConnection()->table('cfb_team_stats')->where('game_id', $game->id)->orderBy('team_id')->limit(3)->get();
        $this->require($rows->count() === 2 && $rows->pluck('team_id')->map(fn ($id) => (int) $id)->sort()->values()->all() === collect([(int) $game->home_team_id, (int) $game->away_team_id])->sort()->values()->all(), 'Exact preserved team cohort required.');

        return $rows->map(fn ($row) => (array) $row)->all();
    }

    public function rawHead(Game $game): ?SourceAssessmentRevision
    {
        return SourceAssessmentRevision::on($game->getConnectionName())->select('cfb_source_assessment_revisions.*', 'raw_check.validator_version as raw_validator_version')
            ->join('cfb_game_data_checks as raw_check', 'raw_check.id', '=', 'cfb_source_assessment_revisions.game_data_check_id')
            ->where('raw_check.game_id', $game->id)->where('raw_check.component', 'boxscore')
            ->where('evidence_kind', 'observed_assessment')->orderByDesc('cfb_source_assessment_revisions.id')->first();
    }

    /** Historical positive source fact only; imported writer history is never promoted. */
    public function originalCheck(Game $game, mixed $id): array
    {
        $this->require(is_int($id) && $id > 0, 'Explicit original source ID required.');
        $check = GameDataCheck::on($game->getConnectionName())->findOrFail($id);
        $policy = config('cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.historical_sources.'.$check->source_hash);
        if ($policy === null && $check->validator_version === CfbGameDataValidator::VERSION) {
            return $this->check($game, $id);
        }
        $this->require(is_array($policy) && in_array($policy['validator_version'], ['2', '3'], true) && $check->validator_version === $policy['validator_version']
            && (int) $check->game_id === (int) $game->id && $check->component === 'boxscore', 'Unreviewed historical source family or owner.');
        $receipts = SourceAssessmentRevision::on($game->getConnectionName())->where('game_data_check_id', $id)->orderBy('revision')->limit(101)->get();
        $this->require($receipts->count() > 0 && $receipts->count() <= 100, 'Retained historical receipt provenance required.');
        foreach ($receipts as $index => $receipt) {
            $payload = array_diff_key($receipt->attributesToArray(), array_flip(['id', 'recorded_at', 'receipt_hash']));
            $this->require($receipt->revision === $index + 1 && $receipt->receipt_hash === $this->hasher->hash($payload), 'Historical receipt hash differs.');
        }
        $origin = $receipts->first();
        $this->require(in_array($origin->evidence_kind, $policy['history_kinds'] ?? [$policy['history_kind']], true) && in_array($origin->evidence_kind, ['imported_unknown_baseline', 'observed_assessment'], true), 'Historical history kind differs.');
        foreach (['game_id', 'component', 'source_hash', 'source_path', 'validator_version'] as $field) {
            $this->require((string) data_get($origin->projection_snapshot, $field) === (string) $check->{$field}, 'Historical retained source identity differs.');
        }
        $file = ProviderSourceFile::on($game->getConnectionName())->where('provider', 'espn')->where('dataset', 'cfb_boxscore')->where('sha256', $check->source_hash)->firstOrFail();
        $this->require($file->object_key === $check->source_path && $file->content_type === 'application/json'
            && (int) data_get($file->metadata, 'game_id') === (int) $game->id, 'Historical source registration differs.');
        $this->require(! isset($policy['bytes']) || $file->size_bytes === $policy['bytes'], 'Historical source byte pin differs.');
        $body = json_decode($this->body($file), true, 128, JSON_THROW_ON_ERROR);
        $this->require((string) data_get($body, 'header.id') === (string) $game->espn_event_id
            && (int) data_get($body, 'header.season.year') === (int) $game->season, 'Historical source event/season differs.');
        $competitors = collect(data_get($body, 'header.competitions.0.competitors', []));
        $this->require($competitors->count() === 2, 'Historical two-team context required.');
        foreach (['home', 'away'] as $side) {
            $matches = $competitors->where('homeAway', $side);
            $this->require($matches->count() === 1 && (string) data_get($matches->first(), 'team.id') === (string) $game->{$side.'Team'}->espn_id, 'Historical source provider sides differ.');
        }

        return ['check_id' => $check->id, 'receipt_id' => $origin->id, 'context_sha256' => $origin->context_hash,
            'source_sha256' => $check->source_hash, 'raw_acceptance_recorded' => false, 'raw_acceptance_grants_effective_authority' => false,
            'historical_history_kind' => $origin->evidence_kind, 'historical_writer_identity' => 'unknown_not_promoted', 'payload' => $body];
    }

    public function check(Game $game, mixed $id): array
    {
        $this->require(is_int($id) && $id > 0, 'Explicit source check ID required.');
        $check = GameDataCheck::on($game->getConnectionName())->findOrFail($id);
        $this->require((int) $check->game_id === (int) $game->id && $check->component === 'boxscore' && $check->validator_version === CfbGameDataValidator::VERSION, 'Source check owner/component differs.');
        $receipts = SourceAssessmentRevision::on($game->getConnectionName())->where('game_data_check_id', $id)->orderBy('revision')->limit(101)->get();
        $this->require($receipts->count() > 0 && $receipts->count() <= 100, 'Bounded immutable source receipts required.');
        foreach ($receipts as $index => $receipt) {
            $this->require(in_array($receipt->evidence_kind, ['imported_unknown_baseline', 'observed_assessment', 'acceptance_transition', 'projection_transition', 'projection_drift'], true), 'Unknown receipt kind.');
            $payload = array_diff_key($receipt->attributesToArray(), array_flip(['id', 'recorded_at', 'receipt_hash']));
            $this->require($receipt->revision === $index + 1 && hash_equals($receipt->receipt_hash, $this->hasher->hash($payload)), 'Immutable receipt payload/hash differs.');
            if ($receipt->context_hash !== null) {
                $this->require(hash_equals($receipt->context_hash, $this->hasher->hash($receipt->context_snapshot)), 'Immutable receipt context differs.');
            }
        }
        $origin = $receipts->last(fn ($receipt) => $receipt->evidence_kind === 'observed_assessment');
        $this->require($origin !== null && $origin->manifest_snapshot !== null, 'Imported/accepted timestamps are not observed source authority.');
        foreach (['id', 'espn_event_id', 'season', 'home_team_id', 'away_team_id'] as $field) {
            $this->require((string) data_get($origin->context_snapshot, $field) === (string) $game->{$field}, 'Historical observed context owner differs.');
        }
        foreach (['game_id', 'component', 'source_hash', 'validator_version', 'source_path'] as $field) {
            $this->require((string) data_get($origin->projection_snapshot, $field) === (string) $check->{$field}, 'Observed receipt source identity differs.');
        }
        $validation = array_intersect_key($origin->projection_snapshot, array_flip(['state', 'discrepancies', 'evidence']));
        $recorder = app(CfbSourceAssessmentRecorder::class);
        $this->require(hash_equals($origin->assessment_hash, $recorder->assessmentHash($validation, $origin->context_snapshot, $recorder->manifestIdentity($origin->manifest_snapshot)))
            && $recorder->projectionMatches($check, $validation), 'Source assessment/projection differs.');
        $manifest = $origin->manifest_snapshot;
        $file = ProviderSourceFile::on($game->getConnectionName())->findOrFail($manifest['provider_source_file_id']);
        $this->require($file->content_type === 'application/json' && $manifest['provider'] === 'espn' && $manifest['dataset'] === 'cfb_boxscore' && $file->provider === 'espn' && $file->dataset === 'cfb_boxscore'
            && $file->sha256 === $check->source_hash && $file->object_key === $check->source_path && (int) data_get($file->metadata, 'game_id') === (int) $game->id, 'Raw source/immutable manifest linkage differs.');
        $body = json_decode($this->body($file), true, 128, JSON_THROW_ON_ERROR);
        $this->require((string) data_get($body, 'header.id') === (string) $game->espn_event_id && (int) data_get($body, 'header.season.year') === (int) $game->season, 'Raw event/season owner differs.');
        $competitors = data_get($body, 'header.competitions.0.competitors');
        $this->require(is_array($competitors) && count($competitors) === 2, 'Two explicit raw competitors required.');
        foreach (['home', 'away'] as $side) {
            $matches = collect($competitors)->where('homeAway', $side);
            $this->require($matches->count() === 1 && (string) data_get($matches->first(), 'team.id') === (string) $game->{$side.'Team'}->espn_id, 'Raw source side/provider owner differs.');
        }
        $accepted = $check->accepted_at !== null;
        if ($accepted) {
            $head = $receipts->last();
            $this->require(in_array($head->evidence_kind, ['observed_assessment', 'acceptance_transition'], true) && data_get($head->projection_snapshot, 'accepted_at') === $check->attributesToArray()['accepted_at'], 'Mutable accepted_at is not an immutable acceptance transition.');
        }

        return ['check_id' => $check->id, 'receipt_id' => $origin->id, 'context_sha256' => $origin->context_hash, 'source_sha256' => $check->source_hash, 'raw_acceptance_recorded' => $accepted, 'raw_acceptance_grants_effective_authority' => false, 'payload' => $body];
    }

    public function body(ProviderSourceFile $file): string
    {
        $this->require(is_int($file->size_bytes) && $file->size_bytes > 0 && $file->size_bytes <= 5242880 && preg_match('/\A[a-f0-9]{64}\z/', $file->sha256) === 1, 'Bounded retained source required.');
        $disk = Storage::disk($file->disk);
        $this->require($disk->size($file->object_key) === $file->size_bytes, 'Retained source size differs.');
        $body = $disk->get($file->object_key);
        $this->require(is_string($body) && strlen($body) === $file->size_bytes && hash_equals($file->sha256, hash('sha256', $body)), 'Retained source hash differs.');

        return $body;
    }

    public function observation(array $payload, string $athleteId, string $field, string $teamId): int|float|null
    {
        $found = [];
        foreach (data_get($payload, 'boxscore.players', []) as $team) {
            foreach ($team['statistics'] ?? [] as $category) {
                foreach ($category['athletes'] ?? [] as $athlete) {
                    if ((string) data_get($athlete, 'athlete.id') !== $athleteId) {
                        continue;
                    }
                    $this->require((string) data_get($team, 'team.id') === $teamId, 'Raw athlete appears for foreign team.');
                    $values = app(FootballPlayerStatParser::class)->parse($category['name'], $category['labels'], $athlete['stats']);
                    if (array_key_exists($field, $values)) {
                        $this->require(! array_key_exists($field, $found), 'Duplicate raw athlete field.');
                        $found[$field] = $values[$field];
                    }
                }
            }
        }

        return $found[$field] ?? null;
    }

    private function keys(array $value, array $expected): void
    {
        $keys = array_keys($value);
        sort($keys);
        sort($expected);
        $this->require($keys === $expected, 'Unknown or missing inspection keys.');
    }

    private function require(bool $condition, string $reason): void
    {
        if (! $condition) {
            throw new RuntimeException($reason);
        }
    }
}
