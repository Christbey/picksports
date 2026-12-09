<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\TeamStat;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use App\Services\Predictions\CanonicalPayloadHasher;
use RuntimeException;

/** Console capability boundary; human production-data authorization is external to this code. */
final class CfbPlayerCreditOperatorBoundary
{
    public const SCHEMA = 'cfb-player-credit-operator-plan-v1';

    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    public function assert(Game $game, string $stage, array $plan): void
    {
        $this->need(PHP_SAPI === 'cli' && app()->runningInConsole(), 'CFB credit operator requires a real console entry.');
        $this->keys($plan, ['schema', 'game_id', 'event_id', 'stage', 'review_reference', 'fingerprint', 'decision_fingerprint', 'execution_target', 'source_pins', 'delta', 'counts', 'state', 'footprint']);
        $this->need(in_array($stage, ['player', 'team'], true) && $plan['schema'] === self::SCHEMA && $plan['stage'] === $stage
            && is_int($plan['game_id']) && $plan['game_id'] === (int) $game->id && in_array($plan['game_id'], [856, 7045], true)
            && $plan['event_id'] === (string) $game->espn_event_id && config('cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.game_id') === (int) $game->id, 'Operator plan case/stage differs.');
        $spec = config('cfb_player_credit_source_admission.cases.'.$game->espn_event_id);
        $this->need(is_array($spec) && $plan['review_reference'] === $spec['review_reference'], 'Operator review reference differs.');
        $target = $this->context($game, $stage, $plan['review_reference']);
        $repair = app(CfbOfficialPlayerCreditRepair::class);
        $this->need(is_array($plan['execution_target']) && $this->hasher->hash($plan['execution_target']) === $this->hasher->hash($target), 'Operator physical target or code provenance differs.');
        $this->need(is_string($plan['fingerprint']) && preg_match('/\A[a-f0-9]{64}\z/', $plan['fingerprint']) === 1
            && is_string($plan['decision_fingerprint']) && preg_match('/\A[a-f0-9]{64}\z/', $plan['decision_fingerprint']) === 1
            && $plan['fingerprint'] === $this->hasher->hash(['decision_sha256' => $plan['decision_fingerprint'], 'execution_target' => $target]), 'Operator target-bound fingerprint differs.');
        $sourcePins = ['packet_sha256' => $spec['packet_sha256'], 'official_sha256' => $spec['official_sha256'],
            'correspondence_sha256' => $spec['correspondence']['provider_play_archive_sha256'], 'raw_boxscore_sha256' => $this->rawHash($game)];
        $this->need(is_array($plan['source_pins']) && $this->hasher->hash($plan['source_pins']) === $this->hasher->hash($sourcePins), 'Operator source pins differ.');
        $expected = $stage === 'player' ? config('cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.operations') : [];
        $this->need($this->hasher->hash($plan['delta']) === $this->hasher->hash($expected), 'Operator exact delta differs.');
        $this->need($this->hasher->hash($plan['footprint']) === $this->hasher->hash($this->footprint($game, $stage, $plan['state'])), 'Operator allowed write footprint differs.');
        $this->keys($plan['counts'], ['player_rows', 'team_rows']);
        $this->need(is_int($plan['counts']['player_rows']) && $plan['counts']['player_rows'] > 0 && $plan['counts']['player_rows'] <= 500
            && $plan['counts']['team_rows'] === 2 && $plan['counts']['player_rows'] === PlayerStat::on($game->getConnectionName())->where('game_id', $game->id)->count()
            && TeamStat::on($game->getConnectionName())->where('game_id', $game->id)->count() === 2 && in_array($plan['state'], ['inspect_only', 'already_applied'], true), 'Operator bounded cohort or state differs.');
        $component = $stage === 'player' ? CfbOfficialPlayerCreditRepair::COMPONENT : CfbPlayerCreditTeamAdmission::COMPONENT;
        $exists = GameDataCheck::on($game->getConnectionName())->where('game_id', $game->id)->where('component', $component)->exists();
        $proof = $exists ? ($stage === 'player' ? $repair->currentProof($game, allowContinuity: false) : app(CfbPlayerCreditTeamAdmission::class)->currentProof($game, allowContinuity: false)) : null;
        $this->need(! $exists || $proof !== null, 'Unqualified existing declaration requires separate review.');
        $this->need($plan['state'] !== 'already_applied' || ($proof !== null && $proof['execution_target_matches'] && $proof['execution_fingerprint'] === $plan['fingerprint']), 'Zero-write readback plan is not an admitted retry.');
    }

    public function context(Game $game, string $stage, string $reference): array
    {
        $this->need(PHP_SAPI === 'cli' && app()->runningInConsole(), 'CFB credit operator requires a real console entry.');
        $this->need(in_array((int) $game->id, [856, 7045], true) && in_array($stage, ['player', 'team'], true)
            && config('cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.game_id') === (int) $game->id
            && $reference === $this->reviewReference($game), 'Exact reviewed operator context required.');
        $repair = app(CfbOfficialPlayerCreditRepair::class);
        if (app()->environment('testing')) {
            $this->need($repair->isSynthetic($game), 'Operator tests require a verified owned fixture.');
        } else {
            $this->need(app()->environment('production') && app(CfbPlayerCreditSourceAdmission::class)->reviewed($game)
                && is_string(config('app.code_version')) && preg_match('/\A[a-f0-9]{40}\z/', config('app.code_version')) === 1, 'Reviewed production source policy and exact code provenance required.');
        }

        return $repair->executionTarget($game, $stage === 'player' ? CfbOfficialPlayerCreditRepair::VERSION : CfbPlayerCreditTeamAdmission::VERSION);
    }

    public function footprint(Game $game, string $stage, string $state): array
    {
        $retained = $state === 'already_applied';
        $player = $stage === 'player';

        return ['player_stat_fields_max' => $retained || ! $player ? 0 : 5, 'player_stat_rows_max' => $retained || ! $player ? 0 : count(array_unique(array_column(config('cfb_player_credit_corrections.cases.'.$game->espn_event_id.'.operations'), 0))),
            'team_stat_rows' => 0, 'game_rows' => 0, 'deleted_player_rows' => 0, 'provenance_sources_max' => $retained ? 0 : ($player ? 3 : 1), 'import_links_max' => $retained ? 0 : 1,
            'assessment_checks_max' => $retained ? 0 : 1, 'assessment_receipts_max' => $retained ? 0 : 2, 'retained_objects_max' => $retained ? 0 : ($player ? 3 : 1), 'raw_boxscore_acceptance' => false];
    }

    public function rawHash(Game $game): string
    {
        $head = app(Inspection::class)->rawHead($game);
        $this->need($head !== null && $head->raw_validator_version === CfbGameDataValidator::VERSION, 'Supported current observed raw head required.');

        return GameDataCheck::on($game->getConnectionName())->whereKey($head->game_data_check_id)->value('source_hash');
    }

    public function reviewReference(Game $game): string
    {
        $value = config('cfb_player_credit_source_admission.cases.'.$game->espn_event_id.'.review_reference');
        $this->need(is_string($value) && $value !== '', 'Reviewed exact operator case required.');

        return $value;
    }

    private function keys(array $value, array $expected): void
    {
        $keys = array_keys($value);
        sort($keys);
        sort($expected);
        $this->need($keys === $expected, 'Unknown or missing operator plan keys.');
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    }
}
