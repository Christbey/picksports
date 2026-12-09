<?php

namespace App\Services\CBB\Predictions;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CanonicalPrediction;
use App\Models\ProviderImportManifest;
use App\Models\ProviderSourceFile;
use App\Models\SportEventResult;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;

/** Reviewed internal intended-school authority, never an observed ESPN historical alias. */
class CbbEvaluationIdentityAdjudication
{
    public const PROVIDER = 'picksports_review';

    public const DATASET = 'cbb_evaluation_identity_v1';

    public const APPLICATION = 'cbb_evaluation_identity_application_v1';

    public function __construct(private readonly CanonicalPayloadHasher $hasher, private readonly EloWriteTargetIdentity $targets) {}

    /** Does not register evidence or change any SQL/object state. */
    public function inspect(int $gameId): array
    {
        $c = DB::connection();
        $pdo = $c->getPdo();
        $frame = $this->frame($c, $pdo);
        $policy = $this->policy($gameId);
        $state = $this->state($c, $pdo, $policy);
        $this->validate($policy, $state);
        $this->verifyRetainedEvent($policy);
        $target = $this->targets->describeOwned($c, $pdo);
        if ($c->getDriverName() === 'mysql') {
            $account = $pdo->query('SELECT CURRENT_USER()')->fetchColumn();
            $this->need(is_string($account) && $account !== '', 'Target account unavailable.');
            $target['account_sha256'] = hash('sha256', $account);
        }
        $target['connection_name'] = $c->getName();
        $registration = $this->registration($c, $pdo, $policy);
        if ($registration !== null) {
            $this->proof($gameId);
        }
        $plan = ['schema' => self::DATASET, 'game_id' => $gameId, 'decision_sha256' => $this->decisionHash($policy),
            'target' => $target, 'code_version' => config('app.code_version'), 'preimage_sha256' => $this->hash($state),
            'admission' => $registration === null ? 'not_registered' : 'already_applied',
            'row_counts' => array_map('count', $state), 'review_ref' => $policy['review_ref'],
            'max_write_footprint' => $registration === null ? ['objects' => 2, 'source_rows' => 2, 'import_links' => 2, 'business_rows' => $policy['action'] === 'withdraw' ? 1 : 0, 'object_bytes_each' => 65536] : ['objects' => 0, 'source_rows' => 0, 'import_links' => 0, 'business_rows' => 0, 'object_bytes_each' => 0],
            'action' => $policy['action'], 'prediction_ids' => array_column($policy['predictions'], 'id'),
            'business_delta' => $policy['action'] === 'withdraw' ? ['prediction_id' => $policy['latest_prediction_id'], 'publication_state' => 'withdrawn', 'withdrawn_at' => 'honest_application_time'] : []];
        $this->need($this->hash($state) === $this->hash($this->state($c, $pdo, $policy)) && $policy === $this->policy($gameId) && $frame === $this->frame($c, $pdo), 'Inspection changed during observation.');

        return [...$plan, 'fingerprint' => $this->hasher->hash($plan), 'read_only' => true];
    }

    /** Explicit operator-only capability; callers must obtain protected-data authorization separately. */
    public function apply(int $gameId, string $fingerprint): array
    {
        $this->need(app()->runningInConsole() && preg_match('/\A[a-f0-9]{64}\z/D', $fingerprint) === 1, 'Explicit reviewed console plan required.');
        $c = DB::connection();
        $pdo = $c->getPdo();
        $this->need($c->transactionLevel() === 0 && ! $pdo->inTransaction(), 'Standalone adjudication entry required.');

        if ($c->getDriverName() === 'mysql') {
            $this->need((int) $pdo->query('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())')->fetchColumn() === 0, 'UTC SQL clock projection required.');
        }

        return $c->transaction(function () use ($c, $pdo, $gameId, $fingerprint): array {
            $this->need($c->transactionLevel() === 1 && $pdo->inTransaction(), 'Physical outer transaction entry missing.');
            $policy = $this->policy($gameId);
            $this->state($c, $pdo, $policy, true);
            $plan = $this->inspect($gameId);
            $before = $this->state($c, $pdo, $policy);
            $registered = $this->registration($c, $pdo, $policy, true);
            if ($registered !== null) {
                $original = $registered['application']['reviewed_plan'];
                $this->need($fingerprint === $plan['fingerprint'] || ($fingerprint === $original['fingerprint'] && $plan['target'] === $original['target'] && $plan['code_version'] === $original['code_version']), 'Existing application belongs to another reviewed target plan.');
                $this->proof($gameId, true);

                return ['status' => 'already_applied', 'decision_sha256' => $plan['decision_sha256']];
            }
            $this->need(hash_equals($plan['fingerprint'], $fingerprint), 'Reviewed adjudication plan changed.');
            $body = $this->body($policy);
            $path = $this->path($policy);
            $disk = Storage::disk('provider-object-storage');
            if ($disk->exists($path)) {
                $this->need($this->read($path, strlen($body)) === $body, 'Existing adjudication object differs.');
            } else {
                $this->need($disk->put($path, $body, ['visibility' => 'private']), 'Adjudication object write failed.');
            }
            $file = ProviderSourceFile::on($c->getName())->create(['provider' => self::PROVIDER, 'dataset' => self::DATASET,
                'sha256' => hash('sha256', $body), 'disk' => 'provider-object-storage', 'object_key' => $path,
                'uri' => 'storage://provider-object-storage/'.$path, 'original_filename' => basename($path),
                'content_type' => 'application/json', 'compression' => null, 'size_bytes' => strlen($body),
                'metadata' => ['game_id' => $gameId, 'authority' => 'reviewed_internal_derived_identity', 'review_ref' => $policy['review_ref']]]);
            $writeClock = CarbonImmutable::now('UTC');
            $sqlTimezone = (string) config('app.timezone', 'UTC');
            $this->need(in_array($sqlTimezone, timezone_identifiers_list(), true) || $sqlTimezone === 'UTC', 'Application SQL timezone is unsupported.');
            $storedClock = $writeClock->setTimezone($sqlTimezone);
            if ($policy['action'] === 'withdraw') {
                $prediction = CanonicalPrediction::on($c->getName())->findOrFail($policy['latest_prediction_id']);
                $this->need($prediction->publication_state === 'published', 'Only current published forecast may be withdrawn.');
                $prediction->forceFill(['publication_state' => 'withdrawn', 'withdrawn_at' => $storedClock, 'updated_at' => $storedClock])->save();
            }
            $after = $this->state($c, $pdo, $policy);
            $expected = $before;
            if ($policy['action'] === 'withdraw') {
                foreach ($expected['predictions'] as &$row) {
                    if ((int) $row['id'] === $policy['latest_prediction_id']) {
                        $actual = collect($after['predictions'])->firstWhere('id', $row['id']);
                        $this->need($actual['publication_state'] === 'withdrawn' && $actual['withdrawn_at'] !== null, 'Withdrawal postimage missing.');
                        foreach (['publication_state', 'withdrawn_at', 'updated_at'] as $field) {
                            $row[$field] = $actual[$field];
                        }
                    }
                }
                unset($row);
            }
            $this->need($this->hash($expected) === $this->hash($after), 'Unowned adjudication state changed.');
            $ownedPostimage = $policy['action'] === 'withdraw'
                ? array_intersect_key(collect($after['predictions'])->firstWhere('id', $policy['latest_prediction_id']), array_flip(['id', 'publication_state', 'withdrawn_at', 'updated_at'])) : [];
            $application = ['schema' => self::APPLICATION, 'decision_sha256' => $plan['decision_sha256'], 'reviewed_plan' => $plan,
                'action' => $policy['action'], 'owned_postimage' => $ownedPostimage,
                'frozen_cohort_sha256' => $this->hash(array_intersect_key($after, array_flip(['predictions', 'runs', 'snapshots']))),
                'write_clock' => ['source' => 'application_wall_clock', 'utc6' => $writeClock->format('Y-m-d\TH:i:s.u\Z'),
                    'sql_projection' => $storedClock->format('Y-m-d H:i:s'), 'sql_timezone' => $sqlTimezone, 'sql_precision' => 'seconds', 'timezone_semantics' => 'application_timezone_naive_sql_projection']];
            $applicationBody = json_encode($application, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $applicationHash = hash('sha256', $applicationBody);
            $applicationPath = 'cbb/evaluation-identity/'.$gameId.'/application-'.$applicationHash.'.json';
            $this->need(strlen($applicationBody) <= 65536, 'Application receipt exceeds bound.');
            if ($disk->exists($applicationPath)) {
                $this->need($this->read($applicationPath, strlen($applicationBody)) === $applicationBody, 'Existing application receipt differs.');
            } else {
                $this->need($disk->put($applicationPath, $applicationBody, ['visibility' => 'private']), 'Application receipt object write failed.');
            }
            $applicationFile = ProviderSourceFile::on($c->getName())->create(['provider' => self::PROVIDER, 'dataset' => self::APPLICATION,
                'sha256' => $applicationHash, 'disk' => 'provider-object-storage', 'object_key' => $applicationPath,
                'uri' => 'storage://provider-object-storage/'.$applicationPath, 'original_filename' => basename($applicationPath),
                'content_type' => 'application/json', 'compression' => null, 'size_bytes' => strlen($applicationBody),
                'metadata' => ['game_id' => $gameId, 'decision_sha256' => $plan['decision_sha256']]]);
            $options = ['decision_sha256' => $plan['decision_sha256'], 'application_source_file_id' => $applicationFile->id, 'application_sha256' => $applicationHash];
            foreach ([$file, $applicationFile] as $linked) {
                ProviderImportManifest::on($c->getName())->create(['provider_source_file_id' => $linked->id, 'provider' => self::PROVIDER,
                    'dataset' => $linked->dataset, 'status' => 'completed', 'options' => $options,
                    'rows_read' => count($policy['predictions']), 'rows_imported' => $policy['action'] === 'withdraw' ? 1 : 0,
                    'rows_skipped' => 0, 'started_at' => $writeClock, 'completed_at' => $writeClock]);
            }
            $proof = $this->proof($gameId, true);
            $this->need($this->hash($after) === $this->hash($this->state($c, $pdo, $policy)) && $policy === $this->policy($gameId), 'Final adjudication seal differs.');

            return ['status' => 'applied', 'proof' => $proof];
        });
    }

    public function equivalent(CanonicalPrediction $prediction, SportEventResult $result, bool $current = false): ?array
    {
        if ($prediction->sport !== 'cbb' || $prediction->phase !== 'pregame' || $prediction->sport_event_id !== $result->sport_event_id) {
            return null;
        }
        $gameId = $this->configuredGame($prediction->sport_event_id, 'equivalent');
        if ($gameId === null) {
            return null;
        }
        $proof = $this->proof($gameId, $current);
        $policy = $this->policy($gameId);
        $pin = collect($policy['predictions'])->firstWhere('id', $prediction->id);
        $snapshot = $prediction->calculationRun?->inputSnapshot;
        $this->need($pin !== null && $prediction->calculation_run_id === $pin['run_id'] && $snapshot?->id === $pin['snapshot_id']
            && $snapshot->content_hash === $pin['content_hash'] && is_string($snapshot->getRawOriginal('inputs'))
            && hash('sha256', $snapshot->getRawOriginal('inputs')) === $pin['stored_inputs_sha256']
            && $result->id === $policy['result']['id'] && $result->result_hash === $policy['result']['result_hash']
            && $result->home_score === $policy['result']['home_score'] && $result->away_score === $policy['result']['away_score']
            && data_get($result->metadata, 'home_team_id') === $policy['actual_home_team_id'] && data_get($result->metadata, 'away_team_id') === $policy['actual_away_team_id'],
            'Forecast/result outside adjudicated cohort.');

        $this->need($proof === $this->proof($gameId, $current), 'Passed-model identity changed after current proof.');

        return $proof;
    }

    public function withdrawn(CanonicalPrediction $prediction): ?array
    {
        $gameId = $this->configuredGame($prediction->sport_event_id, 'withdraw');
        if ($gameId === null) {
            $this->need($prediction->sport_event_id !== 15155, 'Known CBB withdrawal requires reviewed proof.');

            return null;
        }
        $policy = $this->policy($gameId);
        $this->need($prediction->id === $policy['latest_prediction_id'] && $prediction->publication_state === 'withdrawn', 'Reviewed terminal withdrawal differs.');

        return $this->proof($gameId);
    }

    /** Metadata and actual pinned bytes are reverified on every read. */
    public function proof(int $gameId, bool $current = false): array
    {
        $c = DB::connection();
        $pdo = $c->getPdo();
        $frame = $this->frame($c, $pdo);
        $policy = $this->policy($gameId);
        $before = $this->state($c, $pdo, $policy, $current);
        $this->validate($policy, $before);
        $this->verifyRetainedEvent($policy);
        $registration = $this->registration($c, $pdo, $policy, $current);
        $this->need($registration !== null, 'Reviewed identity adjudication is not registered.');
        if ($policy['action'] === 'withdraw') {
            $latest = collect($before['predictions'])->sortByDesc('revision')->first();
            $this->need((int) $latest['id'] === $policy['latest_prediction_id'] && $latest['publication_state'] === 'withdrawn' && $latest['withdrawn_at'] !== null, 'Reviewed withdrawal state missing.');
        }
        if ($policy['action'] === 'withdraw') {
            $actualPostimage = array_intersect_key(collect($before['predictions'])->firstWhere('id', $policy['latest_prediction_id']), array_flip(['id', 'publication_state', 'withdrawn_at', 'updated_at']));
            $this->need($this->hasher->hash($actualPostimage) === $this->hasher->hash($registration['application']['owned_postimage']), 'Withdrawal application postimage changed.');
        }
        $this->need(($registration['application']['frozen_cohort_sha256'] ?? null) === $this->hash(array_intersect_key($before, array_flip(['predictions', 'runs', 'snapshots']))), 'Applied frozen cohort changed.');
        $body = $this->body($policy);
        $this->need($this->read($this->path($policy), strlen($body)) === $body, 'Reviewed adjudication bytes differ.');
        $this->need($registration === $this->registration($c, $pdo, $policy, $current), 'Adjudication read registration changed.');
        $this->verifyEvidenceBytes($policy, $registration);
        $this->registrationSeal($c, $pdo, $registration);
        $this->need($this->hash($before) === $this->hash($this->state($c, $pdo, $policy, $current)) && $policy === $this->policy($gameId) && $frame === $this->frame($c, $pdo), 'Adjudication read seal differs.');

        return ['schema' => self::DATASET, 'game_id' => $gameId, 'action' => $policy['action'], 'review_ref' => $policy['review_ref'],
            'decision_sha256' => $this->decisionHash($policy), 'source_file_id' => (int) $registration['file']['id'],
            'manifest_id' => (int) $registration['manifest']['id'], 'application_source_file_id' => (int) $registration['application_file']['id'],
            'application_sha256' => $registration['application_file']['sha256'],
            'original_execution_fingerprint' => $registration['application']['reviewed_plan']['fingerprint'],
            'execution_target_sha256' => $this->hasher->hash($registration['application']['reviewed_plan']['target']),
            'application_write_clock' => $registration['application']['write_clock'], 'authority' => 'reviewed_internal_derived_identity',
            'inference' => $policy['inference'], 'result_id' => $policy['result']['id'], 'result_hash' => $policy['result']['result_hash'],
            'frozen_home_team_id' => $policy['frozen_home_team_id'], 'frozen_away_team_id' => $policy['frozen_away_team_id'],
            'actual_home_team_id' => $policy['actual_home_team_id'], 'actual_away_team_id' => $policy['actual_away_team_id']];
    }

    private function configuredGame(int $eventId, string $action): ?int
    {
        foreach (config('cbb_evaluation_identity.cases', []) as $id => $case) {
            if (($case['event_id'] ?? null) === $eventId && ($case['action'] ?? null) === $action) {
                return (int) $id;
            }
        }

        return null;
    }

    private function policy(int $gameId): array
    {
        $p = config('cbb_evaluation_identity.cases.'.$gameId);
        $this->need(config('cbb_evaluation_identity.version') === 'cbb-evaluation-identity-v1' && is_array($p)
            && in_array($gameId, [7146, 7620], true) && $p['game_id'] === $gameId
            && $p['action'] === ($gameId === 7620 ? 'equivalent' : 'withdraw')
            && is_string($p['review_ref']) && $p['review_ref'] !== '' && count($p['predictions']) >= 1 && count($p['predictions']) <= 10,
            'Unknown or unsupported CBB identity policy.');

        $keys = array_keys($p);
        sort($keys, SORT_STRING);
        $expectedKeys = ['game_id', 'event_id', 'provider_event_id', 'action', 'review_ref', 'latest_prediction_id', 'frozen_home_team_id', 'frozen_away_team_id', 'actual_home_team_id', 'actual_away_team_id', 'inference', 'team_bindings', 'predictions', 'result', 'retained_event', 'evidence'];
        sort($expectedKeys, SORT_STRING);
        $this->need($keys === $expectedKeys && $p['frozen_home_team_id'] === $p['actual_home_team_id']
            && $p['frozen_away_team_id'] !== $p['actual_away_team_id'] && is_array($p['evidence'])
            && count(array_unique(array_column($p['predictions'], 'id'))) === count($p['predictions']), 'Unknown adjudication policy fields or identity.');
        foreach ($p['predictions'] as $pin) {
            $this->need(is_int($pin['id'] ?? null) && $pin['id'] > 0 && is_int($pin['snapshot_id'] ?? null)
                && is_int($pin['revision'] ?? null) && is_string($pin['run_id'] ?? null)
                && preg_match('/\A[a-f0-9]{64}\z/D', $pin['content_hash'] ?? '') === 1
                && preg_match('/\A[a-f0-9]{64}\z/D', $pin['stored_inputs_sha256'] ?? '') === 1, 'Invalid finite forecast pins.');
        }

        return $p;
    }

    private function state(Connection $c, PDO $pdo, array $p, bool $lock = false): array
    {
        $this->owner($c, $pdo);
        $suffix = $lock && $c->getDriverName() === 'mysql' ? ' FOR UPDATE' : '';
        $rows = function (string $table, string $where, array $bind, int $cap) use ($pdo, $suffix, $c): array {
            $this->boundRows($c, $pdo, $table, $where, $bind, $cap);
            $s = $pdo->prepare('SELECT * FROM '.$table.' WHERE '.$where.' ORDER BY id LIMIT '.($cap + 1).$suffix);
            $s->execute($bind);
            $v = $s->fetchAll(PDO::FETCH_ASSOC);
            $this->need(count($v) <= $cap && strlen(serialize($v)) <= 2097152, 'Adjudication cohort bound exceeded.');

            return $v;
        };
        $event = $rows('sport_events', 'id=?', [$p['event_id']], 1);
        $game = $rows('cbb_games', 'id=?', [$p['game_id']], 1);
        $predictions = $rows('predictions', 'sport_event_id=? AND sport=? AND phase=?', [$p['event_id'], 'cbb', 'pregame'], 10);
        $runIds = array_column($predictions, 'calculation_run_id');
        $this->need($runIds !== [], 'Adjudicated forecast cohort missing.');
        $runs = $rows('calculation_runs', 'id IN ('.implode(',', array_fill(0, count($runIds), '?')).')', $runIds, 10);
        $snapshotIds = array_column($runs, 'event_input_snapshot_id');
        $snapshots = $rows('event_input_snapshots', 'id IN ('.implode(',', array_fill(0, count($snapshotIds), '?')).')', $snapshotIds, 10);
        $results = $rows('sport_event_results', 'sport_event_id=?', [$p['event_id']], 3);
        $teams = $rows('cbb_teams', 'id IN (?,?,?)', [$p['frozen_home_team_id'], $p['frozen_away_team_id'], $p['actual_away_team_id']], 3);
        $evaluations = $rows('prediction_evaluations', 'sport_event_id=?', [$p['event_id']], 20);
        $this->owner($c, $pdo);

        return compact('event', 'game', 'predictions', 'runs', 'snapshots', 'results', 'teams', 'evaluations');
    }

    private function validate(array $p, array $s): void
    {
        $this->need(count($s['game']) === 1 && count($s['event']) === 1 && $s['event'][0]['sport'] === 'cbb'
            && (int) $s['game'][0]['sport_event_id'] === $p['event_id'] && $s['game'][0]['espn_event_id'] === $p['provider_event_id']
            && (int) $s['game'][0]['season'] === 2027 && $s['game'][0]['status'] === 'STATUS_FINAL'
            && (int) $s['game'][0]['home_team_id'] === $p['actual_home_team_id'] && (int) $s['game'][0]['away_team_id'] === $p['actual_away_team_id'], 'Current adjudicated event differs.');
        $this->need(count($s['predictions']) === count($p['predictions']), 'Adjudicated revision cohort differs.');
        foreach ($p['predictions'] as $pin) {
            $prediction = collect($s['predictions'])->firstWhere('id', $pin['id']);
            $run = collect($s['runs'])->firstWhere('id', $pin['run_id']);
            $snapshot = collect($s['snapshots'])->firstWhere('id', $pin['snapshot_id']);
            $this->need($prediction !== null && $run !== null && $snapshot !== null
                && (int) $prediction['revision'] === $pin['revision'] && $prediction['calculation_run_id'] === $pin['run_id']
                && (int) $run['event_input_snapshot_id'] === $pin['snapshot_id'] && $snapshot['content_hash'] === $pin['content_hash']
                && hash('sha256', $snapshot['inputs']) === $pin['stored_inputs_sha256'] && empty($snapshot['object_uri'])
                && (int) $prediction['sport_event_id'] === $p['event_id'] && $prediction['sport'] === 'cbb' && $prediction['phase'] === 'pregame'
                && (int) $run['sport_event_id'] === $p['event_id'] && $run['phase'] === 'pregame'
                && (int) $snapshot['sport_event_id'] === $p['event_id'] && $snapshot['schema_version'] === $pin['schema_version']
                && $snapshot['sport'] === 'cbb' && $snapshot['phase'] === 'pregame', 'Adjudicated frozen input differs.');
            $inputs = json_decode($snapshot['inputs'], true, 128, JSON_THROW_ON_ERROR);
            $this->need(data_get($inputs, 'home.team_id') === $p['frozen_home_team_id'] && data_get($inputs, 'away.team_id') === $p['frozen_away_team_id'], 'Frozen intended participants differ.');
        }
        $result = collect($s['results'])->sortByDesc('revision')->first();
        $this->need($result !== null && (int) $result['id'] === $p['result']['id'] && (int) $result['revision'] === $p['result']['revision']
            && $result['result_hash'] === $p['result']['result_hash']
            && (int) $result['home_score'] === $p['result']['home_score'] && (int) $result['away_score'] === $p['result']['away_score']
            && (int) $s['game'][0]['home_score'] === $p['result']['home_score'] && (int) $s['game'][0]['away_score'] === $p['result']['away_score'] && $result['status'] === 'official' && $result['source'] === 'espn', 'Current adjudicated result differs.');
        $metadata = json_decode($result['metadata'], true, 64, JSON_THROW_ON_ERROR);
        $this->need(($metadata['home_team_id'] ?? null) === $p['actual_home_team_id'] && ($metadata['away_team_id'] ?? null) === $p['actual_away_team_id'], 'Actual result participant identity differs.');
        foreach ($p['team_bindings'] as $id => $provider) {
            $team = collect($s['teams'])->firstWhere('id', $id);
            $this->need($team !== null && $team['espn_id'] === $provider, 'Reviewed provider-school binding differs.');
        }
    }

    private function registration(Connection $c, PDO $pdo, array $p, bool $current = false): ?array
    {
        $this->owner($c, $pdo);
        $this->need(! $current || ($c->transactionLevel() > 0 && $pdo->inTransaction()), 'Current-read ownership requires an actual transaction.');
        $suffix = $current && $c->getDriverName() === 'mysql' ? ' FOR UPDATE' : '';
        $q = $pdo->prepare('SELECT * FROM provider_source_files WHERE provider=? AND dataset=? AND sha256=? LIMIT 2'.$suffix);
        $q->execute([self::PROVIDER, self::DATASET, $this->decisionHash($p)]);
        $files = $q->fetchAll(PDO::FETCH_ASSOC);
        if ($files === []) {
            return null;
        }
        $this->need(count($files) === 1, 'Ambiguous adjudication registration.');
        $f = $files[0];
        $this->need($f['disk'] === 'provider-object-storage' && $f['object_key'] === $this->path($p)
            && $f['uri'] === 'storage://provider-object-storage/'.$this->path($p) && $f['original_filename'] === basename($this->path($p))
            && $this->hasher->hash(json_decode($f['metadata'], true, 64, JSON_THROW_ON_ERROR)) === $this->hasher->hash(['game_id' => $p['game_id'], 'authority' => 'reviewed_internal_derived_identity', 'review_ref' => $p['review_ref']])
            && (int) $f['size_bytes'] === strlen($this->body($p)) && $f['content_type'] === 'application/json' && $f['compression'] === null, 'Adjudication source registration differs.');
        $q = $pdo->prepare('SELECT * FROM provider_import_manifests WHERE provider_source_file_id=? AND provider=? AND dataset=? LIMIT 2'.$suffix);
        $q->execute([$f['id'], self::PROVIDER, self::DATASET]);
        $links = $q->fetchAll(PDO::FETCH_ASSOC);
        $this->need(count($links) === 1, 'Exactly one adjudication application link required.');
        $options = json_decode($links[0]['options'], true, 64, JSON_THROW_ON_ERROR);
        $optionKeys = array_keys($options);
        sort($optionKeys, SORT_STRING);
        $this->need($optionKeys === ['application_sha256', 'application_source_file_id', 'decision_sha256'], 'Unknown application linkage fields.');
        $this->need(($options['decision_sha256'] ?? null) === $this->decisionHash($p)
            && is_int($options['application_source_file_id'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $options['application_sha256'] ?? '') === 1,
            'Adjudication linkage differs.');
        $q = $pdo->prepare('SELECT * FROM provider_source_files WHERE id=? AND provider=? AND dataset=? AND sha256=? LIMIT 2'.$suffix);
        $q->execute([$options['application_source_file_id'], self::PROVIDER, self::APPLICATION, $options['application_sha256']]);
        $applications = $q->fetchAll(PDO::FETCH_ASSOC);
        $this->need(count($applications) === 1, 'Exactly one application source required.');
        $applicationFile = $applications[0];
        $applicationPath = 'cbb/evaluation-identity/'.$p['game_id'].'/application-'.$options['application_sha256'].'.json';
        $this->need($applicationFile['disk'] === 'provider-object-storage' && $applicationFile['object_key'] === $applicationPath
            && $applicationFile['uri'] === 'storage://provider-object-storage/'.$applicationPath && $applicationFile['original_filename'] === basename($applicationPath)
            && $this->hasher->hash(json_decode($applicationFile['metadata'], true, 64, JSON_THROW_ON_ERROR)) === $this->hasher->hash(['game_id' => $p['game_id'], 'decision_sha256' => $this->decisionHash($p)])
            && (int) $applicationFile['size_bytes'] > 0 && (int) $applicationFile['size_bytes'] <= 65536
            && $applicationFile['content_type'] === 'application/json' && $applicationFile['compression'] === null, 'Application source registration differs.');
        $body = $this->read($applicationPath, (int) $applicationFile['size_bytes']);
        $this->need(hash('sha256', $body) === $options['application_sha256'], 'Application receipt bytes differ.');
        $application = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        $plan = $application['reviewed_plan'] ?? [];
        $fingerprint = $plan['fingerprint'] ?? null;
        unset($plan['fingerprint'], $plan['read_only']);
        $this->need(($application['schema'] ?? null) === self::APPLICATION && ($application['decision_sha256'] ?? null) === $this->decisionHash($p)
            && ($application['action'] ?? null) === $p['action'] && ($plan['game_id'] ?? null) === $p['game_id']
            && ($plan['decision_sha256'] ?? null) === $this->decisionHash($p) && $fingerprint === $this->hasher->hash($plan)
            && ($application['write_clock']['source'] ?? null) === 'application_wall_clock'
            && ($application['write_clock']['sql_precision'] ?? null) === 'seconds'
            && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/D', $application['write_clock']['utc6'] ?? '') === 1,
            'Application receipt contract differs.');
        $clock = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s.u\Z', $application['write_clock']['utc6'], 'UTC');
        $this->need($clock !== false && (in_array($application['write_clock']['sql_timezone'] ?? null, timezone_identifiers_list(), true) || ($application['write_clock']['sql_timezone'] ?? null) === 'UTC')
            && $clock->setTimezone($application['write_clock']['sql_timezone'])->format('Y-m-d H:i:s') === ($application['write_clock']['sql_projection'] ?? null)
            && ($application['write_clock']['timezone_semantics'] ?? null) === 'application_timezone_naive_sql_projection', 'Application clock representations disagree.');
        if ($p['action'] === 'withdraw') {
            $this->need(($application['owned_postimage']['withdrawn_at'] ?? null) === $application['write_clock']['sql_projection']
                && ($application['owned_postimage']['updated_at'] ?? null) === $application['write_clock']['sql_projection'], 'Withdrawal timestamp differs from actual application clock.');
        }
        $q = $pdo->prepare('SELECT * FROM provider_import_manifests WHERE provider_source_file_id=? AND provider=? AND dataset=? LIMIT 2'.$suffix);
        $q->execute([$applicationFile['id'], self::PROVIDER, self::APPLICATION]);
        $applicationLinks = $q->fetchAll(PDO::FETCH_ASSOC);
        $this->need(count($applicationLinks) === 1 && $this->hasher->hash(json_decode($applicationLinks[0]['options'], true, 64, JSON_THROW_ON_ERROR)) === $this->hasher->hash($options), 'Application linkage differs.');

        return ['file' => $f, 'manifest' => $links[0], 'application_file' => $applicationFile, 'application_link' => $applicationLinks[0], 'application' => $application];
    }

    /** Bind the verified finite exception again in the actual SQL; no proof-derived naked ID allowlist. */
    public function extendIdentityQuery(Builder $identity): void
    {
        foreach (config('cbb_evaluation_identity.cases', []) as $gameId => $case) {
            if (($case['action'] ?? null) !== 'equivalent') {
                continue;
            }
            try {
                $owner = DB::connection();
                $pdo = $owner->getPdo();
                $this->owner($owner, $pdo);
                $present = $pdo->prepare('SELECT id FROM cbb_games WHERE id=? AND sport_event_id=? LIMIT 1');
                $present->execute([(int) $gameId, $case['event_id']]);
                if ($present->fetchColumn() === false) {
                    continue;
                }
                $this->proof((int) $gameId);
                $c = DB::connection();
                $pdo = $c->getPdo();
                $policy = $this->policy((int) $gameId);
                $state = $this->state($c, $pdo, $policy);
                $this->validate($policy, $state);
                $registration = $this->registration($c, $pdo, $policy);
                $this->need($registration !== null, 'Identity SQL qualification registration missing.');
                $this->verifyEvidenceBytes($policy, $registration);
                $this->registrationSeal($c, $pdo, $registration);
                $this->need($policy === $this->policy((int) $gameId), 'SQL qualification policy changed after IO.');
            } catch (\Throwable) {
                continue;
            }
            $identity->orWhere(function ($q) use ($policy, $state, $registration, $c): void {
                $q->where('predictions.sport', 'cbb')->where('predictions.phase', 'pregame')
                    ->where('predictions.sport_event_id', $policy['event_id'])
                    ->where(function ($revisions) use ($policy, $state, $c): void {
                        foreach ($policy['predictions'] as $pin) {
                            $snapshot = collect($state['snapshots'])->firstWhere('id', $pin['snapshot_id']);
                            $revisions->orWhere(function ($revision) use ($pin, $snapshot, $c): void {
                                $revision->where('predictions.id', $pin['id'])->where('predictions.revision', $pin['revision'])
                                    ->where('predictions.calculation_run_id', $pin['run_id'])
                                    ->whereHas('calculationRun.inputSnapshot', function ($input) use ($pin, $snapshot, $c): void {
                                        $input->where('event_input_snapshots.id', $pin['snapshot_id'])
                                            ->where('event_input_snapshots.sport_event_id', $snapshot['sport_event_id'])
                                            ->where('event_input_snapshots.sport', 'cbb')->where('event_input_snapshots.phase', 'pregame')
                                            ->where('event_input_snapshots.content_hash', $pin['content_hash'])
                                            ->where('event_input_snapshots.schema_version', $pin['schema_version']);
                                        $this->jsonWhere($input, 'event_input_snapshots.inputs', $snapshot['inputs'], $c);
                                    });
                            });
                        }
                    });
                $q->whereExists(function ($result) use ($policy): void {
                    $result->selectRaw('1')->from('sport_event_results as identity_result')
                        ->whereColumn('identity_result.sport_event_id', 'predictions.sport_event_id')
                        ->where('identity_result.id', $policy['result']['id'])->where('identity_result.revision', $policy['result']['revision'])
                        ->where('identity_result.result_hash', $policy['result']['result_hash'])->where('identity_result.status', 'official')
                        ->where('identity_result.home_score', $policy['result']['home_score'])->where('identity_result.away_score', $policy['result']['away_score'])
                        ->where('identity_result.metadata->home_team_id', $policy['actual_home_team_id'])
                        ->where('identity_result.metadata->away_team_id', $policy['actual_away_team_id'])
                        ->whereNotExists(fn ($newer) => $newer->selectRaw('1')->from('sport_event_results as newer_identity_result')
                            ->whereColumn('newer_identity_result.sport_event_id', 'identity_result.sport_event_id')
                            ->whereColumn('newer_identity_result.revision', '>', 'identity_result.revision'));
                });
                $q->whereExists(fn ($game) => $game->selectRaw('1')->from('cbb_games as identity_game')
                    ->where('identity_game.id', $policy['game_id'])->whereColumn('identity_game.sport_event_id', 'predictions.sport_event_id')
                    ->where('identity_game.espn_event_id', $policy['provider_event_id'])->where('identity_game.status', 'STATUS_FINAL')
                    ->where('identity_game.home_team_id', $policy['actual_home_team_id'])->where('identity_game.away_team_id', $policy['actual_away_team_id'])
                    ->where('identity_game.home_score', $policy['result']['home_score'])->where('identity_game.away_score', $policy['result']['away_score']));
                $q->whereRaw('(SELECT COUNT(*) FROM predictions identity_cohort WHERE identity_cohort.sport_event_id=? AND identity_cohort.sport=? AND identity_cohort.phase=?)=?', [$policy['event_id'], 'cbb', 'pregame', count($policy['predictions'])]);
                foreach (['predictions' => 'predictions', 'runs' => 'calculation_runs', 'snapshots' => 'event_input_snapshots'] as $cohort => $table) {
                    foreach ($state[$cohort] as $row) {
                        $q->whereExists(function ($frozen) use ($cohort, $table, $row, $c, $policy): void {
                            $alias = 'frozen_identity_'.$cohort;
                            $frozen->selectRaw('1')->from($table.' as '.$alias);
                            foreach ($row as $column => $value) {
                                if (in_array($column, ['inputs', 'metadata', 'output_metadata', 'source_timestamps', 'diagnostics'], true) && $value !== null) {
                                    $this->jsonWhere($frozen, $alias.'.'.$column, $value, $c);
                                } else {
                                    $frozen->where($alias.'.'.$column, $value);
                                }
                            }
                            if ($cohort === 'snapshots' && $c->getDriverName() === 'mysql') {
                                $pin = collect($policy['predictions'])->firstWhere('snapshot_id', (int) $row['id']);
                                $frozen->whereRaw('SHA2(CAST('.$alias.'.inputs AS CHAR CHARACTER SET utf8mb4),256)=?', [$pin['stored_inputs_sha256']]);
                            }
                        });
                    }
                }
                foreach (['file' => 'provider_source_files', 'application_file' => 'provider_source_files', 'manifest' => 'provider_import_manifests', 'application_link' => 'provider_import_manifests'] as $key => $table) {
                    $row = $registration[$key];
                    $q->whereExists(function ($evidence) use ($key, $table, $row, $c): void {
                        $alias = 'identity_'.$key;
                        $evidence->selectRaw('1')->from($table.' as '.$alias);
                        foreach ($row as $column => $value) {
                            if (in_array($column, ['metadata', 'options'], true) && $value !== null) {
                                $this->jsonWhere($evidence, $alias.'.'.$column, $value, $c);
                            } else {
                                $evidence->where($alias.'.'.$column, $value);
                            }
                        }
                    });
                }
                foreach (['file' => self::DATASET, 'application_file' => self::APPLICATION] as $key => $dataset) {
                    $q->whereRaw('(SELECT COUNT(*) FROM provider_import_manifests identity_links WHERE identity_links.provider_source_file_id=? AND identity_links.provider=? AND identity_links.dataset=?)=1', [$registration[$key]['id'], self::PROVIDER, $dataset]);
                }
                foreach ($policy['team_bindings'] as $id => $provider) {
                    $q->whereExists(fn ($team) => $team->selectRaw('1')->from('cbb_teams as identity_team')->where('identity_team.id', $id)->where('identity_team.espn_id', $provider));
                }
            });
        }
    }

    public function equivalentEventIds(): array
    {
        return array_values(array_map(fn ($case) => $case['event_id'], array_filter(config('cbb_evaluation_identity.cases', []), fn ($case) => ($case['action'] ?? null) === 'equivalent')));
    }

    /** Additional current-grade authority only for configured finite equivalent cases; ordinary CBB is unchanged. */
    public function constrainEvaluationResult($query): void
    {
        $query->where(function ($choices): void {
            $choices->whereRaw('1=0');
            foreach (config('cbb_evaluation_identity.cases', []) as $gameId => $case) {
                if (($case['action'] ?? null) !== 'equivalent') {
                    continue;
                }
                $policy = $this->policy((int) $gameId);
                $decision = $this->decisionHash($policy);
                $choices->orWhere(function ($q) use ($policy, $decision): void {
                    $q->where('sport_event_results.id', $policy['result']['id'])
                        ->where('sport_event_results.revision', $policy['result']['revision'])
                        ->where('sport_event_results.result_hash', $policy['result']['result_hash'])
                        ->where('sport_event_results.metadata->home_team_id', $policy['actual_home_team_id'])
                        ->where('sport_event_results.metadata->away_team_id', $policy['actual_away_team_id'])
                        ->where('prediction_evaluations.market_comparison->identity_adjudication->decision_sha256', $decision)
                        ->whereExists(function ($link) use ($decision): void {
                            $link->selectRaw('1')->from('provider_import_manifests as evaluation_identity_link')
                                ->where('evaluation_identity_link.provider', self::PROVIDER)->where('evaluation_identity_link.dataset', self::DATASET)
                                ->where('evaluation_identity_link.options->decision_sha256', $decision)
                                ->whereColumn('evaluation_identity_link.id', 'prediction_evaluations.market_comparison->identity_adjudication->manifest_id')
                                ->whereColumn('evaluation_identity_link.options->application_sha256', 'prediction_evaluations.market_comparison->identity_adjudication->application_sha256');
                        })
                        ->whereNotExists(fn ($newer) => $newer->selectRaw('1')->from('sport_event_results as newer_current_identity_result')
                            ->whereColumn('newer_current_identity_result.sport_event_id', 'sport_event_results.sport_event_id')
                            ->whereColumn('newer_current_identity_result.revision', '>', 'sport_event_results.revision'));
                });
            }
        });
    }

    private function jsonWhere($query, string $column, string $value, Connection $c): void
    {
        if ($c->getDriverName() === 'mysql') {
            $query->whereRaw($column.' = CAST(? AS JSON)', [$value]);
        } else {
            $query->where($column, $value);
        }
    }

    private function verifyRetainedEvent(array $p): void
    {
        $pin = $p['retained_event'];
        $this->need($pin['bytes'] > 0 && $pin['bytes'] <= 1048576 && preg_match('/\A[a-f0-9]{64}\z/D', $pin['sha256']) === 1, 'Retained event bound differs.');
        $body = $this->read($pin['path'], $pin['bytes']);
        $this->need(hash('sha256', $body) === $pin['sha256'], 'Retained event source altered.');
        $event = json_decode($body, true, 128, JSON_THROW_ON_ERROR);
        $this->need(($event['header']['id'] ?? null) === $p['provider_event_id'] && ($event['header']['season']['year'] ?? null) === 2027, 'Retained event owner differs.');
        $competition = $event['header']['competitions'][0] ?? [];
        $this->need(($competition['id'] ?? null) === $p['provider_event_id'] && count($competition['competitors'] ?? []) === 2
            && ($competition['status']['type']['completed'] ?? null) === true && ($competition['status']['type']['name'] ?? null) === 'STATUS_FINAL', 'Retained competition differs.');
        foreach (['home' => $p['actual_home_team_id'], 'away' => $p['actual_away_team_id']] as $side => $teamId) {
            $matches = array_values(array_filter($competition['competitors'], fn ($v) => ($v['homeAway'] ?? null) === $side));
            $this->need(count($matches) === 1 && ($matches[0]['team']['id'] ?? null) === $p['team_bindings'][$teamId]
                && (is_int($matches[0]['score'] ?? null) || is_string($matches[0]['score'] ?? null))
                && (string) $matches[0]['score'] === (string) $p['result'][$side.'_score'], 'Retained actual participant/final score differs.');
        }
    }

    /** Reobserve earlier bodies after all qualification callbacks, before final callback-free SQL seals. */
    private function verifyEvidenceBytes(array $policy, array $registration): void
    {
        $decision = $this->read($this->path($policy), strlen($this->body($policy)));
        $retained = $this->read($policy['retained_event']['path'], $policy['retained_event']['bytes']);
        $application = $this->read($registration['application_file']['object_key'], (int) $registration['application_file']['size_bytes']);
        $this->need(hash('sha256', $decision) === $this->decisionHash($policy)
            && hash('sha256', $retained) === $policy['retained_event']['sha256']
            && hash('sha256', $application) === $registration['application_file']['sha256'], 'Adjudication evidence bytes changed after qualification IO.');
    }

    private function registrationSeal(Connection $c, PDO $pdo, array $registration): void
    {
        $this->owner($c, $pdo);
        foreach (['file' => 'provider_source_files', 'application_file' => 'provider_source_files', 'manifest' => 'provider_import_manifests', 'application_link' => 'provider_import_manifests'] as $key => $table) {
            $q = $pdo->prepare('SELECT * FROM '.$table.' WHERE id=? LIMIT 1');
            $q->execute([$registration[$key]['id']]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            $this->need(count($rows) === 1 && $rows[0] === $registration[$key], 'Final source/application row changed.');
        }
        $this->owner($c, $pdo);
    }

    private function body(array $policy): string
    {
        $body = json_encode(['schema' => self::DATASET, 'authority' => 'reviewed_internal_derived_identity', 'policy' => $policy], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->need(strlen($body) <= 65536, 'Adjudication document exceeds bound.');

        return $body;
    }

    private function decisionHash(array $policy): string
    {
        return hash('sha256', $this->body($policy));
    }

    private function path(array $policy): string
    {
        return 'cbb/evaluation-identity/'.$policy['game_id'].'/'.$this->decisionHash($policy).'.json';
    }

    private function hash(array $value): string
    {
        return hash('sha256', serialize($value));
    }

    private function read(string $path, int $size): string
    {
        $stream = Storage::disk('provider-object-storage')->readStream($path);
        $this->need(is_resource($stream), 'Adjudication object unavailable.');
        try {
            $body = stream_get_contents($stream, $size + 1);
        } finally {
            fclose($stream);
        }
        $this->need(is_string($body) && strlen($body) === $size, 'Adjudication object size differs.');

        return $body;
    }

    private function boundRows(Connection $c, PDO $pdo, string $table, string $where, array $bindings, int $cap): void
    {
        if ($c->getDriverName() === 'mysql') {
            $q = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION LIMIT 129');
            $q->execute([$table]);
            $columns = $q->fetchAll(PDO::FETCH_COLUMN);
            $length = 'OCTET_LENGTH';
        } else {
            $columns = array_column($pdo->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_ASSOC), 'name');
            $length = 'length';
        }
        $this->need(count($columns) > 0 && count($columns) <= 128, 'Bounded adjudication schema required.');
        $parts = [];
        foreach ($columns as $column) {
            $this->need(preg_match('/\A[a-z0-9_]+\z/D', $column) === 1, 'Invalid cohort column.');
            $parts[] = 'COALESCE('.$length.'(`'.$column.'`),0)';
        }
        $q = $pdo->prepare('SELECT COUNT(*) n, COALESCE(SUM('.implode('+', $parts).'),0) bytes FROM '.$table.' WHERE '.$where);
        $q->execute($bindings);
        $bound = $q->fetch(PDO::FETCH_ASSOC);
        $this->need((int) $bound['n'] <= $cap && (int) $bound['bytes'] <= 1048576, 'Cohort exceeds pre-hydration row/byte bound.');
    }

    private function frame(Connection $c, PDO $pdo): array
    {
        $this->owner($c, $pdo);

        return ['depth' => $c->transactionLevel(), 'physical_transaction' => $pdo->inTransaction(), 'environment' => config('app.env'), 'code_version' => config('app.code_version')];
    }

    private function owner(Connection $c, PDO $pdo): void
    {
        $this->need($c === DB::connection() && $c->getRawPdo() === $pdo && ($c->getRawReadPdo() === null || $c->getRawReadPdo() === $pdo)
            && $pdo->getAttribute(PDO::ATTR_ERRMODE) === PDO::ERRMODE_EXCEPTION
            && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === $c->getDriverName() && $c->getConfig('read') === null && $c->getConfig('write') === null && $c->getTablePrefix() === '', 'Adjudication source owner differs.');
    }

    private function need(bool $condition, string $reason): void
    {
        if (! $condition) {
            throw new PredictionLifecycleException($reason);
        }
    }
}
