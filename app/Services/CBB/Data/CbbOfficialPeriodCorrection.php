<?php

namespace App\Services\CBB\Data;

use App\Models\CBB\Game;
use App\Models\ProviderImportManifest;
use App\Models\ProviderSourceFile;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/** One reviewed period projection decision; neither a scoring correction framework nor an approval. */
class CbbOfficialPeriodCorrection
{
    public const DATASET = 'cbb_period_correction_v2';

    private const LEGACY_DATASET = 'cbb_period_correction_v1';

    private const LEGACY_CURRENT = 'cbb_team_totals_qualification_v2';

    public const CURRENT = 'cbb_team_totals_qualification_v3';

    public const ORIGINAL = 'cbb_public_period_observation';

    public const INCOMING = 'cbb_summary_period_observation';

    public function __construct(private readonly CanonicalPayloadHasher $hasher, private readonly CbbOfficialTeamTotals $totals, private readonly CbbPeriodObservation $observations) {}

    public function configured(Game $game): bool
    {
        return (int) $game->id === 7959 && (string) $game->espn_event_id === '401928625' && is_array(config('cbb_period_corrections.401928625'));
    }

    public function hasRegistration(Game $game): bool
    {
        return $this->configured($game) && $this->registrations($game)->exists();
    }

    public function inspect(Game $game, string $original): array
    {
        $this->require($this->configured($game), 'No reviewed period correction for this game.');
        $spec = $this->spec();
        $observed = $this->observations->html($original, $spec, $this->totalSpec());
        $this->require(in_array($game->getRawOriginal('period'), [null, 2], true) && $game->venue_name === $observed['venue']['name'] && $game->venue_city === $observed['venue']['city'] && $game->venue_state === $observed['venue']['state'], 'Stored no-overtime/venue context differs.');
        if ($this->hasRegistration($game)) {
            $proof = $this->current($game);
            $decision = $this->decision($game)['document'];

            return ['outcome' => 'already_applied', 'fingerprint' => $decision['plan_sha256'], 'plan' => $decision['plan'], 'proof' => $proof];
        }
        $this->require($this->observations->values($game->home_linescores) === $spec['old_home'] && $this->observations->values($game->away_linescores) === $spec['old_away'], 'Unacknowledged or unexpected period projection; never manufacture a decision.');
        $proof = $this->totals->qualifiedV1($game);
        $this->require($proof !== null, 'Applied and independently verified v1 qualification required.');
        $predecessor = $this->totals->document($game);
        $file = $this->source($game, CbbOfficialTeamTotals::DATASET, $proof['qualification_sha256']);
        $manifest = $this->manifest($file, CbbOfficialTeamTotals::DATASET);
        $derived = $this->derivedFinalPeriod($game);
        $periodChange = ['before' => $game->getRawOriginal('period'), 'after' => 2, 'operation' => $game->getRawOriginal('period') === null ? 'admit_derived_final_period' : 'preserve_existing_value', 'authority' => $derived['proof']];
        $old = ['home' => $game->home_linescores, 'away' => $game->away_linescores];
        $new = ['home' => $old['home'], 'away' => $this->observations->replace($old['away'], $spec['new_away'])];
        foreach (['home', 'away'] as $side) {
            $this->require($spec['new_'.$side] === $this->observations->values($new[$side]) && array_sum($spec['old_'.$side]) === (int) $game->{$side.'_score'} && array_sum($spec['new_'.$side]) === (int) $game->{$side.'_score'}, 'Admitted periods do not reconcile to unchanged finals.');
        }
        $plan = ['schema' => self::DATASET, 'scope' => 'game_period_projection_only', 'policy_sha256' => $this->hasher->hash($spec), 'review_reference' => $spec['review_reference'], 'target' => $this->target($game), 'execution_code_version' => config('app.code_version'), 'pre_game_sha256' => $this->gameHash($game), 'period_change' => $periodChange, 'unchanged_components' => $this->components($game), 'registration_preimage_sha256' => $this->registrationHash($game), 'predecessor' => ['source_file_id' => $file->id, 'manifest_id' => $manifest->id, 'qualification_sha256' => $proof['qualification_sha256'], 'document' => $predecessor], 'original_observation' => $observed, 'unavailable_api_summary' => $spec['unavailable_api_summary'], 'old_periods' => $old, 'new_periods' => $new, 'original_conflict' => $predecessor['period_conflict'], 'compatibility' => $spec['compatibility']];

        return ['outcome' => 'inspect_only', 'fingerprint' => $this->hasher->hash($plan), 'plan' => $plan];
    }

    public function apply(Game $game, string $original, string $fingerprint, string $reviewReference): array
    {
        $prepared = $this->inspect($game, $original);
        $this->require(hash_equals($prepared['fingerprint'], $fingerprint) && $reviewReference === $this->spec()['review_reference'], 'Exact reviewed period plan/reference required.');
        if ($prepared['outcome'] === 'already_applied') {
            return [...$prepared['proof'], 'outcome' => 'acknowledged_repeat', 'rows_written' => 0];
        }
        $plan = $prepared['plan'];
        $declaration = ['schema' => self::DATASET, 'plan_sha256' => $fingerprint, 'plan' => $plan, 'authority_limit' => 'Candidate declaration only; SQL application linkage and current postimage are separately required.'];
        $declarationHash = $this->hasher->hash($declaration);
        $postContext = [...$plan['predecessor']['document']['context'], 'home_linescores' => $plan['new_periods']['home'], 'away_linescores' => $plan['new_periods']['away'], 'period' => 2];
        $currentDocument = ['schema' => self::CURRENT, 'declaration_sha256' => $declarationHash, 'plan_sha256' => $fingerprint, 'predecessor_sha256' => $plan['predecessor']['qualification_sha256'], 'target' => $plan['target'], 'context' => $postContext, 'core_rows' => $plan['predecessor']['document']['rows'], 'old_periods' => $plan['old_periods'], 'new_periods' => $plan['new_periods'], 'period_change' => $plan['period_change'], 'authority_limit' => 'Explicit applied period projection and current core proof only.'];
        $currentHash = $this->hasher->hash($currentDocument);
        $store = $this->totals;
        $disk = $store->disk();
        $store->putEvidence($disk, $this->path(self::ORIGINAL, $plan['original_observation']['body_sha256'], 'html'), $original);
        $store->putEvidence($disk, $this->path(self::DATASET, $declarationHash), $this->hasher->encode($declaration));
        $store->putEvidence($disk, $this->path(self::CURRENT, $currentHash), $this->hasher->encode($currentDocument));
        $connection = $game->getConnection();
        $pdo = $connection->getPdo();
        $this->require($connection->getReadPdo() === $pdo, 'Period admission requires one physical PDO.');

        return $connection->transaction(function () use ($game, $connection, $original, $plan, $fingerprint, $declaration, $declarationHash, $currentDocument, $currentHash, $pdo): array {
            $this->require($connection->getPdo() === $pdo && $connection->getReadPdo() === $pdo && $pdo->inTransaction() && $connection->transactionLevel() >= 1, 'Physical period transaction entry differs.');
            $locked = Game::on($connection->getName())->whereKey($game->id)->lockForUpdate()->firstOrFail();
            $fresh = $this->inspect($locked, $original);
            $this->require($fresh['outcome'] === 'inspect_only' && hash_equals($fingerprint, $fresh['fingerprint']), 'Period plan preimage/registration/component drift.');
            $update = $connection->table($locked->getTable())->where('id', $locked->id);
            $plan['period_change']['before'] === null ? $update->whereNull('period') : $update->where('period', $plan['period_change']['before']);
            if ($connection->getDriverName() === 'mysql') {
                $update->whereRaw('away_linescores = CAST(? AS JSON)', [$locked->getRawOriginal('away_linescores')]);
            } else {
                $update->where('away_linescores', $locked->getRawOriginal('away_linescores'));
            }
            $changes = ['away_linescores' => json_encode($plan['new_periods']['away'], JSON_THROW_ON_ERROR)];
            if ($plan['period_change']['before'] === null) {
                $changes['period'] = 2;
            }
            $affected = $update->update($changes);
            $this->require($affected === 1, 'Exactly one period projection row must change.');
            $post = $locked->fresh();
            $this->require($this->gameHashExceptAway($locked) === $this->gameHashExceptAway($post) && $post->away_linescores === $plan['new_periods']['away'] && $post->getRawOriginal('period') === 2 && $this->components($post) === $plan['unchanged_components'], 'Period correction changed an unowned field/component.');
            $raw = $this->register($post, self::ORIGINAL, $plan['original_observation']['body_sha256'], $original, 'text/html', 'espn');
            $decision = $this->register($post, self::DATASET, $declarationHash, $this->hasher->encode($declaration));
            $current = $this->register($post, self::CURRENT, $currentHash, $this->hasher->encode($currentDocument));
            $options = $this->linkOptions($decision, $current, $raw, $declaration);
            $this->link($decision, self::DATASET, $options);
            $this->link($current, self::CURRENT, [...$options, 'application_source_file_id' => $decision->id]);
            $final = $post->fresh();
            $proof = $this->current($final);
            $primary = $this->derivedFinalPeriod($final)['source'];
            $this->assertSqlPostconditions($locked, $plan, [$raw, $decision, $current, $primary], $decision, $current, $options);
            $this->require($connection->getPdo() === $pdo && $connection->getReadPdo() === $pdo && $pdo->inTransaction(), 'Physical period commit owner differs.');

            return [...$proof, 'outcome' => 'applied', 'rows_written' => 1];
        });
    }

    /** Returns current v2 only after authenticating v1 historical context, both source observations and application links. */
    public function current(Game $game): array
    {
        $expectedGame = $game->getRawOriginal();
        $this->require($this->hasRegistration($game), 'No acknowledged period decision.');
        $loaded = $this->decision($game);
        $file = $loaded['file'];
        $decision = $loaded['document'];
        $plan = $decision['plan'];
        $this->require($decision['schema'] === self::DATASET && $this->hasher->hash($plan) === $decision['plan_sha256'] && $plan['scope'] === 'game_period_projection_only' && $plan['policy_sha256'] === $this->hasher->hash($this->spec()) && $plan['review_reference'] === $this->spec()['review_reference'] && $this->hasher->hash($plan['target']) === $this->hasher->hash($this->target($game)), 'Period decision policy/target was altered.');
        $spec = $this->spec();
        $this->require($this->observations->values($plan['old_periods']['home']) === $spec['old_home'] && $this->observations->values($plan['old_periods']['away']) === $spec['old_away']
            && $this->hasher->hash($plan['new_periods']['home']) === $this->hasher->hash($plan['old_periods']['home'])
            && $this->hasher->hash($plan['new_periods']['away']) === $this->hasher->hash($this->observations->replace($plan['old_periods']['away'], $spec['new_away']))
            && $plan['compatibility'] === $spec['compatibility'] && $this->hasher->hash($plan['unavailable_api_summary']) === $this->hasher->hash($spec['unavailable_api_summary'])
            && (int) $game->period === 2, 'Period decision postimage/compatibility is outside reviewed policy.');
        $change = $plan['period_change'] ?? null;
        $derived = $this->derivedFinalPeriod($game);
        $changeKeys = is_array($change) ? array_keys($change) : [];
        sort($changeKeys);
        $this->require(is_array($change) && $changeKeys === ['after', 'authority', 'before', 'operation'] && in_array($change['before'], [null, 2], true) && $change['after'] === 2
            && $change['operation'] === ($change['before'] === null ? 'admit_derived_final_period' : 'preserve_existing_value') && $this->hasher->hash($change['authority']) === $this->hasher->hash($derived['proof']), 'Derived final-period authority or historical preimage differs.');
        $historical = $this->historical($game, $plan['old_periods'], $change['before']);
        $v1 = $this->totals->qualifiedV1($historical);
        $this->require($v1 !== null && $v1['qualification_sha256'] === $plan['predecessor']['qualification_sha256'] && $this->hasher->hash($this->totals->document($historical)) === $this->hasher->hash($plan['predecessor']['document']), 'Period predecessor context/core/source no longer verifies.');
        $parentFile = $this->source($game, CbbOfficialTeamTotals::DATASET, $v1['qualification_sha256']);
        $parentManifest = $this->manifest($parentFile, CbbOfficialTeamTotals::DATASET);
        $this->require($parentFile->id === $plan['predecessor']['source_file_id'] && $parentManifest->id === $plan['predecessor']['manifest_id'], 'Period predecessor linkage changed.');
        $raw = $this->source($game, self::ORIGINAL, $plan['original_observation']['body_sha256'], 'espn');
        $rawBody = $this->readSource($raw, self::ORIGINAL, 'text/html', 'espn');
        $observed = $this->observations->html($rawBody, $this->spec(), $this->totalSpec());
        $this->require($this->hasher->hash($observed) === $this->hasher->hash($plan['original_observation']), 'Original typed public observation differs.');
        $currentFiles = $this->registrations($game)->where('dataset', self::CURRENT)->limit(2)->get();
        $this->require($currentFiles->count() === 1, 'Exactly one current period qualification required.');
        $currentFile = $currentFiles->first();
        $document = json_decode($this->readSource($currentFile, self::CURRENT), true, 128, JSON_THROW_ON_ERROR);
        $context = [...$plan['predecessor']['document']['context'], 'home_linescores' => $plan['new_periods']['home'], 'away_linescores' => $plan['new_periods']['away'], 'period' => 2];
        $expected = ['schema' => self::CURRENT, 'declaration_sha256' => $file->sha256, 'plan_sha256' => $decision['plan_sha256'], 'predecessor_sha256' => $v1['qualification_sha256'], 'target' => $plan['target'], 'context' => $context, 'core_rows' => $plan['predecessor']['document']['rows'], 'old_periods' => $plan['old_periods'], 'new_periods' => $plan['new_periods'], 'period_change' => $plan['period_change'], 'authority_limit' => 'Explicit applied period projection and current core proof only.'];
        $this->require($this->hasher->hash($document) === $this->hasher->hash($expected) && $this->hasher->hash($game->home_linescores) === $this->hasher->hash($plan['new_periods']['home']) && $this->hasher->hash($game->away_linescores) === $this->hasher->hash($plan['new_periods']['away']), 'Unacknowledged period postimage/current proof.');
        $options = $this->linkOptions($file, $currentFile, $raw, $decision);
        $this->verifyLink($file, self::DATASET, $options);
        $this->verifyLink($currentFile, self::CURRENT, [...$options, 'application_source_file_id' => $file->id]);

        $this->sealCurrentRead($game, $expectedGame, [$raw, $file, $currentFile, $derived['source']], $file, $currentFile, $options);

        return ['outcome' => 'qualified_retained', 'generation' => 2, 'provider' => 'school_official', 'qualification_sha256' => $currentFile->sha256, 'declaration_sha256' => $file->sha256, 'rows_written' => 0, 'core_rows' => $document['core_rows'], 'period_conflict' => [...$plan['original_conflict'], 'resolved' => true, 'original_conflict' => $plan['original_conflict'], 'resolution' => 'applied_reverified_period_decision', 'declaration_sha256' => $file->sha256]];
    }

    /** Prepare only the real decoded header outside the summary transaction; no API call or synthetic header. */
    public function prepareSummary(Game $game, array $data): ?array
    {
        if (! $this->configured($game)) {
            return null;
        }
        if (! $this->hasRegistration($game)) {
            $this->require($this->observations->values($game->home_linescores) === $this->spec()['old_home'] && $this->observations->values($game->away_linescores) === $this->spec()['old_away'], 'Unacknowledged period projection blocks summary overwrite.');

            return null;
        }
        $proof = $this->current($game);
        $observation = ['schema' => self::INCOMING, 'semantics' => 'canonical_actual_decoded_header_not_raw_wire', 'header' => $data['header'] ?? null, 'game_info' => $data['gameInfo'] ?? null];
        $this->summaryValues($data, $game);
        $body = $this->hasher->encode($observation);
        $this->require(strlen($body) <= 262144, 'Bounded actual summary header required.');
        $hash = hash('sha256', $body);
        $this->totals->putEvidence($this->totals->disk(), $this->path(self::INCOMING, $hash), $body);

        return ['sha256' => $hash, 'bytes' => strlen($body), 'declaration_sha256' => $proof['declaration_sha256'], 'header_sha256' => $this->hasher->hash(['header' => $observation['header'], 'game_info' => $observation['game_info']])];
    }

    public function filterSummary(Game $game, array $data, array $updates, ?array $prepared): array
    {
        if (! $this->configured($game)) {
            return $updates;
        }
        if (! $this->hasRegistration($game)) {
            $this->require($prepared === null && $this->observations->values($game->home_linescores) === $this->spec()['old_home']
                && $this->observations->values($game->away_linescores) === $this->spec()['old_away'], 'Unexpected prepared observation or unacknowledged period projection.');

            return $updates;
        }
        $this->require($game->getConnection()->transactionLevel() > 0, 'Period summary guard requires the existing game transaction.');
        $proof = $this->current($game);
        $this->require($prepared !== null && $proof['declaration_sha256'] === $prepared['declaration_sha256'] && $this->hasher->hash(['header' => $data['header'] ?? null, 'game_info' => $data['gameInfo'] ?? null]) === $prepared['header_sha256'], 'Prepared real header/decision binding differs.');
        $body = $this->totals->readEvidence($this->totals->disk(), $this->path(self::INCOMING, $prepared['sha256']), $prepared['bytes']);
        $this->require(hash_equals($prepared['sha256'], hash('sha256', $body)), 'Prepared summary observation was altered.');
        $observation = json_decode($body, true, 128, JSON_THROW_ON_ERROR);
        $this->require($this->hasher->hash(['header' => $observation['header'], 'game_info' => $observation['game_info']]) === $prepared['header_sha256'], 'Archived actual header differs.');
        $periods = $this->summaryValues($data, $game);
        foreach (['home', 'away'] as $side) {
            $this->require((int) ($updates[$side.'_score'] ?? -1) === (int) $game->{$side.'_score'} && $this->observations->values($updates[$side.'_linescores'] ?? null) === $periods[$side], 'Assigned summary facts differ from real observed header.');
        }
        $this->require(($updates['status'] ?? null) === 'STATUS_FINAL', 'Period decision cannot authorize a changed final state.');
        $source = $this->register($game, self::INCOMING, $prepared['sha256'], $body, 'application/json', 'espn');
        $options = ['schema' => self::INCOMING, 'declaration_sha256' => $proof['declaration_sha256'], 'header_sha256' => $prepared['header_sha256'], 'periods' => $periods, 'source_terminal_period' => data_get($data, 'header.competitions.0.status.period'), 'retained_terminal_period' => $game->period, 'disposition' => $periods['away'] === $this->spec()['old_away'] ? 'acknowledged_original_conflict_retained' : 'observed_convergence_retained'];
        $this->link($source, self::INCOMING, $options, 'espn');

        return [...$updates, 'home_linescores' => $game->home_linescores, 'away_linescores' => $game->away_linescores, 'period' => $game->period];
    }

    public function refuseScoreboardSummary(Game $game): void
    {
        if ($this->configured($game) && ($this->hasRegistration($game) || $this->observations->values($game->away_linescores) !== $this->spec()['old_away'])) {
            throw new RuntimeException('CBB scoreboard-summary period update requires a separately reviewed observation path.');
        }
    }

    private function summaryValues(array $data, Game $game): array
    {
        $this->require((string) data_get($data, 'header.id') === (string) $game->espn_event_id && (int) data_get($data, 'header.season.year') === (int) $game->season && data_get($data, 'header.competitions.0.status.type.name') === 'STATUS_FINAL', 'Incoming summary owner/season/final differs.');
        $competition = data_get($data, 'header.competitions.0');
        $this->require(is_array($competition) && count($competition['competitors'] ?? []) === 2, 'Two incoming summary competitors required.');
        $date = $competition['date'] ?? null;
        $this->require(is_string($date) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(?::[0-9]{2})?Z\z/', $date) === 1
            && CarbonImmutable::parse($date)->utc()->format('Y-m-d\TH:i\Z') === $this->spec()['expected_utc_date']
            && in_array($competition['status']['period'] ?? null, [null, 2], true), 'Incoming summary clock/no-overtime context differs.');
        if (array_key_exists('gameInfo', $data)) {
            $info = $data['gameInfo'];
            $this->require(is_array($info) && data_get($info, 'venue.fullName') === $game->venue_name && data_get($info, 'venue.address.city') === $game->venue_city
                && data_get($info, 'venue.address.state') === $game->venue_state && ($info['attendance'] ?? null) === $this->totalSpec()['official_attendance'], 'Incoming summary venue/attendance context differs.');
        }
        $periods = [];
        foreach ($competition['competitors'] as $team) {
            $side = $team['homeAway'] ?? null;
            $this->require(in_array($side, ['home', 'away'], true) && ! isset($periods[$side]) && (string) data_get($team, 'team.id') === $this->totalSpec()[$side]['espn_id'] && (string) ($team['score'] ?? '') === (string) $game->{$side.'_score'}, 'Incoming summary side/team/final differs.');
            $periods[$side] = $this->observations->values($team['linescores'] ?? null);
        }
        $spec = $this->spec();
        $this->require($periods['home'] === $spec['old_home'] && in_array($periods['away'], [$spec['old_away'], $spec['new_away']], true), 'Incoming period allocation is outside the finite reviewed compatibility policy.');

        return $periods;
    }

    private function historical(Game $game, array $periods, ?int $period): Game
    {
        $clone = clone $game;
        $clone->setRawAttributes([...$game->getAttributes(), 'home_linescores' => json_encode($periods['home'], JSON_THROW_ON_ERROR), 'away_linescores' => json_encode($periods['away'], JSON_THROW_ON_ERROR), 'period' => $period], true);

        return $clone;
    }

    private function decision(Game $game): array
    {
        $files = $this->registrations($game)->where('dataset', self::DATASET)->limit(2)->get();
        $this->require($files->count() === 1, 'Exactly one acknowledged period declaration required.');
        $file = $files->first();
        $document = json_decode($this->readSource($file, self::DATASET), true, 128, JSON_THROW_ON_ERROR);

        return ['file' => $file, 'document' => $document];
    }

    private function registrations(Game $game): Builder
    {
        return ProviderSourceFile::on($game->getConnectionName())->where('provider', 'school_official')->whereIn('dataset', [self::DATASET, self::CURRENT, self::LEGACY_DATASET, self::LEGACY_CURRENT])->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->where(fn ($q) => $q->where('metadata->game_id', 7959)->orWhere('object_key', 'like', 'cbb/sources/7959/period-%'));
    }

    private function registrationHash(Game $game): string
    {
        return $this->hasher->hash($this->registrations($game)->orderBy('id')->get()->toArray());
    }

    private function source(Game $game, string $dataset, string $hash, string $provider = 'school_official'): ProviderSourceFile
    {
        $file = ProviderSourceFile::on($game->getConnectionName())->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->where('provider', $provider)->where('dataset', $dataset)->where('sha256', $hash)->first();
        $this->require($file !== null, 'Period evidence registration unavailable.');

        return $file;
    }

    private function manifest(ProviderSourceFile $file, string $dataset, string $provider = 'school_official'): ProviderImportManifest
    {
        $records = ProviderImportManifest::on($file->getConnectionName())->where('provider_source_file_id', $file->id)->where('provider', $provider)->where('dataset', $dataset)->when($file->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->limit(2)->get();
        $this->require($records->count() === 1, 'Exactly one period evidence linkage required.');

        return $records->first();
    }

    private function readSource(ProviderSourceFile $file, string $dataset, string $type = 'application/json', string $provider = 'school_official'): string
    {
        $extension = $type === 'text/html' ? 'html' : 'json';
        $path = $this->path($dataset, $file->sha256, $extension);
        $this->totals->verifySource($file, $dataset, $file->sha256, $path, $file->size_bytes, $type, $provider);
        $body = $this->totals->readEvidence($this->totals->disk(), $path, $file->size_bytes);
        $this->require(hash_equals($file->sha256, hash('sha256', $body)), 'Period evidence bytes altered.');

        return $body;
    }

    private function register(Game $game, string $dataset, string $hash, string $body, string $type = 'application/json', string $provider = 'school_official'): ProviderSourceFile
    {
        return $this->totals->registerSource($game->getConnection()->getName(), $dataset, $hash, $this->path($dataset, $hash, $type === 'text/html' ? 'html' : 'json'), strlen($body), $type, $provider, 'game_period_projection_only');
    }

    private function linkOptions(ProviderSourceFile $decision, ProviderSourceFile $current, ProviderSourceFile $raw, array $document): array
    {
        return ['schema' => self::DATASET, 'decision_source_file_id' => $decision->id, 'decision_sha256' => $decision->sha256, 'current_source_file_id' => $current->id, 'current_sha256' => $current->sha256, 'original_source_file_id' => $raw->id, 'original_sha256' => $raw->sha256, 'plan_sha256' => $document['plan_sha256'], 'predecessor' => array_intersect_key($document['plan']['predecessor'], array_flip(['source_file_id', 'manifest_id', 'qualification_sha256'])), 'target_sha256' => $this->hasher->hash($document['plan']['target'])];
    }

    private function link(ProviderSourceFile $file, string $dataset, array $options, string $provider = 'school_official'): void
    {
        $record = ProviderImportManifest::on($file->getConnectionName())->firstOrCreate(['provider_source_file_id' => $file->id, 'provider' => $provider, 'dataset' => $dataset], ['status' => 'completed', 'options' => $options, 'rows_read' => 1, 'rows_imported' => 1, 'rows_skipped' => 0, 'started_at' => now(), 'completed_at' => now()]);
        $this->require($this->hasher->hash($record->options) === $this->hasher->hash($options), 'Period application linkage differs.');
    }

    private function verifyLink(ProviderSourceFile $file, string $dataset, array $options): void
    {
        $record = $this->manifest($file, $dataset);
        $this->require($this->hasher->hash($record->options) === $this->hasher->hash($options), 'Period application linkage was altered.');
    }

    /** Final callback-free reads fence both admitted fields and all unowned state after model events. */
    private function assertSqlPostconditions(Game $before, array $plan, array $sources, ProviderSourceFile $decision, ProviderSourceFile $current, array $options): void
    {
        $pdo = $before->getConnection()->getPdo();
        $this->require($before->getConnection()->getReadPdo() === $pdo && $pdo->inTransaction(), 'Captured period postcondition owner differs.');
        $rows = $this->rawRows($pdo, 'SELECT * FROM cbb_games WHERE id=? LIMIT 1', [$before->id]);
        $this->require(count($rows) === 1, 'Period game postimage missing.');
        $row = $rows[0];
        $this->require($this->hasher->hash(array_diff_key($row, ['away_linescores' => true, 'period' => true])) === $this->gameHashExceptAway($before)
            && $row['period'] === 2
            && $this->hasher->hash(json_decode($row['away_linescores'], true, 128, JSON_THROW_ON_ERROR)) === $this->hasher->hash($plan['new_periods']['away'])
            && $this->rawComponents($before, $pdo) === $plan['unchanged_components'], 'Period postcondition drift after application callbacks.');
        $this->sealSourcesAndLinks($pdo, $sources, $decision, $current, $options);
    }

    private function rawRows(\PDO $pdo, string $sql, array $bindings): array
    {
        $statement = $pdo->prepare($sql);
        $this->require($statement !== false && $statement->execute($bindings), 'Period raw seal read refused.');

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function rawComponents(Game $game, \PDO $pdo): array
    {
        $out = [];
        foreach (['cbb_team_stats' => 2, 'cbb_player_stats' => 500, 'cbb_plays' => 5000, 'cbb_predictions' => 100] as $table => $limit) {
            $rows = $this->rawRows($pdo, 'SELECT * FROM '.$table.' WHERE game_id=? ORDER BY id LIMIT '.($limit + 1), [$game->id]);
            $this->require(count($rows) <= $limit, 'Period raw component bound exceeded.');
            $out[$table] = $this->hasher->hash($rows);
        }

        return $out;
    }

    private function sealSourcesAndLinks(\PDO $pdo, array $sources, ProviderSourceFile $decision, ProviderSourceFile $current, array $options): void
    {
        foreach ($sources as $source) {
            $rows = $this->rawRows($pdo, 'SELECT * FROM provider_source_files WHERE id=? LIMIT 1', [$source->id]);
            $this->require(count($rows) === 1 && $this->sourceRowHash($rows[0]) === $this->sourceRowHash($source->getRawOriginal()), 'Period source registration postcondition drift.');
        }
        foreach ([[$decision, self::DATASET, $options], [$current, self::CURRENT, [...$options, 'application_source_file_id' => $decision->id]]] as [$source, $dataset, $expected]) {
            $links = $this->rawRows($pdo, 'SELECT options FROM provider_import_manifests WHERE provider_source_file_id=? AND provider=? AND dataset=? LIMIT 2', [$source->id, 'school_official', $dataset]);
            $this->require(count($links) === 1 && $this->hasher->hash(json_decode($links[0]['options'], true, 128, JSON_THROW_ON_ERROR)) === $this->hasher->hash($expected), 'Period linkage postcondition drift.');
        }
    }

    private function sourceRowHash(array $row): string
    {
        // A newly inserted Eloquent source omits the known nullable compression default until refreshed.
        $row += ['compression' => null];
        // Native JSON storage normalizes key order; compare the complete typed JSON object, never drop keys.
        if (is_string($row['metadata'] ?? null)) {
            $row['metadata'] = json_decode($row['metadata'], true, 128, JSON_THROW_ON_ERROR);
        }

        return $this->hasher->hash($row);
    }

    private function sealCurrentRead(Game $game, array $expectedGame, array $sources, ProviderSourceFile $decision, ProviderSourceFile $current, array $options): void
    {
        $pdo = $game->getConnection()->getPdo();
        $this->require($game->getConnection()->getReadPdo() === $pdo, 'Period read seal owner differs.');
        $rows = $this->rawRows($pdo, 'SELECT * FROM cbb_games WHERE id=? LIMIT 1', [$game->id]);
        $this->require(count($rows) === 1 && $rows[0]['period'] === 2 && $this->hasher->hash($rows[0]) === $this->hasher->hash($expectedGame), 'Period current read context drift.');
        $this->sealSourcesAndLinks($pdo, $sources, $decision, $current, $options);
    }

    /** Reviewed transcription authority plus actual registered primary bytes; never runtime PDF OCR or provider status.period. */
    private function derivedFinalPeriod(Game $game): array
    {
        $authority = $this->spec()['final_period_authority'] ?? null;
        $total = $this->totalSpec();
        $this->require(is_array($authority) && array_keys($authority) === ['version', 'basis', 'value', 'primary', 'reviewed_printed_structure', 'school_correspondence', 'interpretation_limit']
            && $authority['version'] === 'cbb7959-derived-final-period-v1' && $authority['basis'] === 'derived_from_reviewed_full_final_period_structure' && $authority['value'] === 2,
            'Explicit reviewed derived final-period authority required.');
        $structure = ['headers' => [1, 2, 'Total'], 'home_periods' => [30, 31], 'away_periods' => [35, 49], 'home_final' => 61, 'away_final' => 84, 'extra_period_columns' => []];
        $this->require($authority['reviewed_printed_structure'] === $structure && $structure['home_periods'] === $this->spec()['new_home'] && $structure['away_periods'] === $this->spec()['new_away']
            && array_sum($structure['home_periods']) === (int) $game->home_score && array_sum($structure['away_periods']) === (int) $game->away_score,
            'Reviewed complete two-period final structure differs.');
        $primary = $authority['primary'];
        $this->require($primary === ['sha256' => $total['primary']['sha256'], 'bytes' => $total['primary']['bytes'], 'page' => 1], 'Derived primary PDF identity differs.');
        $this->require($authority['school_correspondence'] === ['sha256' => 'f5dc2e33c8f307a43f0768ed80804833c509ce389e3ef4af25d7bf85c90814a3', 'bytes' => 1175585, 'pointer' => '/data/2/result/line_scores/periods', 'value' => ['1', '2', 'F'], 'verification' => 'reviewed_retained_school_structure_not_runtime_body_verification'],
            'Reviewed corroborating school final structure differs.');
        $file = $this->source($game, 'cbb_official_team_totals_pdf', $primary['sha256']);
        $path = 'cbb/sources/7959/school-official/'.$primary['sha256'].'.pdf';
        $this->totals->verifySource($file, 'cbb_official_team_totals_pdf', $primary['sha256'], $path, $primary['bytes'], 'application/pdf');
        $body = $this->totals->readEvidence($this->totals->disk(), $path, $primary['bytes']);
        $this->require(str_starts_with($body, '%PDF-') && hash_equals($primary['sha256'], hash('sha256', $body)), 'Derived primary PDF bytes differ.');

        return ['proof' => [...$authority, 'primary_source_file_id' => $file->id], 'source' => $file];
    }

    private function components(Game $game): array
    {
        $out = [];
        foreach (['cbb_team_stats' => 2, 'cbb_player_stats' => 500, 'cbb_plays' => 5000, 'cbb_predictions' => 100] as $table => $limit) {
            $rows = $game->getConnection()->table($table)->where('game_id', $game->id)->orderBy('id')->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->limit($limit + 1)->get();
            $this->require($rows->count() <= $limit, 'Period side-effect fingerprint bound.');
            $out[$table] = $this->hasher->hash($rows->map(fn ($r) => (array) $r)->all());
        }

        return $out;
    }

    private function gameHash(Game $game): string
    {
        return $this->hasher->hash($game->getRawOriginal());
    }

    private function gameHashExceptAway(Game $game): string
    {
        return $this->hasher->hash(array_diff_key($game->getRawOriginal(), ['away_linescores' => true, 'period' => true]));
    }

    private function target(Game $game): array
    {
        $connection = $game->getConnection();
        if ($connection->getDriverName() === 'sqlite') {
            $this->require(config('app.env') === 'testing' && $connection->getDatabaseName() === ':memory:', 'Only synthetic in-memory SQLite period plans supported.');

            return ['driver' => 'sqlite', 'database' => ':memory:', 'owner' => spl_object_id($connection->getPdo()), 'environment' => 'testing'];
        }
        $this->require($connection->getDriverName() === 'mysql', 'Native MySQL period target required.');
        $row = (array) $connection->selectOne('SELECT @@server_uuid AS server_uuid,DATABASE() AS database_name');

        return ['driver' => 'mysql', 'server_uuid' => strtolower($row['server_uuid']), 'database' => $row['database_name'], 'environment' => config('app.env')];
    }

    private function path(string $dataset, string $hash, string $extension = 'json'): string
    {
        $this->require(preg_match('/\A[a-f0-9]{64}\z/', $hash) === 1, 'Exact period content hash required.');

        return 'cbb/sources/7959/period-'.$dataset.'/'.$hash.'.'.$extension;
    }

    private function spec(): array
    {
        $spec = config('cbb_period_corrections.401928625');
        $this->require(is_array($spec) && $spec['version'] === 'cbb-period-correction-v2' && $spec['scope'] === 'game_period_projection_only' && $spec['old_home'] === [30, 31] && $spec['old_away'] === [33, 51] && $spec['new_home'] === [30, 31] && $spec['new_away'] === [35, 49], 'Exact reviewed period policy required.');

        return $spec;
    }

    private function totalSpec(): array
    {
        return config('cbb_official_sources.team_totals.401928625');
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}
