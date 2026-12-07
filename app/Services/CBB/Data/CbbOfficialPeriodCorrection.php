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
    public const DATASET = 'cbb_period_correction_v1';

    public const CURRENT = 'cbb_team_totals_qualification_v2';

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
        $this->require((int) $game->period === 2 && $game->venue_name === $observed['venue']['name'] && $game->venue_city === $observed['venue']['city'] && $game->venue_state === $observed['venue']['state'], 'Stored no-overtime/venue context differs.');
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
        $old = ['home' => $game->home_linescores, 'away' => $game->away_linescores];
        $new = ['home' => $old['home'], 'away' => $this->observations->replace($old['away'], $spec['new_away'])];
        foreach (['home', 'away'] as $side) {
            $this->require($spec['new_'.$side] === $this->observations->values($new[$side]) && array_sum($spec['old_'.$side]) === (int) $game->{$side.'_score'} && array_sum($spec['new_'.$side]) === (int) $game->{$side.'_score'}, 'Admitted periods do not reconcile to unchanged finals.');
        }
        $plan = ['schema' => self::DATASET, 'scope' => 'game_period_projection_only', 'policy_sha256' => $this->hasher->hash($spec), 'review_reference' => $spec['review_reference'], 'target' => $this->target($game), 'execution_code_version' => config('app.code_version'), 'pre_game_sha256' => $this->gameHash($game), 'unchanged_components' => $this->components($game), 'registration_preimage_sha256' => $this->registrationHash($game), 'predecessor' => ['source_file_id' => $file->id, 'manifest_id' => $manifest->id, 'qualification_sha256' => $proof['qualification_sha256'], 'document' => $predecessor], 'original_observation' => $observed, 'unavailable_api_summary' => $spec['unavailable_api_summary'], 'old_periods' => $old, 'new_periods' => $new, 'original_conflict' => $predecessor['period_conflict'], 'compatibility' => $spec['compatibility']];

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
        $postContext = [...$plan['predecessor']['document']['context'], 'home_linescores' => $plan['new_periods']['home'], 'away_linescores' => $plan['new_periods']['away']];
        $currentDocument = ['schema' => self::CURRENT, 'declaration_sha256' => $declarationHash, 'plan_sha256' => $fingerprint, 'predecessor_sha256' => $plan['predecessor']['qualification_sha256'], 'target' => $plan['target'], 'context' => $postContext, 'core_rows' => $plan['predecessor']['document']['rows'], 'old_periods' => $plan['old_periods'], 'new_periods' => $plan['new_periods'], 'authority_limit' => 'Explicit applied period projection and current core proof only.'];
        $currentHash = $this->hasher->hash($currentDocument);
        $store = $this->totals;
        $disk = $store->disk();
        $store->putEvidence($disk, $this->path(self::ORIGINAL, $plan['original_observation']['body_sha256'], 'html'), $original);
        $store->putEvidence($disk, $this->path(self::DATASET, $declarationHash), $this->hasher->encode($declaration));
        $store->putEvidence($disk, $this->path(self::CURRENT, $currentHash), $this->hasher->encode($currentDocument));
        $connection = $game->getConnection();

        return $connection->transaction(function () use ($game, $connection, $original, $plan, $fingerprint, $declaration, $declarationHash, $currentDocument, $currentHash): array {
            $locked = Game::on($connection->getName())->whereKey($game->id)->lockForUpdate()->firstOrFail();
            $fresh = $this->inspect($locked, $original);
            $this->require($fresh['outcome'] === 'inspect_only' && hash_equals($fingerprint, $fresh['fingerprint']), 'Period plan preimage/registration/component drift.');
            $update = $connection->table($locked->getTable())->where('id', $locked->id);
            if ($connection->getDriverName() === 'mysql') {
                $update->whereRaw('away_linescores = CAST(? AS JSON)', [$locked->getRawOriginal('away_linescores')]);
            } else {
                $update->where('away_linescores', $locked->getRawOriginal('away_linescores'));
            }
            $affected = $update->update(['away_linescores' => json_encode($plan['new_periods']['away'], JSON_THROW_ON_ERROR)]);
            $this->require($affected === 1, 'Exactly one period projection row must change.');
            $post = $locked->fresh();
            $this->require($this->gameHashExceptAway($locked) === $this->gameHashExceptAway($post) && $post->away_linescores === $plan['new_periods']['away'] && $this->components($post) === $plan['unchanged_components'], 'Period correction changed an unowned field/component.');
            $raw = $this->register($post, self::ORIGINAL, $plan['original_observation']['body_sha256'], $original, 'text/html', 'espn');
            $decision = $this->register($post, self::DATASET, $declarationHash, $this->hasher->encode($declaration));
            $current = $this->register($post, self::CURRENT, $currentHash, $this->hasher->encode($currentDocument));
            $options = $this->linkOptions($decision, $current, $raw, $declaration);
            $this->link($decision, self::DATASET, $options);
            $this->link($current, self::CURRENT, [...$options, 'application_source_file_id' => $decision->id]);
            $final = $post->fresh();
            $proof = $this->current($final);
            $this->assertSqlPostconditions($locked, $plan, [$raw, $decision, $current], $decision, $current, $options);

            return [...$proof, 'outcome' => 'applied', 'rows_written' => 1];
        });
    }

    /** Returns current v2 only after authenticating v1 historical context, both source observations and application links. */
    public function current(Game $game): array
    {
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
        $historical = $this->historical($game, $plan['old_periods']);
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
        $context = [...$plan['predecessor']['document']['context'], 'home_linescores' => $plan['new_periods']['home'], 'away_linescores' => $plan['new_periods']['away']];
        $expected = ['schema' => self::CURRENT, 'declaration_sha256' => $file->sha256, 'plan_sha256' => $decision['plan_sha256'], 'predecessor_sha256' => $v1['qualification_sha256'], 'target' => $plan['target'], 'context' => $context, 'core_rows' => $plan['predecessor']['document']['rows'], 'old_periods' => $plan['old_periods'], 'new_periods' => $plan['new_periods'], 'authority_limit' => 'Explicit applied period projection and current core proof only.'];
        $this->require($this->hasher->hash($document) === $this->hasher->hash($expected) && $this->hasher->hash($game->home_linescores) === $this->hasher->hash($plan['new_periods']['home']) && $this->hasher->hash($game->away_linescores) === $this->hasher->hash($plan['new_periods']['away']), 'Unacknowledged period postimage/current proof.');
        $options = $this->linkOptions($file, $currentFile, $raw, $decision);
        $this->verifyLink($file, self::DATASET, $options);
        $this->verifyLink($currentFile, self::CURRENT, [...$options, 'application_source_file_id' => $file->id]);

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
        $options = ['schema' => self::INCOMING, 'declaration_sha256' => $proof['declaration_sha256'], 'header_sha256' => $prepared['header_sha256'], 'periods' => $periods, 'disposition' => $periods['away'] === $this->spec()['old_away'] ? 'acknowledged_original_conflict_retained' : 'observed_convergence_retained'];
        $this->link($source, self::INCOMING, $options, 'espn');

        return [...$updates, 'home_linescores' => $game->home_linescores, 'away_linescores' => $game->away_linescores];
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
            && ($competition['status']['period'] ?? null) === 2, 'Incoming summary clock/no-overtime context differs.');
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

    private function historical(Game $game, array $periods): Game
    {
        $clone = clone $game;
        $clone->setRawAttributes([...$game->getAttributes(), 'home_linescores' => json_encode($periods['home'], JSON_THROW_ON_ERROR), 'away_linescores' => json_encode($periods['away'], JSON_THROW_ON_ERROR)], true);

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
        return ProviderSourceFile::on($game->getConnectionName())->where('provider', 'school_official')->whereIn('dataset', [self::DATASET, self::CURRENT])->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->where(fn ($q) => $q->where('metadata->game_id', 7959)->orWhere('object_key', 'like', 'cbb/sources/7959/period-%'));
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

    /** Final callback-free reads fence SQL state after all model events and proof verification. */
    private function assertSqlPostconditions(Game $before, array $plan, array $sources, ProviderSourceFile $decision, ProviderSourceFile $current, array $options): void
    {
        $connection = $before->getConnection();
        $row = (array) $connection->table($before->getTable())->where('id', $before->id)->first();
        $this->require($this->hasher->hash(array_diff_key($row, ['away_linescores' => true])) === $this->gameHashExceptAway($before)
            && $this->hasher->hash(json_decode($row['away_linescores'], true, 128, JSON_THROW_ON_ERROR)) === $this->hasher->hash($plan['new_periods']['away'])
            && $this->components($before) === $plan['unchanged_components'], 'Period postcondition drift after application callbacks.');
        foreach ($sources as $source) {
            $actual = (array) $connection->table('provider_source_files')->where('id', $source->id)->first();
            foreach (['provider', 'dataset', 'sha256', 'disk', 'object_key', 'content_type'] as $field) {
                $this->require(($actual[$field] ?? null) === $source->{$field}, 'Period source registration postcondition drift.');
            }
            $this->require((int) ($actual['size_bytes'] ?? -1) === $source->size_bytes && (int) data_get(json_decode($actual['metadata'], true, 128, JSON_THROW_ON_ERROR), 'game_id') === 7959, 'Period source metadata postcondition drift.');
        }
        foreach ([[$decision, self::DATASET, $options], [$current, self::CURRENT, [...$options, 'application_source_file_id' => $decision->id]]] as [$source, $dataset, $expected]) {
            $links = $connection->table('provider_import_manifests')->where('provider_source_file_id', $source->id)->where('provider', 'school_official')->where('dataset', $dataset)->limit(2)->get();
            $this->require($links->count() === 1 && $this->hasher->hash(json_decode($links->first()->options, true, 128, JSON_THROW_ON_ERROR)) === $this->hasher->hash($expected), 'Period linkage postcondition drift.');
        }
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
        return $this->hasher->hash(array_diff_key($game->getRawOriginal(), ['away_linescores' => true]));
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
        $this->require(is_array($spec) && $spec['scope'] === 'game_period_projection_only' && $spec['old_home'] === [30, 31] && $spec['old_away'] === [33, 51] && $spec['new_home'] === [30, 31] && $spec['new_away'] === [35, 49], 'Exact reviewed period policy required.');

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
