<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Player;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\SourceAssessmentRevision;
use App\Models\CFB\Team;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Effective declaration, never an ESPN boxscore. Production application is deliberately unavailable. */
final class CfbOfficialPlayerCreditRepair
{
    public const VERSION = 'player-credit-v1';

    public const COMPONENT = 'player_credit';

    public const BLOCK = 'CONSUMER_AND_NATIVE_QUALIFICATION_REQUIRED';

    public function __construct(private readonly Inspection $inspection, private readonly CanonicalPayloadHasher $hasher) {}

    public function inspect(Game $game, array $proposal, ?array $primaryCandidate = null, ?array $correspondenceCandidate = null): array
    {
        $spec = config('cfb_player_credit_corrections.cases.'.$game->espn_event_id);
        $this->need(is_array($spec) && $spec['game_id'] === (int) $game->id && $spec['case'] === ($proposal['case'] ?? null)
            && $spec['packet_sha256'] === ($proposal['packet_sha256'] ?? null) && $spec['official_sha256'] === ($proposal['official_sha256'] ?? null), 'Reviewed evidence pins differ.');
        $this->assertOperations($proposal, $spec);
        $result = $this->inspection->inspect($game, $proposal, $primaryCandidate);
        $plan = $result['plan'];
        // Public-source identity and full target/cohort identity are separate declarations.
        $admission = app(CfbPlayerCreditSourceAdmission::class);
        $sourceAdmission = $admission->reviewed($game) ? $admission->verify($game, $proposal) : null;
        $this->need($sourceAdmission !== null || $this->isSynthetic($game), 'Reviewed production source admission required.');
        $correspondence = ($sourceAdmission !== null || $correspondenceCandidate !== null) ? app(CfbPlayerCreditCorrespondence::class)->inspect($game, $correspondenceCandidate) : null;
        $document = ['correspondence' => $correspondence['document'] ?? null, 'source_admission' => $sourceAdmission, 'schema' => 'cfb-effective-player-credit-v1', 'policy_sha256' => $this->hasher->hash($spec),
            'proposal' => [...$proposal, 'official_source_file_id' => null], 'inspection' => $plan, 'inspection_sha256' => $result['fingerprint'],
            'raw_layer' => 'unchanged_espn_observations', 'effective_layer' => 'independently_reviewed_field_decision',
            'authority_limit' => self::BLOCK];

        return ['outcome' => 'inspect_only', 'apply_enabled' => false, 'decision_fingerprint' => $this->hasher->hash($document), 'execution_target' => $target = $this->executionTarget($game), 'fingerprint' => $this->hasher->hash(['decision_sha256' => $this->hasher->hash($document), 'execution_target' => $target]), 'document' => $document, 'primary_registration' => $result['primary_registration'], 'correspondence_registration' => $correspondence['registration'] ?? null];
    }

    public function apply(Game $game, array $proposal, string $fingerprint): never
    {
        throw new RuntimeException(self::BLOCK);
    }

    /** Explicit CLI-only production capability; ordinary apply/API/scheduled entry remains disabled. */
    public function applyForOperator(Game $game, array $proposal, array $plan, ?array $primaryCandidate = null, ?array $correspondenceCandidate = null): array
    {
        app(CfbPlayerCreditOperatorBoundary::class)->assert($game, 'player', $plan);

        return $this->applyDecision($game, $proposal, $plan['fingerprint'], $primaryCandidate, $correspondenceCandidate,
            fn (Game $locked) => app(CfbPlayerCreditOperatorBoundary::class)->assert($locked, 'player', $plan));
    }

    /** Exercises the real atomic implementation only on a verified disposable test fixture. */
    public function qualifySyntheticApply(Game $game, array $proposal, string $fingerprint, ?array $primaryCandidate = null, ?array $correspondenceCandidate = null): array
    {
        $this->synthetic($game);

        return $this->applyDecision($game, $proposal, $fingerprint, $primaryCandidate, $correspondenceCandidate);
    }

    /** One algorithm; a future reviewed operator entry must delegate here rather than bypass test guards. */
    private function applyDecision(Game $game, array $proposal, string $fingerprint, ?array $primaryCandidate, ?array $correspondenceCandidate, ?Closure $operatorFence = null): array
    {
        $this->need($game->getConnection()->transactionLevel() === 0 && ! $game->getConnection()->getPdo()->inTransaction(), 'Effective apply must own the outer transaction.');
        if ($proof = $this->currentProof($game, allowContinuity: false)) {
            $this->need($proof['execution_target_matches'] && hash_equals($proof['execution_fingerprint'], $fingerprint) && $proof['proposal'] === [...$proposal, 'official_source_file_id' => null], 'Retry decision differs.');

            return ['outcome' => 'qualified_retained', 'rows_written' => 0, 'receipt_id' => $proof['receipt_id']];
        }
        $prepared = $this->inspect($game, $proposal, $primaryCandidate, $correspondenceCandidate);
        $this->need(hash_equals($prepared['fingerprint'], $fingerprint), 'Reviewed whole-cohort preimage differs.');
        $document = $prepared['document'];
        $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $this->need(strlen($json) <= 5242880, 'Effective declaration exceeds bound.');
        $hash = hash('sha256', $json);
        $path = "cfb/sources/{$game->id}/player_credit/{$hash}.json";
        $disk = Storage::disk(config('cfb.data.source_disk', 'local'));
        // Candidate IO precedes SQL. A surviving orphan is not an application receipt.
        if (! $disk->exists($path)) {
            $this->need($disk->put($path, $json), 'Candidate retention failed.');
        }
        $this->need($disk->get($path) === $json, 'Existing candidate bytes differ.');

        $primaryPath = 'cfb/official/player-credit/'.$proposal['official_sha256'].'.pdf';
        if ($primaryCandidate !== null) {
            if (! $disk->exists($primaryPath)) {
                $this->need($disk->put($primaryPath, $primaryCandidate['bytes']), 'Primary candidate retention failed.');
            }
            $this->need($disk->get($primaryPath) === $primaryCandidate['bytes'], 'Existing primary candidate differs.');
        }

        $correspondencePath = 'cfb/player-credit/correspondence/'.($document['correspondence']['source_sha256'] ?? 'unused').'.json';
        if ($correspondenceCandidate !== null) {
            if (! $disk->exists($correspondencePath)) {
                $this->need($disk->put($correspondencePath, $correspondenceCandidate['bytes']), 'Correspondence retention failed.');
            }
            $this->need($disk->get($correspondencePath) === $correspondenceCandidate['bytes'], 'Existing correspondence differs.');
        }

        return $game->getConnection()->transaction(function () use ($game, $proposal, $fingerprint, $document, $primaryCandidate, $primaryPath, $correspondenceCandidate, $correspondencePath, $prepared, $operatorFence): array {
            $locked = Game::on($game->getConnectionName())->whereKey($game->id)->lockForUpdate()->firstOrFail();
            $operatorFence?->__invoke($locked);
            PlayerStat::on($game->getConnectionName())->where('game_id', $game->id)->orderBy('id')->limit(501)->lockForUpdate()->get();
            $this->need($this->inspect($locked, $proposal, $primaryCandidate, $correspondenceCandidate)['fingerprint'] === $fingerprint, 'Locked source/context/cohort drift.');
            $primaryId = $proposal['official_source_file_id'];
            if ($primaryCandidate !== null) {
                $file = ProviderSourceFile::on($game->getConnectionName())->firstOrCreate(['provider' => 'school_official', 'dataset' => 'cfb_gamebook', 'sha256' => $proposal['official_sha256']],
                    ['disk' => config('cfb.data.source_disk', 'local'), 'object_key' => $primaryPath, 'uri' => config('cfb.data.source_disk', 'local').':'.$primaryPath,
                        'original_filename' => 'gamebook.pdf', 'content_type' => 'application/pdf', 'size_bytes' => strlen($primaryCandidate['bytes']),
                        'metadata' => ['game_id' => $game->id, 'publication_url' => $primaryCandidate['url']]]);
                $this->need($this->inspection->body($file) === $primaryCandidate['bytes'] && (int) data_get($file->metadata, 'game_id') === (int) $game->id, 'Registered primary candidate differs.');
                $primaryId = $file->id;
            }
            $correspondenceId = null;
            if ($document['correspondence'] !== null) {
                if ($correspondenceCandidate !== null) {
                    ProviderSourceFile::on($game->getConnectionName())->firstOrCreate(['provider' => 'espn', 'dataset' => 'cfb_plays', 'sha256' => $document['correspondence']['source_sha256']],
                        ['disk' => config('cfb.data.source_disk', 'local'), 'object_key' => $correspondencePath, 'uri' => config('cfb.data.source_disk', 'local').':'.$correspondencePath,
                            'original_filename' => 'correspondence.json', 'content_type' => 'application/json', 'size_bytes' => strlen($correspondenceCandidate['bytes']),
                            'metadata' => ['game_id' => $game->id, 'publication_url' => $correspondenceCandidate['url']]]);
                }
                $registeredCorrespondence = app(CfbPlayerCreditCorrespondence::class)->inspect($locked);
                $this->need($registeredCorrespondence['document'] === $document['correspondence'], 'Registered correspondence differs.');
                $correspondenceId = $registeredCorrespondence['registration']['source_file_id'];
            }
            foreach ($proposal['operations'] as $operation) {
                $affected = $locked->getConnection()->table('cfb_player_stats')->where('game_id', $game->id)->where('player_id', $operation['player_id'])
                    ->where($operation['field'], $operation['before'])->update([$operation['field'] => $operation['after']]);
                $this->need($affected === 1, 'Exact field CAS failed.');
            }
            $this->need($this->inspection->cohort($locked) === $document['inspection']['proposed_cohort']
                && $this->inspection->teamCohort($locked) === $document['inspection']['team_cohort'], 'Whole-cohort postimage drift.');
            $check = app(CfbSourceRevision::class)->record($locked, self::COMPONENT, $document,
                ['state' => 'complete', 'discrepancies' => [], 'evidence' => ['decision_sha256' => $prepared['decision_fingerprint'], 'execution_fingerprint' => $fingerprint, 'execution_target' => $prepared['execution_target'],
                    'official_source_file_id' => $primaryId, 'correspondence_source_file_id' => $correspondenceId, 'postimage_sha256' => $this->hasher->hash($document['inspection']['proposed_cohort']), 'effective_only' => true]],
                provider: 'school_official_espn', validatorVersion: self::VERSION);
            $check->update(['accepted_at' => now()]);
            $evidenceBefore = $this->evidenceSnapshot($locked, $proposal, $check->id, $primaryId, $correspondenceId);
            $proof = $this->currentProof($locked, allowContinuity: false);
            $this->need($proof !== null && $proof['execution_fingerprint'] === $fingerprint && $proof['execution_target_matches'], 'Atomic effective receipt did not qualify.');
            $this->rawPostconditions($locked, $document, $proof, $evidenceBefore, $check->id, $primaryId, $correspondenceId);

            return ['outcome' => 'applied', 'rows_written' => count(array_unique(array_column($proposal['operations'], 'player_id'))), 'receipt_id' => $proof['receipt_id']];
        });
    }

    /** No source writes, acceptance updates, providers or mutable-manifest authority. */
    public function currentProof(Game $game, ?CarbonInterface $asOf = null, bool $allowContinuity = true): ?array
    {
        // No reviewed production adjudication is enabled in this implementation slice.
        if (! $this->isSynthetic($game) && ! app(CfbPlayerCreditSourceAdmission::class)->reviewed($game)) {
            return null;
        }
        try {
            $game->load(['homeTeam', 'awayTeam']);
            $receipts = SourceAssessmentRevision::on($game->getConnectionName())->select('cfb_source_assessment_revisions.*')
                ->join('cfb_game_data_checks as decision', 'decision.id', '=', 'cfb_source_assessment_revisions.game_data_check_id')
                ->where('decision.game_id', $game->id)->where('decision.component', self::COMPONENT)
                ->where('evidence_kind', 'observed_assessment')->orderByDesc('cfb_source_assessment_revisions.id')->first();
            if ($receipts === null) {
                return null;
            }
            $verified = $this->verifiedDeclaration($game, $receipts, self::COMPONENT, self::VERSION, $asOf);
            $check = $verified['check'];
            $head = $verified['head'];
            $document = $verified['document'];
            $proposal = $document['proposal'];
            $readEvidence = $this->evidenceSnapshot($game, $proposal, $check->id, data_get($check->evidence, 'official_source_file_id'), data_get($check->evidence, 'correspondence_source_file_id'));
            $this->verifyCapturedAssessment($readEvidence, $verified);
            $spec = config('cfb_player_credit_corrections.cases.'.$game->espn_event_id);
            $this->need($document['schema'] === 'cfb-effective-player-credit-v1' && $document['policy_sha256'] === $this->hasher->hash($spec)
                && $proposal['case'] === $spec['case'] && $proposal['packet_sha256'] === $spec['packet_sha256']
                && $proposal['official_sha256'] === $spec['official_sha256'], 'Effective policy/pins differ.');
            $this->assertOperations($proposal, $spec);
            $admission = app(CfbPlayerCreditSourceAdmission::class);
            if (! $this->isSynthetic($game) || $admission->reviewed($game)) {
                $this->need(($document['source_admission'] ?? null) === $admission->verify($game, $proposal), 'Effective source admission policy changed.');
            }
            if (($document['source_admission'] ?? null) !== null) {
                $correspondence = app(CfbPlayerCreditCorrespondence::class)->inspect($game);
                $this->need($document['correspondence'] === $correspondence['document'] && data_get($check->evidence, 'correspondence_source_file_id') === $correspondence['registration']['source_file_id'], 'Applied correspondence evidence differs.');
            }
            $bindings = $this->bindings($game, $proposal);
            $plan = $document['inspection'];
            $this->need($document['inspection_sha256'] === $this->hasher->hash($plan) && self::semanticContext($plan['context']) === self::semanticContext($game->fresh()->getRawOriginal())
                && $plan['proposed_cohort'] === $this->inspection->cohort($game) && $plan['team_cohort'] === $this->inspection->teamCohort($game), 'Effective target/cohort drift.');
            $rawHead = $this->inspection->rawHead($game);
            $this->need($rawHead !== null && $rawHead->raw_validator_version === CfbGameDataValidator::VERSION, 'Global raw source head changed.');
            $continuity = null;
            if ($rawHead->id !== $plan['current_raw_head_receipt_id']) {
                $this->need($allowContinuity, 'Write admission requires its exact original raw head.');
                $continuity = app(CfbPlayerCreditEditorialContinuity::class)->inspect($game, $proposal['raw_check_id'], $plan['current_raw_head_receipt_id'], $asOf);
                $this->need($continuity['proof']['anchor'] === $plan['raw'], 'Immutable player raw descriptor differs.');
            }
            $this->inspection->check($game, $proposal['raw_check_id']);
            foreach (array_unique(array_column($proposal['operations'], 'superseded_check_id')) as $id) {
                $this->inspection->originalCheck($game, $id);
            }
            $primary = ProviderSourceFile::on($game->getConnectionName())->findOrFail(data_get($check->evidence, 'official_source_file_id'));
            $this->need($primary->provider === 'school_official' && $primary->dataset === 'cfb_gamebook'
                && $primary->sha256 === $spec['official_sha256'] && (int) data_get($primary->metadata, 'game_id') === (int) $game->id
                && str_starts_with($this->inspection->body($primary), '%PDF-'), 'Primary evidence differs.');
            $fingerprint = $this->hasher->hash($document);
            $this->need(data_get($check->evidence, 'decision_sha256') === $fingerprint, 'Decision identity differs.');

            $this->need($this->inspection->rawHead($game)?->id === $rawHead->id
                && $plan['proposed_cohort'] === $this->inspection->cohort($game) && self::semanticContext($plan['context']) === self::semanticContext($game->fresh()->getRawOriginal()) && $bindings === $this->bindings($game, $proposal), 'Effective proof changed while reading.');

            $this->sealEvidence($game, $proposal, $check->id, data_get($check->evidence, 'official_source_file_id'), data_get($check->evidence, 'correspondence_source_file_id'), $readEvidence);
            if ($continuity !== null) {
                app(CfbPlayerCreditEditorialContinuity::class)->seal($game, $continuity);
                $this->need($this->evidenceSnapshot($game, $proposal, $check->id, data_get($check->evidence, 'official_source_file_id'), data_get($check->evidence, 'correspondence_source_file_id')) === $readEvidence, 'Effective evidence changed during continuity body IO.');
                app(CfbPlayerCreditEditorialContinuity::class)->sealMetadata($game, $continuity);
            }
            $this->rawReadSeal($game, $plan, $bindings, $rawHead->id);

            $executionTarget = data_get($check->evidence, 'execution_target');
            $executionFingerprint = data_get($check->evidence, 'execution_fingerprint');
            $this->need(is_array($executionTarget) && $executionFingerprint === $this->hasher->hash(['decision_sha256' => $fingerprint, 'execution_target' => $executionTarget]), 'Immutable execution attachment differs.');

            return ['execution_fingerprint' => $executionFingerprint, 'execution_target_matches' => $this->hasher->hash($executionTarget) === $this->hasher->hash($this->executionTarget($game)), 'fingerprint' => $fingerprint, 'receipt_id' => $head->id, 'proposal' => $proposal, 'fields' => $plan['fields'],
                'raw_source_sha256' => $continuity['proof']['current']['source_sha256'] ?? $plan['raw']['source_sha256'], 'source_continuity' => $continuity['proof'] ?? null, 'anchor_raw_source_sha256' => $plan['raw']['source_sha256'], 'effective_check_id' => $check->id];
        } catch (\Throwable) {
            return null;
        }
    }

    public function verifiedDeclaration(Game $game, SourceAssessmentRevision $observed, string $component, string $version, ?CarbonInterface $asOf = null, string $provider = 'school_official_espn'): array
    {
        $check = GameDataCheck::on($game->getConnectionName())->findOrFail($observed->game_data_check_id);
        $this->need((int) $check->game_id === (int) $game->id && $check->component === $component && $check->validator_version === $version && $check->state === 'complete' && $check->accepted_at !== null, 'Effective acceptance missing.');
        $chain = SourceAssessmentRevision::on($game->getConnectionName())->where('game_data_check_id', $check->id)->orderBy('revision')->limit(101)->get();
        $this->need($chain->count() <= 100, 'Effective receipt bound exceeded.');
        foreach ($chain as $index => $receipt) {
            $body = array_diff_key($receipt->attributesToArray(), array_flip(['id', 'recorded_at', 'receipt_hash']));
            $this->need($receipt->revision === $index + 1 && $receipt->receipt_hash === $this->hasher->hash($body)
                && $receipt->context_hash === $this->hasher->hash(app(CfbSourceAssessmentRecorder::class)->context($game)), 'Effective receipt altered/context changed.');
        }
        $head = $chain->last();
        $this->need($head?->evidence_kind === 'acceptance_transition'
            && data_get($head->projection_snapshot, 'accepted_at') === $check->attributesToArray()['accepted_at']
            && ($asOf === null || ($head->recorded_at->lte($asOf) && $check->accepted_at->lte($asOf))), 'Current immutable acceptance/as-of unavailable.');
        $origin = $chain->last(fn ($r) => $r->evidence_kind === 'observed_assessment');
        $projection = array_diff_key($check->attributesToArray(), array_flip(['created_at', 'updated_at']));
        $this->need($origin?->id === $observed->id && $head->assessment_hash === $origin->assessment_hash && $this->hasher->hash($head->projection_snapshot) === $this->hasher->hash($projection), 'Current immutable effective projection differs.');
        $validation = array_intersect_key($origin->projection_snapshot, array_flip(['state', 'discrepancies', 'evidence']));
        $recorder = app(CfbSourceAssessmentRecorder::class);
        $this->need($origin->assessment_hash === $recorder->assessmentHash($validation, $origin->context_snapshot, $recorder->manifestIdentity($origin->manifest_snapshot))
            && $recorder->projectionMatches($check, $validation), 'Effective assessment mismatch.');
        $file = ProviderSourceFile::on($game->getConnectionName())->findOrFail($origin->manifest_snapshot['provider_source_file_id']);
        $this->need($file->provider === $provider && $file->dataset === 'cfb_'.$component && $file->content_type === 'application/json'
            && $file->sha256 === $check->source_hash && $file->object_key === $check->source_path
            && (int) data_get($file->metadata, 'game_id') === (int) $game->id
            && $origin->manifest_snapshot['provider'] === $file->provider && $origin->manifest_snapshot['dataset'] === $file->dataset, 'Effective source identity differs.');
        $document = json_decode($this->inspection->body($file), true, 128, JSON_THROW_ON_ERROR);

        return ['check' => $check, 'document' => $document, 'head' => $head, 'check_raw' => $check->getRawOriginal(), 'chain_raw' => $chain->map(fn ($r) => $r->getRawOriginal())->all(), 'file_raw' => $file->getRawOriginal()];
    }

    public function hasDeclaration(Game $game): bool
    {
        return GameDataCheck::on($game->getConnectionName())->where('game_id', $game->id)->where('component', self::COMPONENT)->exists();
    }

    /** Exact reviewed raw retry only; unknown/new raw facts must be independently reviewed. */
    public function retain(Game $game, array $rawPayload): array
    {
        $proof = $this->currentProof($game);
        $hash = hash('sha256', json_encode($rawPayload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $this->need($proof !== null && hash_equals($proof['raw_source_sha256'], $hash), 'Effective recurrence source is unqualified.');

        return ['outcome' => 'qualified_retained', 'rows_written' => 0, 'receipt_id' => $proof['receipt_id'], 'raw_accepted' => false];
    }

    /** Physical execution attachment is separate from portable, independently verified field facts. */
    public function executionTarget(Game $game, string $producerVersion = self::VERSION): array
    {
        $c = $game->getConnection();
        $pdo = $c->getPdo();
        $this->need(! is_array($c->getConfig('read')) && ! is_array($c->getConfig('write')) && $c->getReadPdo() === $pdo, 'Execution requires one configured PDO.');
        $target = ['connection' => $c->getName(), 'driver' => $c->getDriverName(), 'database' => $c->getDatabaseName(), 'environment' => app()->environment(),
            'producer_version' => $producerVersion, 'code_revision' => config('app.code_version'), 'profile' => ['host' => $c->getConfig('host'), 'port' => (string) $c->getConfig('port'), 'charset' => $c->getConfig('charset'), 'collation' => $c->getConfig('collation')]];
        if ($c->getDriverName() === 'mysql') {
            $physical = $pdo->query('SELECT @@server_uuid AS uuid,DATABASE() AS db,CURRENT_USER() AS account,@@transaction_isolation AS isolation_level,@@session.time_zone AS time_zone')->fetch(\PDO::FETCH_ASSOC);
            $this->need($physical['db'] === $c->getDatabaseName(), 'Physical execution schema differs.');
            $target['server_uuid'] = $physical['uuid'];
            $target['account_sha256'] = hash('sha256', $physical['account']);
            $target['profile'] += ['isolation_level' => $physical['isolation_level'], 'time_zone' => $physical['time_zone']];
        } elseif ($c->getDriverName() === 'sqlite' && $c->getDatabaseName() === ':memory:') {
            static $owners;
            $owners ??= new \WeakMap;
            $owners[$pdo] ??= bin2hex(random_bytes(24));
            $target['server_uuid'] = 'synthetic-in-memory';
            $target['memory_owner'] = $owners[$pdo];
            $target['account_sha256'] = hash('sha256', 'synthetic');
        } else {
            throw new RuntimeException('Unsupported execution target.');
        }

        return $target;
    }

    /** Only the ordinary save timestamp is excluded from ongoing source authority. */
    public static function semanticContext(array $row): array
    {
        return array_diff_key($row, ['updated_at' => true]);
    }

    private function rawReadSeal(Game $game, array $plan, array $bindings, int $currentHead): void
    {
        $pdo = $game->getConnection()->getPdo();
        $this->need($game->getConnection()->getReadPdo() === $pdo, 'Raw proof PDO differs.');
        $read = static function (string $sql, array $args) use ($pdo): array {
            $q = $pdo->prepare($sql);
            $q->execute($args);

            return $q->fetchAll(\PDO::FETCH_ASSOC);
        };
        $players = [];
        foreach ($read('SELECT * FROM cfb_player_stats WHERE game_id=? ORDER BY player_id', [$game->id]) as $row) {
            $row['team_id'] = (int) $row['team_id'];
            $players[$row['player_id']] = $row;
        }
        $teams = $read('SELECT id,espn_id FROM cfb_teams WHERE id IN (?,?) ORDER BY id', [$game->home_team_id, $game->away_team_id]);
        $this->need($players === $plan['proposed_cohort'] && array_map(self::semanticContext(...), $read('SELECT * FROM cfb_games WHERE id=?', [$game->id])) === [self::semanticContext($plan['context'])]
            && $read('SELECT * FROM cfb_team_stats WHERE game_id=? ORDER BY team_id', [$game->id]) === $plan['team_cohort'] && $teams === $bindings['teams'], 'Final callback-free proof context/cohort/team identity drift.');
        foreach ($plan['fields'] as $field) {
            $row = $plan['proposed_cohort'][$field['player_id']];
            $expected = $bindings['players'][$field['player_id']] ?? null;
            if ($expected === null) {
                continue;
            }
            $ids = $read('SELECT id FROM cfb_players WHERE espn_id=?', [$expected]);
            $this->need(count($ids) === 1 && (int) $ids[0]['id'] === $field['player_id'], 'Final callback-free athlete identity drift.');
        }
        $head = $read("SELECT r.id FROM cfb_source_assessment_revisions r JOIN cfb_game_data_checks c ON c.id=r.game_data_check_id WHERE c.game_id=? AND c.component='boxscore' AND r.evidence_kind='observed_assessment' ORDER BY r.id DESC LIMIT 1", [$game->id]);
        $this->need(count($head) === 1 && (int) $head[0]['id'] === $currentHead, 'Final callback-free raw head drift.');
    }

    public function evidenceSnapshot(Game $game, array $proposal, int $checkId, ?int $primaryId, ?int $correspondenceId): array
    {
        $pdo = $game->getConnection()->getPdo();
        $read = static function (string $sql, array $parameters) use ($pdo): array {
            $q = $pdo->prepare($sql);
            $q->execute($parameters);

            return $q->fetchAll(\PDO::FETCH_ASSOC);
        };
        $ids = array_values(array_unique([$checkId, $proposal['raw_check_id'], ...array_column($proposal['operations'], 'superseded_check_id')]));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $checks = $read('SELECT * FROM cfb_game_data_checks WHERE id IN ('.$marks.') ORDER BY id', $ids);
        $fileIds = $primaryId === null ? [] : [$primaryId];
        if ($correspondenceId !== null) {
            $fileIds[] = $correspondenceId;
        }
        foreach ($checks as $check) {
            $file = $read('SELECT id FROM provider_source_files WHERE provider=? AND dataset=? AND sha256=?', [$check['component'] === self::COMPONENT ? 'school_official_espn' : 'espn', 'cfb_'.$check['component'], $check['source_hash']]);
            $this->need(count($file) === 1, 'Final exact source registration required.');
            $fileIds[] = $file[0]['id'];
        }
        $fileIds = array_values(array_unique($fileIds));
        $fileMarks = implode(',', array_fill(0, count($fileIds), '?'));
        $result = ['checks' => $checks, 'receipts' => $read('SELECT * FROM cfb_source_assessment_revisions WHERE game_data_check_id IN ('.$marks.') ORDER BY id LIMIT 501', $ids),
            'files' => $read('SELECT * FROM provider_source_files WHERE id IN ('.$fileMarks.') ORDER BY id', $fileIds),
            'links' => $read('SELECT * FROM provider_import_manifests WHERE provider_source_file_id IN ('.$fileMarks.') ORDER BY id LIMIT 101', $fileIds)];
        $this->need(count($result['receipts']) <= 500 && count($result['links']) <= 100 && strlen($this->hasher->encode($result)) <= 10485760, 'Final evidence row/byte bound exceeded.');

        return $result;
    }

    public function verifyCapturedAssessment(array $snapshot, array $verified): void
    {
        $check = collect($snapshot['checks'])->firstWhere('id', $verified['check']->id);
        $receipts = array_values(array_filter($snapshot['receipts'], fn ($r) => (int) $r['game_data_check_id'] === (int) $verified['check']->id));
        $file = collect($snapshot['files'])->firstWhere('id', $verified['file_raw']['id']);
        $this->need($check === $verified['check_raw'] && $receipts === $verified['chain_raw'] && $file === $verified['file_raw'], 'Validated immutable source changed before capture.');
    }

    public function sealEvidence(Game $game, array $proposal, int $checkId, ?int $primaryId, ?int $correspondenceId, array $before): void
    {
        $this->need($this->evidenceSnapshot($game, $proposal, $checkId, $primaryId, $correspondenceId) === $before, 'Callback-free source/receipt metadata drift.');
        $total = 0;
        foreach ($before['files'] as $file) {
            $this->need($file['size_bytes'] > 0 && $file['size_bytes'] <= 5242880 && ($total += $file['size_bytes']) <= 16777216, 'Read proof evidence bound exceeded.');
            $bytes = Storage::disk($file['disk'])->get($file['object_key']);
            $this->need(is_string($bytes) && strlen($bytes) === $file['size_bytes'] && hash('sha256', $bytes) === $file['sha256'], 'Callback-free source bytes drift.');
        }
        $this->need($this->evidenceSnapshot($game, $proposal, $checkId, $primaryId, $correspondenceId) === $before, 'Post-body source/receipt metadata drift.');
    }

    /** Event-free final barrier after all ORM/proof callbacks, on the exact transaction owner. */
    private function rawPostconditions(Game $game, array $document, array $proof, array $evidenceBefore, int $checkId, int $primaryId, ?int $correspondenceId): void
    {
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        $this->need($pdo->inTransaction() && $connection->transactionLevel() >= 1 && $connection->getReadPdo() === $pdo, 'Final raw owner changed.');
        $read = static function (string $sql, array $parameters) use ($pdo): array {
            $query = $pdo->prepare($sql);
            $query->execute($parameters);

            return $query->fetchAll(\PDO::FETCH_ASSOC);
        };
        $this->need($this->evidenceSnapshot($game, $document['proposal'], $checkId, $primaryId, $correspondenceId) === $evidenceBefore, 'Final raw source/receipt projection drift.');
        $totalBytes = 0;
        foreach ($evidenceBefore['files'] as $file) {
            $this->need($file['size_bytes'] > 0 && $file['size_bytes'] <= 5242880 && ($totalBytes += $file['size_bytes']) <= 16777216, 'Final retained evidence bound exceeded.');
            $bytes = Storage::disk($file['disk'])->get($file['object_key']);
            $this->need(is_string($bytes) && strlen($bytes) === $file['size_bytes'] && hash('sha256', $bytes) === $file['sha256'], 'Final retained evidence bytes drift.');
        }
        $players = [];
        foreach ($read('SELECT * FROM cfb_player_stats WHERE game_id=? ORDER BY player_id', [$game->id]) as $row) {
            $row['team_id'] = (int) $row['team_id'];
            $players[$row['player_id']] = $row;
        }
        $plan = $document['inspection'];
        $expectedTeams = [['id' => (int) $game->home_team_id, 'espn_id' => (string) $game->homeTeam->espn_id], ['id' => (int) $game->away_team_id, 'espn_id' => (string) $game->awayTeam->espn_id]];
        usort($expectedTeams, fn ($a, $b) => $a['id'] <=> $b['id']);
        $this->rawReadSeal($game, $plan, ['teams' => $expectedTeams], $plan['current_raw_head_receipt_id']);
        $this->need($players === $plan['proposed_cohort']
            && $read('SELECT * FROM cfb_team_stats WHERE game_id=? ORDER BY team_id', [$game->id]) === $plan['team_cohort']
            && $read('SELECT * FROM cfb_games WHERE id=?', [$game->id]) === [$plan['context']], 'Final raw whole-cohort postimage drift.');
        foreach ($document['proposal']['operations'] as $operation) {
            $rows = $read('SELECT id,espn_id FROM cfb_players WHERE espn_id=?', [$operation['provider_athlete_id']]);
            $this->need(count($rows) === 1 && (int) $rows[0]['id'] === $operation['player_id'], 'Final raw athlete identity drift.');
        }
        $head = $read("SELECT r.id FROM cfb_source_assessment_revisions r JOIN cfb_game_data_checks c ON c.id=r.game_data_check_id WHERE c.game_id=? AND c.component='boxscore' AND r.evidence_kind='observed_assessment' ORDER BY r.id DESC LIMIT 1", [$game->id]);
        $this->need(count($head) === 1 && (int) $head[0]['id'] === $plan['current_raw_head_receipt_id'], 'Final raw source head drift.');
        $accepted = $read("SELECT r.id FROM cfb_source_assessment_revisions r JOIN cfb_game_data_checks c ON c.id=r.game_data_check_id WHERE c.game_id=? AND c.component='player_credit' ORDER BY r.id DESC LIMIT 1", [$game->id]);
        $this->need(count($accepted) === 1 && (int) $accepted[0]['id'] === $proof['receipt_id'], 'Final effective receipt drift.');
    }

    private function bindings(Game $game, array $proposal): array
    {
        $out = ['teams' => Team::on($game->getConnectionName())->whereIn('id', [$game->home_team_id, $game->away_team_id])->orderBy('id')->get(['id', 'espn_id'])->toArray(), 'players' => []];
        foreach ($proposal['operations'] as $operation) {
            $player = Player::on($game->getConnectionName())->findOrFail($operation['player_id']);
            $this->need((string) $player->espn_id === $operation['provider_athlete_id']
                && Player::on($game->getConnectionName())->where('espn_id', $operation['provider_athlete_id'])->count() === 1, 'Current affected player provider binding differs.');
            $out['players'][$player->id] = (string) $player->espn_id;
        }

        return $out;
    }

    private function assertOperations(array $proposal, array $spec): void
    {
        $actual = array_map(static fn ($op) => [$op['player_id'] ?? null, $op['field'] ?? null, $op['before'] ?? null, $op['after'] ?? null, $op['operation'] ?? null], $proposal['operations'] ?? []);
        $expected = $spec['operations'];
        usort($actual, fn ($a, $b) => strcmp($this->hasher->encode($a), $this->hasher->encode($b)));
        usort($expected, fn ($a, $b) => strcmp($this->hasher->encode($a), $this->hasher->encode($b)));
        $this->need($actual === $expected, 'Exact independently reviewed field deltas differ.');
    }

    public function isSynthetic(Game $game): bool
    {
        if (! app()->environment('testing')) {
            return false;
        }
        $connection = $game->getConnection();
        if ($connection->getDriverName() === 'sqlite') {
            return $connection->getDatabaseName() === ':memory:' && $connection->selectOne('PRAGMA database_list')->file === '';
        }
        $target = config('cfb_player_credit_corrections.synthetic_native_target');
        if (! is_array($target) || $connection->getDriverName() !== 'mysql'
            || ! (($target['database'] ?? null) === 'picksports_test_readiness' || preg_match('/\Apicksports_test_cfb_credit_[a-z0-9_]+\z/', $target['database'] ?? ''))
            || $connection->getDatabaseName() !== $target['database'] || $connection->getConfig('host') !== '127.0.0.1'
            || (string) $connection->getConfig('port') !== (string) ($target['port'] ?? '')
            || ! empty($connection->getConfig('url')) || ! empty($connection->getConfig('unix_socket'))
            || ! empty($connection->getConfig('read')) || ! empty($connection->getConfig('write'))
            || $connection->getPdo() !== $connection->getReadPdo()) {
            return false;
        }
        $physical = (array) $connection->selectOne('SELECT @@server_uuid AS uuid,DATABASE() AS db,CURRENT_USER() AS account');

        return $physical === ['uuid' => $target['uuid'], 'db' => $target['database'], 'account' => $target['account']];
    }

    private function synthetic(Game $game): void
    {
        $this->need($this->isSynthetic($game), self::BLOCK);
    }

    private function need(bool $condition, string $reason): void
    {
        if (! $condition) {
            throw new RuntimeException($reason);
        }
    }
}
