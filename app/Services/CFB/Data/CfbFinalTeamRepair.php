<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\SourceAssessmentRevision;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Exact7045 prerequisite only. Team facts, never raw/player/game/approval acceptance. */
final class CfbFinalTeamRepair
{
    public const COMPONENT = 'team_repair';

    public const VERSION = 'credit-team-repair-v2';

    public const PLAN = 'cfb-final-team-repair-operator-plan-v2';

    public function __construct(private readonly CfbTeamStatObservation $observation, private readonly Inspection $inspection,
        private readonly CfbOfficialPlayerCreditRepair $evidence, private readonly CanonicalPayloadHasher $hasher, private readonly CfbTeamSourceEquivalence $equivalence) {}

    public function inspect(Game $game, string $reference): array
    {
        $spec = $this->context($game, $reference);
        if ($proof = $this->currentProof($game)) {
            $this->need($proof['execution_target_matches'], 'Team repair execution reattachment requires separate review.');

            return $this->plan($game, $spec, $proof['document'], $proof['fingerprint'], $proof['execution_fingerprint'], 'already_applied', $proof['current_equivalence']);
        }
        $this->unapplied($game);
        $source = $this->observation->observe($game, $this->head($game));
        $source = $this->source($game, $source, $spec);
        $before = $source['team_cohort'];
        $after = $before;
        $operations = [];
        foreach ($before as $index => $row) {
            foreach (CfbPlayerCreditTeamAdmission::MAP as $field => $key) {
                $old = $row[$field];
                $observed = $source['projection'][$row['team_id']][$field];
                if ($old === null ? $observed === null : $observed !== null && (string) $old === (string) $observed) {
                    continue;
                }
                $approved = collect($spec['operations'])->first(fn ($op) => $op['team_id'] === (int) $row['team_id'] && $op['field'] === $field);
                $this->need($observed !== null && $approved !== null && $approved['before'] === $old && $approved['after'] === $observed, 'Unreviewed/missing team observation or changed scalar preimage.');
                $operations[] = ['team_id' => (int) $row['team_id'], 'field' => $field, 'before' => $old, 'after' => $observed];
                $after[$index][$field] = $observed;
            }
        }
        $this->need($this->hasher->hash($operations) === $this->hasher->hash($spec['operations']) && count($operations) === 30, 'Exact30 source-derived changes required.');
        $preserved = $this->preserved($game);
        $document = ['schema' => 'cfb-final-team-repair-v2', 'policy_sha256' => $this->hasher->hash($spec), 'context' => $game->getRawOriginal(),
            'source' => $source, 'before_team_cohort' => $before, 'after_team_cohort' => $after, 'operations' => $operations, 'preserved' => $preserved,
            'authority' => 'effective_team_fields_only_before_player_repair', 'before_values' => 'stored_projection_not_asserted_historical_provider_observations'];
        $this->need(strlen($this->hasher->encode($document)) <= 5242880, 'Bounded team decision required.');
        $again = $this->source($game, $this->observation->observe($game->fresh(), $this->head($game)), $spec);
        $this->need($source === $again && $preserved === $this->preserved($game) && $document['context'] === $game->fresh()->getRawOriginal(), 'Team inspection changed while reading.');
        $decision = $this->hasher->hash($document);
        $target = $this->evidence->executionTarget($game, self::VERSION);

        return $this->plan($game, $spec, $document, $decision, $this->hasher->hash(['decision_sha256' => $decision, 'execution_target' => $target]), 'inspect_only');
    }

    public function applyForOperator(Game $game, array $plan, string $fingerprint): array
    {
        $spec = $this->context($game, $plan['review_reference'] ?? '');
        $keys = array_keys($plan);
        sort($keys);
        $expected = ['schema', 'game_id', 'event_id', 'review_reference', 'fingerprint', 'decision_fingerprint', 'execution_target', 'source_pins', 'delta', 'counts', 'footprint', 'state', 'current_readback'];
        sort($expected);
        $this->need($keys === $expected && $plan['schema'] === self::PLAN && $plan['game_id'] === 7045 && $plan['event_id'] === '401874049', 'Unknown team operator plan keys/owner.');
        $target = $this->evidence->executionTarget($game, self::VERSION);
        $this->need($this->hasher->hash($plan['execution_target']) === $this->hasher->hash($target) && $fingerprint === $plan['fingerprint']
            && $fingerprint === $this->hasher->hash(['decision_sha256' => $plan['decision_fingerprint'], 'execution_target' => $target]), 'Team target/code/fingerprint differs.');
        $this->need($game->getConnection()->transactionLevel() === 0 && ! $game->getConnection()->getPdo()->inTransaction(), 'Team repair must own outer transaction.');
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        $this->need($connection->getReadPdo() === $pdo, 'Team operator requires one PDO.');
        $fresh = $this->inspect($game, $plan['review_reference']);
        // Retry may consume the original fresh-plan footprint, but can never write again.
        if ($fresh['state'] === 'already_applied') {
            $retry = $fresh;
            if ($plan['state'] === 'inspect_only') {
                $this->need($fresh['current_readback']['current_observation'] === $fresh['source_pins']['executed_observation'], 'Original team plan head changed; fresh readback required.');
                $retry['current_readback'] = null;
                $retry['state'] = 'inspect_only';
                foreach (['team_rows_max' => 2, 'team_fields_max' => 30, 'source_objects_max' => 1, 'import_links_max' => 1, 'checks_max' => 1, 'receipts_max' => 2] as $key => $value) {
                    $retry['footprint'][$key] = $value;
                }
            }
            $this->need($this->hasher->hash($retry) === $this->hasher->hash($plan), 'Team retry differs.');

            return ['outcome' => 'qualified_retained', 'rows_written' => 0, 'fields_written' => 0, 'fingerprint' => $fingerprint, 'raw_boxscore_acceptance_changed' => false];
        }
        $this->need($this->hasher->hash($fresh) === $this->hasher->hash($plan), 'Reviewed full team plan differs.');
        $this->need($game->getConnection()->transactionLevel() === 0 && ! $game->getConnection()->getPdo()->inTransaction(), 'Team repair must own outer transaction.');
        $document = $this->decision($game, $spec);
        $rawProposal = ['raw_check_id' => $document['source']['raw']['check_id'], 'operations' => []];
        $rawBefore = $this->evidence->evidenceSnapshot($game, $rawProposal, $rawProposal['raw_check_id'], null, null);
        $roleBefore = $this->equivalence->capture($game, [$spec['reviewed_reference']['check_id'], $rawProposal['raw_check_id']]);
        $this->need($this->hasher->hash($document) === $plan['decision_fingerprint'], 'Team decision changed before staging.');
        $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $path = 'cfb/sources/7045/team_repair/'.hash('sha256', $json).'.json';
        $disk = Storage::disk(config('cfb.data.source_disk', 'local'));
        if (! $disk->exists($path)) {
            $this->need($disk->put($path, $json), 'Team candidate retention failed.');
        }$this->need($disk->get($path) === $json, 'Existing team candidate differs.');
        try {
            $result = $connection->transaction(function () use ($game, $plan, $fingerprint, $document, $rawProposal, $rawBefore, $roleBefore, $connection, $pdo) {
                $this->need($game->getConnection() === $connection && $connection->getPdo() === $pdo && $connection->getReadPdo() === $pdo && $pdo->inTransaction() && $connection->transactionLevel() === 1, 'Physical team transaction entry differs.');
                $locked = Game::on($game->getConnectionName())->whereKey(7045)->lockForUpdate()->firstOrFail();
                $locked->getConnection()->table('cfb_team_stats')->where('game_id', 7045)->orderBy('id')->limit(3)->lockForUpdate()->get();
                $this->need($this->inspect($locked, $plan['review_reference'])['fingerprint'] === $fingerprint, 'Locked team preimage/source drift.');
                $this->need($connection->getPdo() === $pdo && $connection->getReadPdo() === $pdo && $pdo->inTransaction() && $connection->transactionLevel() === 1, 'Physical team transaction prewrite differs.');
                foreach ($document['operations'] as $op) {
                    $this->need($connection->getPdo() === $pdo && $connection->getReadPdo() === $pdo && $pdo->inTransaction() && $connection->transactionLevel() === 1, 'Physical team transaction write owner differs.');
                    $row = collect($document['before_team_cohort'])->firstWhere('team_id', $op['team_id']);
                    $count = $locked->getConnection()->table('cfb_team_stats')->where('id', $row['id'])->where('game_id', 7045)->where('team_id', $op['team_id'])->where($op['field'], $op['before'])->update([$op['field'] => $op['after']]);
                    $this->need($connection->getPdo() === $pdo && $connection->getReadPdo() === $pdo && $pdo->inTransaction() && $connection->transactionLevel() === 1, 'Physical team transaction write owner differs.');
                    $this->need($count === 1, 'Exact team field CAS failed.');
                }
                $this->need($this->inspection->teamCohort($locked) === $document['after_team_cohort'] && $this->preserved($locked) === $document['preserved'], 'Team repair unowned cohort drift.');
                $check = app(CfbSourceRevision::class)->record($locked, self::COMPONENT, $document, ['state' => 'complete', 'discrepancies' => [],
                    'evidence' => ['decision_sha256' => $plan['decision_fingerprint'], 'execution_target' => $plan['execution_target'], 'execution_fingerprint' => $fingerprint]], provider: 'espn', validatorVersion: self::VERSION);
                $check->update(['accepted_at' => now()]);
                $proposal = ['raw_check_id' => $document['source']['raw']['check_id'], 'operations' => []];
                $snapshot = $this->evidence->evidenceSnapshot($locked, $proposal, $check->id, null, null);
                $roleFinal = $this->equivalence->capture($locked, [$document['source']['equivalence']['reviewed_reference']['check_id'], $rawProposal['raw_check_id'], $check->id]);
                $proof = $this->currentProof($locked);
                $this->need($proof !== null && $proof['execution_fingerprint'] === $fingerprint, 'Team repair immutable proof failed.');
                $this->evidence->sealEvidence($locked, $proposal, $check->id, null, null, $snapshot);
                $this->equivalence->seal($locked, $roleFinal);
                $this->rawSeal($locked, $document, true);
                $this->need($this->equivalence->capture($locked, [$document['source']['equivalence']['reviewed_reference']['check_id'], $rawProposal['raw_check_id']]) === $roleBefore, 'Raw reference/current source preimages changed.');
                $this->need($this->evidence->evidenceSnapshot($locked, $rawProposal, $rawProposal['raw_check_id'], null, null) === $rawBefore, 'Raw source/provenance preimage changed.');
                $this->need($connection->getPdo() === $pdo && $connection->getReadPdo() === $pdo && $pdo->inTransaction() && $connection->transactionLevel() === 1, 'Physical team transaction postimage differs.');

                return ['outcome' => 'applied', 'rows_written' => 2, 'fields_written' => 30, 'receipt_id' => $proof['receipt_id'], 'fingerprint' => $fingerprint, 'raw_boxscore_acceptance_changed' => false];
            });
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($connection->getRawPdo() !== $pdo || ($connection->getRawReadPdo() !== null && $connection->getRawReadPdo() !== $pdo)) {
                // A replaced owner is not a connection on which this operation may resume.
                $connection->disconnect();
            }
            throw $exception;
        }
        $proof = $this->currentProof($game->fresh());
        $this->need($proof !== null && $proof['execution_fingerprint'] === $fingerprint, 'Committed team repair requires readback before retry.');

        return [...$result, 'readback' => 'committed_team_repair_verified', 'next' => 'fresh_player_repair_plan_then_team_admission'];
    }

    public function currentProof(Game $game, ?CarbonInterface $asOf = null): ?array
    {
        try {
            $spec = config('cfb_team_repairs.'.$game->espn_event_id);
            if (! is_array($spec) || (int) $game->id !== 7045) {
                return null;
            }
            $origin = SourceAssessmentRevision::on($game->getConnectionName())->select('cfb_source_assessment_revisions.*')->join('cfb_game_data_checks as k', 'k.id', '=', 'cfb_source_assessment_revisions.game_data_check_id')
                ->where('k.game_id', 7045)->where('k.component', self::COMPONENT)->where('evidence_kind', 'observed_assessment')->orderByDesc('cfb_source_assessment_revisions.id')->first();
            if ($origin === null) {
                return null;
            }
            $verified = $this->evidence->verifiedDeclaration($game, $origin, self::COMPONENT, self::VERSION, $asOf, provider: 'espn');
            $doc = $verified['document'];
            $check = $verified['check'];
            $proposal = ['raw_check_id' => $doc['source']['raw']['check_id'], 'operations' => []];
            $snapshot = $this->evidence->evidenceSnapshot($game, $proposal, $check->id, null, null);
            $this->evidence->verifyCapturedAssessment($snapshot, $verified);
            $this->need($doc['schema'] === 'cfb-final-team-repair-v2' && $doc['policy_sha256'] === $this->hasher->hash($spec) && $doc['operations'] === $spec['operations'], 'Team repair policy differs.');
            $currentHead = $this->equivalence->head($game);
            $teamSnapshot = $this->equivalence->capture($game, [$spec['reviewed_reference']['check_id'], $doc['source']['equivalence']['current_observation']['check_id'], $currentHead['game_data_check_id'], $check->id]);
            $this->equivalence->verifyRecorded($game, $doc['source']['equivalence']['current_observation'], $asOf);
            $now = $this->observation->observe($game, $this->head($game));
            $now = $this->source($game, $now, $spec, $asOf);
            $this->need($now['raw_head_receipt_id'] === (int) $currentHead['id'], 'Read source head changed.');
            $this->need($now['equivalence']['reviewed_reference'] === $doc['source']['equivalence']['reviewed_reference']
                && $now['projection'] === $doc['source']['projection'] && $now['team_cohort'] === $doc['after_team_cohort']
                && CfbOfficialPlayerCreditRepair::semanticContext($game->fresh()->getRawOriginal()) === CfbOfficialPlayerCreditRepair::semanticContext($doc['context']), 'Current team facts differ.');
            $decision = $this->hasher->hash($doc);
            $target = data_get($check->evidence, 'execution_target');
            $fp = data_get($check->evidence, 'execution_fingerprint');
            $this->need(data_get($check->evidence, 'decision_sha256') === $decision && is_array($target) && $fp === $this->hasher->hash(['decision_sha256' => $decision, 'execution_target' => $target]), 'Team execution attachment differs.');
            $targetMatches = $this->hasher->hash($target) === $this->hasher->hash($this->evidence->executionTarget($game, self::VERSION));
            $this->evidence->sealEvidence($game, $proposal, $check->id, null, null, $snapshot);
            $this->equivalence->seal($game, $teamSnapshot);
            $this->rawSeal($game, $doc, false, $now['raw_head_receipt_id']);

            return ['fingerprint' => $decision, 'execution_fingerprint' => $fp, 'execution_target_matches' => $targetMatches,
                'receipt_id' => $verified['head']->id, 'document' => $doc, 'current_equivalence' => $now['equivalence']];
        } catch (\Throwable) {
            return null;
        }
    }

    private function decision(Game $game, array $spec): array
    {
        // Inspector and writer build exactly the same immutable document, without generated registration IDs or query time.
        $plan = $this->inspect($game, $spec['review_reference']);
        $this->need($plan['state'] === 'inspect_only', 'Fresh unapplied team decision required.');
        $source = $this->source($game, $this->observation->observe($game, $this->head($game)), $spec);
        $before = $source['team_cohort'];
        $after = $before;
        foreach ($spec['operations'] as $op) {
            foreach ($after as &$row) {
                if ((int) $row['team_id'] === $op['team_id']) {
                    $row[$op['field']] = $op['after'];
                }
            }unset($row);
        }

        return ['schema' => 'cfb-final-team-repair-v2', 'policy_sha256' => $this->hasher->hash($spec), 'context' => $game->getRawOriginal(), 'source' => $source,
            'before_team_cohort' => $before, 'after_team_cohort' => $after, 'operations' => $spec['operations'], 'preserved' => $this->preserved($game),
            'authority' => 'effective_team_fields_only_before_player_repair', 'before_values' => 'stored_projection_not_asserted_historical_provider_observations'];
    }

    private function plan(Game $game, array $spec, array $doc, string $decision, string $fp, string $state, ?array $currentReadback = null): array
    {
        return ['schema' => self::PLAN, 'game_id' => 7045, 'event_id' => '401874049', 'review_reference' => $spec['review_reference'], 'decision_fingerprint' => $decision, 'fingerprint' => $fp,
            'execution_target' => $this->evidence->executionTarget($game, self::VERSION), 'source_pins' => ['reviewed_reference' => $doc['source']['equivalence']['reviewed_reference'], 'executed_observation' => $doc['source']['equivalence']['current_observation'], 'schema' => CfbTeamSourceEquivalence::SCHEMA],
            'current_readback' => $currentReadback === null ? null : ['scope' => 'ephemeral_read_only_not_execution_reattachment',
                'binding_sha256' => $this->hasher->hash(['executed_fingerprint' => $fp, 'current_equivalence' => $currentReadback, 'team_cohort' => $doc['after_team_cohort']]), ...$currentReadback],
            'delta' => $spec['operations'], 'counts' => ['team_rows' => 2, 'player_rows' => count($doc['preserved']['players'])], 'state' => $state,
            'footprint' => ['team_rows_max' => $state === 'already_applied' ? 0 : 2, 'team_fields_max' => $state === 'already_applied' ? 0 : 30, 'other_business_rows' => 0,
                'source_objects_max' => $state === 'already_applied' ? 0 : 1, 'import_links_max' => $state === 'already_applied' ? 0 : 1, 'checks_max' => $state === 'already_applied' ? 0 : 1, 'receipts_max' => $state === 'already_applied' ? 0 : 2, 'raw_acceptance_changed' => false]];
    }

    private function context(Game $game, string $ref): array
    {
        $spec = config('cfb_team_repairs.'.$game->espn_event_id);
        $this->need(PHP_SAPI === 'cli' && app()->runningInConsole() && is_array($spec), 'Exact console team case required.');
        foreach (['game_id' => 'id', 'event_id' => 'espn_event_id', 'season' => 'season', 'home_team_id' => 'home_team_id', 'away_team_id' => 'away_team_id', 'home_score' => 'home_score', 'away_score' => 'away_score'] as $key => $field) {
            $this->need((string) $game->{$field} === (string) $spec[$key], 'Team case owner differs.');
        }
        $this->need($game->status === 'STATUS_FINAL' && $ref === $spec['review_reference'], 'Reviewed final team reference required.');
        $this->need(app()->environment('testing') ? $this->evidence->isSynthetic($game) : (app()->environment('production') && preg_match('/\A[a-f0-9]{40}\z/', (string) config('app.code_version')) === 1), 'Verified operator target required.');

        return $spec;
    }

    private function unapplied(Game $game): void
    {
        $this->need(! GameDataCheck::on($game->getConnectionName())->where('game_id', 7045)->whereIn('component', [self::COMPONENT, CfbOfficialPlayerCreditRepair::COMPONENT, CfbPlayerCreditTeamAdmission::COMPONENT])->exists(), 'Team prerequisite must precede any player/team decision; unknown history needs review.');
    }

    private function head(Game $game): int
    {
        $head = $this->inspection->rawHead($game);
        $this->need($head !== null && $head->raw_validator_version === CfbGameDataValidator::VERSION, 'Supported current raw head required.');

        return $head->game_data_check_id;
    }

    private function source(Game $game, array $source, array $spec, ?CarbonInterface $asOf = null): array
    {
        $this->need(($spec['contract'] ?? null) === CfbTeamSourceEquivalence::SCHEMA
            && $spec['source_sha256'] === $spec['reviewed_reference']['sha256'] && $spec['source_bytes'] === $spec['reviewed_reference']['bytes'], 'Versioned reviewed team reference required.');
        $equivalence = $this->equivalence->qualify($game, $spec, $asOf);
        $current = $equivalence['current_observation'];
        $this->need($source['raw']['check_id'] === $current['check_id'] && $source['raw']['receipt_id'] === $current['receipt_id']
            && $source['raw']['source_sha256'] === $current['sha256'] && $source['raw']['context_sha256'] === $current['context_sha256']
            && $source['raw_head_receipt_id'] === $equivalence['raw_head_receipt_id'] && $source['projection'] === $current['projection'], 'Current role binding differs.');

        return [...$source, 'equivalence' => $equivalence];
    }

    private function preserved(Game $game): array
    {
        $out = ['players' => $this->inspection->cohort($game)];
        foreach (['plays' => ['cfb_plays', 1000], 'predictions' => ['cfb_predictions', 100]] as $key => [$table,$cap]) {
            $out[$key] = $game->getConnection()->table($table)->where('game_id', 7045)->orderBy('id')->limit($cap + 1)->get()->map(fn ($row) => (array) $row)->all();
            $this->need(count($out[$key]) <= $cap, 'Preserved scope exceeds bound.');
        }
        $this->need(strlen($this->hasher->encode($out)) <= 4194304, 'Preserved bytes exceed bound.');

        return $out;
    }

    private function rawSeal(Game $game, array $doc, bool $duringApply, ?int $currentHead = null): void
    {
        $pdo = $game->getConnection()->getPdo();
        $this->need($game->getConnection()->getReadPdo() === $pdo, 'Team seal PDO differs.');
        $read = static function (string $sql, array $args) use ($pdo): array {
            $q = $pdo->prepare($sql);
            $q->execute($args);

            return $q->fetchAll(\PDO::FETCH_ASSOC);
        };
        $actual = $read('SELECT * FROM cfb_games WHERE id=?', [7045]);
        $this->need(count($actual) === 1 && ($duringApply ? $actual[0] === $doc['context'] : CfbOfficialPlayerCreditRepair::semanticContext($actual[0]) === CfbOfficialPlayerCreditRepair::semanticContext($doc['context'])), 'Raw Game seal differs.');
        $this->need($read('SELECT * FROM cfb_team_stats WHERE game_id=? ORDER BY team_id LIMIT 3', [7045]) === $doc['after_team_cohort'], 'Raw full team postimage differs.');
        $teams = $read('SELECT id,espn_id FROM cfb_teams WHERE id IN (?,?) ORDER BY id', [114, 547]);
        $this->need($teams === [['id' => 114, 'espn_id' => '167'], ['id' => 547, 'espn_id' => '2449']], 'Raw team provider identity differs.');
        $head = $read("SELECT r.id FROM cfb_source_assessment_revisions r JOIN cfb_game_data_checks c ON c.id=r.game_data_check_id WHERE c.game_id=? AND c.component='boxscore' AND r.evidence_kind='observed_assessment' ORDER BY r.id DESC LIMIT 1", [7045]);
        $this->need(count($head) === 1 && (int) $head[0]['id'] === ($currentHead ?? $doc['source']['raw_head_receipt_id']), 'Raw team source head differs.');
        if ($duringApply) {
            $players = [];
            foreach ($read('SELECT * FROM cfb_player_stats WHERE game_id=? ORDER BY player_id LIMIT 501', [7045]) as $row) {
                $row['team_id'] = (int) $row['team_id'];
                $players[$row['player_id']] = $row;
            }
            $this->need($players === $doc['preserved']['players'], 'Unowned player postimage differs.');
            foreach (['plays' => ['cfb_plays', 1001], 'predictions' => ['cfb_predictions', 101]] as $key => [$table, $bound]) {
                $this->need($read('SELECT * FROM '.$table.' WHERE game_id=? ORDER BY id LIMIT '.$bound, [7045]) === $doc['preserved'][$key], 'Unowned business scope differs.');
            }
        }
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    }
}
