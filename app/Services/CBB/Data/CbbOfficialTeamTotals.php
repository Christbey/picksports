<?php

namespace App\Services\CBB\Data;

use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Models\CBB\TeamStat;
use App\Models\ProviderImportManifest;
use App\Models\ProviderSourceFile;
use App\Services\CBB\CbbDataQuality;
use App\Services\Predictions\CanonicalPayloadHasher;
use Aws\S3\Exception\S3Exception;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Qualifies current core totals against reviewed primary bytes, not historical writer identity. */
class CbbOfficialTeamTotals
{
    public const DATASET = 'cbb_team_totals_qualification';

    public const FIELDS = ['field_goals_made', 'field_goals_attempted', 'three_point_made', 'three_point_attempted', 'free_throws_made', 'free_throws_attempted', 'offensive_rebounds', 'defensive_rebounds', 'rebounds', 'assists', 'turnovers', 'blocks', 'steals', 'fouls', 'points'];

    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    public function configured(Game $game): bool
    {
        return is_array(config('cbb_official_sources.team_totals.'.$game->espn_event_id));
    }

    /** A reviewed period conflict is a hold even before any totals application. */
    public function periodConflict(Game $game): ?array
    {
        if (! $this->configured($game)) {
            return null;
        }
        if (app(CbbOfficialPeriodCorrection::class)->hasRegistration($game)) {
            return app(CbbOfficialPeriodCorrection::class)->current($game)['period_conflict'];
        }

        return [...$this->document($game)['period_conflict'], 'resolved' => false];
    }

    /** Review transcript values are pinned to the exact PDF, never reconstructed from players. */
    public function inspect(Game $game, string $primary): array
    {
        $document = $this->document($game);
        $this->verifyPrimary($document, $primary);

        return ['fingerprint' => $this->hasher->hash($document), 'document' => $document, 'outcome' => 'inspect_only', 'rows_written' => 0];
    }

    public function apply(Game $game, string $primary, string $fingerprint, string $reviewReference): array
    {
        $prepared = $this->inspect($game, $primary);
        $this->require(hash_equals($prepared['fingerprint'], $fingerprint) && $reviewReference === $prepared['document']['review_reference'], 'Reviewed primary qualification fingerprint/reference required.');
        $document = $prepared['document'];
        $disk = $this->disk();
        $primaryPath = $this->primaryPath($document);
        $documentPath = $this->documentPath($fingerprint);
        // These candidate evidence objects assert no successful SQL application.
        $this->putEvidence($disk, $primaryPath, $primary);
        $encoded = $this->hasher->encode($document);
        $this->putEvidence($disk, $documentPath, $encoded);
        $connection = $game->getConnection();

        return $connection->transaction(function () use ($game, $connection, $document, $fingerprint, $primaryPath, $documentPath, $encoded): array {
            $locked = Game::on($connection->getName())->whereKey($game->id)->lockForUpdate()->firstOrFail();
            $this->require($this->hasher->hash($this->document($locked)) === $fingerprint, 'Primary qualification context changed.');
            $stored = TeamStat::on($connection->getName())->where('game_id', $locked->id)->orderBy('team_id')->lockForUpdate()->get();
            $expected = collect($document['rows'])->keyBy('team_id');
            foreach ($stored as $row) {
                $candidate = $expected->get($row->team_id);
                $this->require($candidate !== null, 'Unexpected team in existing pair.');
                foreach (self::FIELDS as $field) {
                    $this->require($row->{$field} === null || $this->integer($row->{$field}) === $candidate[$field], 'Existing observed team totals conflict with primary source.');
                }
                $this->require($row->team_type === null || $row->team_type === $candidate['team_type'], 'Existing team side conflicts with primary source.');
            }
            $already = $this->pairMatches($locked, $document);
            $written = 0;
            foreach ($document['rows'] as $attributes) {
                $row = $stored->firstWhere('team_id', $attributes['team_id']) ?? (new TeamStat)->setConnection($connection->getName());
                $row->fill($attributes);
                if (! $row->exists || $row->isDirty()) {
                    $row->save();
                    $written++;
                }
            }
            $this->require($this->pairMatches($locked, $document), 'Whole primary team pair was not applied.');
            $source = $this->registerSource($connection->getName(), 'cbb_official_team_totals_pdf', $document['primary']['sha256'], $primaryPath, $document['primary']['bytes'], 'application/pdf');
            $qualification = $this->registerSource($connection->getName(), self::DATASET, $fingerprint, $documentPath, strlen($encoded), 'application/json');
            $options = ['schema' => self::DATASET.'-v1', 'qualification_sha256' => $fingerprint, 'primary_source_file_id' => $source->id, 'primary_sha256' => $source->sha256, 'context_sha256' => $this->hasher->hash($document['context']), 'core_pair_sha256' => $this->hasher->hash($document['rows'])];
            $manifest = ProviderImportManifest::on($connection->getName())->firstOrCreate(
                ['provider_source_file_id' => $qualification->id, 'provider' => 'school_official', 'dataset' => self::DATASET],
                ['status' => 'completed', 'options' => $options, 'rows_read' => 2, 'rows_imported' => $written, 'rows_skipped' => 2 - $written, 'started_at' => now(), 'completed_at' => now()],
            );
            $this->require($this->hasher->hash($manifest->options) === $this->hasher->hash($options), 'Qualification import linkage differs from reviewed evidence.');
            $proof = $this->qualified($locked);
            $this->require($proof !== null, 'Applied qualification failed independent read-back.');

            return [...$proof, 'outcome' => $already && $written === 0 ? 'qualified_retained' : 'applied', 'rows_written' => $written];
        });
    }

    /** No writes. Every use rechecks spec, actual archived bytes, linkage and the current pair. */
    public function qualified(Game $game): ?array
    {
        if ($this->configured($game) && app(CbbOfficialPeriodCorrection::class)->hasRegistration($game)) {
            return app(CbbOfficialPeriodCorrection::class)->current($game);
        }

        return $this->qualifiedV1($game);
    }

    /** @internal Authenticate v1 at an explicitly supplied context; never rebind its bytes. */
    public function qualifiedV1(Game $game): ?array
    {
        if (! $this->configured($game)) {
            return null;
        }
        $document = $this->document($game);
        $hash = $this->hasher->hash($document);
        $file = ProviderSourceFile::on($game->getConnectionName())->where('provider', 'school_official')->where('dataset', self::DATASET)->where('sha256', $hash)->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
        if ($file === null) {
            return null;
        }
        $encoded = $this->hasher->encode($document);
        $this->verifySource($file, self::DATASET, $hash, $this->documentPath($hash), strlen($encoded), 'application/json');
        $disk = $this->disk();
        $body = $this->readEvidence($disk, $file->object_key, strlen($encoded));
        $this->require(hash_equals($hash, hash('sha256', $body)) && hash_equals($encoded, $body), 'Qualification document was altered.');
        $primary = ProviderSourceFile::on($game->getConnectionName())->where('provider', 'school_official')->where('dataset', 'cbb_official_team_totals_pdf')->where('sha256', $document['primary']['sha256'])->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
        $this->require($primary !== null, 'Primary source registration is unavailable.');
        $this->verifySource($primary, 'cbb_official_team_totals_pdf', $document['primary']['sha256'], $this->primaryPath($document), $document['primary']['bytes'], 'application/pdf');
        $this->verifyPrimary($document, $this->readEvidence($disk, $primary->object_key, $primary->size_bytes));
        $manifest = ProviderImportManifest::on($game->getConnectionName())->where('provider_source_file_id', $file->id)->where('provider', 'school_official')->where('dataset', self::DATASET)->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
        $options = ['schema' => self::DATASET.'-v1', 'qualification_sha256' => $hash, 'primary_source_file_id' => $primary->id, 'primary_sha256' => $primary->sha256, 'context_sha256' => $this->hasher->hash($document['context']), 'core_pair_sha256' => $this->hasher->hash($document['rows'])];
        // Mutable status is deliberately not an admission or approval signal.
        $this->require($manifest !== null && $this->hasher->hash($manifest->options) === $this->hasher->hash($options), 'Qualification import linkage was altered.');
        $this->require($this->pairMatches($game, $document), 'Current team pair no longer matches primary qualification.');

        return ['outcome' => 'qualified_retained', 'provider' => 'school_official', 'qualification_sha256' => $hash, 'rows_written' => 0, 'period_conflict' => $document['period_conflict']];
    }

    public function hasRegistration(Game $game): bool
    {
        return ProviderSourceFile::on($game->getConnectionName())->where('provider', 'school_official')->where('dataset', self::DATASET)->where(fn ($query) => $query->where('metadata->game_id', $game->id)->orWhere('object_key', 'like', 'cbb/sources/'.$game->id.'/team-totals-qualification/%'))->exists();
    }

    public function document(Game $game): array
    {
        $spec = config('cbb_official_sources.team_totals.'.$game->espn_event_id);
        $this->require(is_array($spec), 'No reviewed CBB primary totals specification.');
        foreach (['game_id' => $game->id, 'season' => $game->season] as $field => $actual) {
            $this->require(is_int($spec[$field] ?? null) && $spec[$field] === (int) $actual, 'Primary game/season identity differs.');
        }
        $this->require($game->status === 'STATUS_FINAL' && substr((string) $game->getRawOriginal('game_date'), 0, 10) === $spec['game_date'] && $game->game_time === $spec['game_time'], 'Primary final/date/clock context differs.');
        $rows = [];
        foreach (['home', 'away'] as $side) {
            $s = $spec[$side];
            $this->require((int) $game->{$side.'_team_id'} === $s['team_id'] && (int) $game->{$side.'_score'} === $s['points'] && $game->{$side.'_score'} !== null, 'Primary team side/final differs.');
            $team = Team::on($game->getConnectionName())->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->find($s['team_id']);
            $this->require($team !== null && (string) $team->espn_id === $s['espn_id'], 'Primary provider team binding differs.');
            $totals = $s['totals'];
            $this->require(count($totals) === count(self::FIELDS) && array_diff(self::FIELDS, array_keys($totals)) === [], 'Exact reviewed totals field set required.');
            foreach (self::FIELDS as $field) {
                $this->require(is_int($totals[$field]) && $totals[$field] >= 0, 'Printed totals must be observed nonnegative integers.');
            }
            foreach (['field_goals', 'three_point', 'free_throws'] as $shot) {
                $this->require($totals[$shot.'_made'] <= $totals[$shot.'_attempted'], 'Printed shooting counts do not reconcile.');
            }
            $this->require($totals['three_point_made'] <= $totals['field_goals_made'] && $totals['three_point_attempted'] <= $totals['field_goals_attempted'] && $totals['rebounds'] === $totals['offensive_rebounds'] + $totals['defensive_rebounds'] && 2 * $totals['field_goals_made'] + $totals['three_point_made'] + $totals['free_throws_made'] === $s['points'] && $totals['points'] === $s['points'], 'Printed totals fail final/rebound reconciliation.');
            $this->require($this->periodValues($game->{$side.'_linescores'}) === $spec['period_conflict']['retained_'.$side], 'Retained period context changed; separate review required.');
            $rows[] = ['game_id' => $game->id, 'team_id' => $s['team_id'], 'team_type' => $side, ...$totals];
        }
        $primary = $spec['primary'];
        $this->require(is_string($primary['url'] ?? null) && str_starts_with($primary['url'], 'https://') && preg_match('/\A[a-f0-9]{64}\z/', $primary['sha256'] ?? '') === 1 && is_int($primary['bytes'] ?? null) && $primary['bytes'] > 0 && $primary['bytes'] <= 4194304, 'Reviewed primary source pin invalid.');

        return ['schema' => self::DATASET.'-v1', 'provider' => 'school_official', 'specification_sha256' => $this->hasher->hash($spec), 'review_reference' => $spec['review_reference'], 'primary' => $primary, 'publication_provenance' => $spec['publication_provenance'], 'publication_independence' => $spec['publication_independence'], 'context' => ['game_id' => $game->id, 'event_id' => (string) $game->espn_event_id, 'season' => (int) $game->season, 'game_date' => $spec['game_date'], 'game_time' => $spec['game_time'], 'home_team_id' => $game->home_team_id, 'away_team_id' => $game->away_team_id, 'home_score' => (int) $game->home_score, 'away_score' => (int) $game->away_score, 'home_linescores' => $game->home_linescores, 'away_linescores' => $game->away_linescores, 'venue_name' => $game->venue_name, 'venue_city' => $game->venue_city, 'venue_state' => $game->venue_state, 'neutral_site' => $game->neutral_site], 'selected_fields' => self::FIELDS, 'rows' => $rows, 'period_conflict' => $spec['period_conflict'], 'authority_limit' => 'Current core-pair qualification only, not historical application identity, period correction or approval.'];
    }

    private function pairMatches(Game $game, array $document): bool
    {
        $stored = TeamStat::on($game->getConnectionName())->where('game_id', $game->id)->orderBy('team_id')->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->get();
        if ($stored->count() !== 2) {
            return false;
        }
        foreach ($document['rows'] as $expected) {
            $row = $stored->firstWhere('team_id', $expected['team_id']);
            if ($row === null || $row->team_type !== $expected['team_type']) {
                return false;
            }
            foreach (self::FIELDS as $field) {
                if ($row->{$field} === null || $this->integer($row->{$field}) !== $expected[$field]) {
                    return false;
                }
            }
        }

        return app(CbbDataQuality::class)->boxScoreIssues($game, $stored) === [];
    }

    /** @internal Candidate evidence/registration utility; supplies no application authority. */
    public function registerSource(string $connection, string $dataset, string $hash, string $path, int $bytes, string $type, string $provider = 'school_official', string $scope = 'current_core_team_totals_only'): ProviderSourceFile
    {
        $file = ProviderSourceFile::on($connection)->firstOrCreate(['provider' => $provider, 'dataset' => $dataset, 'sha256' => $hash], ['disk' => $this->disk(), 'object_key' => $path, 'uri' => $this->disk().':'.$path, 'original_filename' => basename($path), 'content_type' => $type, 'size_bytes' => $bytes, 'metadata' => ['game_id' => 7959, 'scope' => $scope]]);
        $this->verifySource($file, $dataset, $hash, $path, $bytes, $type, $provider);

        return $file;
    }

    /** @internal Candidate evidence/registration utility; supplies no application authority. */
    public function verifySource(ProviderSourceFile $file, string $dataset, string $hash, string $path, int $bytes, string $type, string $provider = 'school_official'): void
    {
        $this->require($file->provider === $provider && $file->dataset === $dataset && $file->sha256 === $hash && $file->disk === $this->disk() && $file->object_key === $path && $file->size_bytes === $bytes && $file->content_type === $type && (int) data_get($file->metadata, 'game_id') === 7959, 'Primary source registration was altered.');
    }

    private function verifyPrimary(array $document, string $body): void
    {
        $this->require(strlen($body) === $document['primary']['bytes'] && str_starts_with($body, '%PDF-') && hash_equals($document['primary']['sha256'], hash('sha256', $body)), 'Exact reviewed primary PDF bytes required.');
    }

    /** @internal Candidate evidence/registration utility; supplies no application authority. */
    public function disk(): string
    {
        $disk = config('cbb_official_sources.disk');
        $this->require(is_string($disk) && config('filesystems.disks.'.$disk.'.visibility') === 'private', 'Private qualification source disk required.');

        return $disk;
    }

    private function primaryPath(array $document): string
    {
        return 'cbb/sources/7959/school-official/'.$document['primary']['sha256'].'.pdf';
    }

    private function documentPath(string $hash): string
    {
        return 'cbb/sources/7959/team-totals-qualification/'.$hash.'.json';
    }

    /** @internal Candidate evidence/registration utility; supplies no application authority. */
    public function readEvidence(string $disk, string $path, int $bytes): string
    {
        $this->require($bytes > 0 && $bytes <= 4194304 && Storage::disk($disk)->size($path) === $bytes, 'Source object size mismatch.');
        $body = Storage::disk($disk)->get($path);
        $this->require(strlen($body) === $bytes, 'Source object read size mismatch.');

        return $body;
    }

    /** @internal Candidate evidence/registration utility; supplies no application authority. */
    public function putEvidence(string $disk, string $path, string $body): void
    {
        if (Storage::disk($disk)->exists($path)) {
            $this->require(hash_equals(hash('sha256', $body), hash('sha256', $this->readEvidence($disk, $path, strlen($body)))), 'Existing evidence object differs; never overwrite.');

            return;
        }
        $store = Storage::disk($disk);
        $driver = config('filesystems.disks.'.$disk.'.driver');
        if ($driver === 's3') {
            $config = $store->getConfig();
            $this->require(empty($config['root']) && is_string($config['bucket'] ?? null), 'Unprefixed private source S3 disk required.');
            try {
                $store->getClient()->putObject(['Bucket' => $config['bucket'], 'Key' => $path, 'Body' => $body, 'ContentLength' => strlen($body), 'ACL' => 'private', 'IfNoneMatch' => '*']);
            } catch (S3Exception $exception) {
                $this->require($exception->getStatusCode() === 412 && $exception->getAwsErrorCode() === 'PreconditionFailed', 'Conditional source archive creation refused.');
            }
        } else {
            $this->require($driver === 'local', 'Unsupported private source archive driver.');
            $file = $store->path($path);
            if (! is_dir(dirname($file))) {
                $this->require(mkdir(dirname($file), 0700, true) || is_dir(dirname($file)), 'Source archive directory unavailable.');
            }
            $handle = @fopen($file, 'x+b');
            if ($handle !== false) {
                try {
                    $this->require(chmod($file, 0600) && fwrite($handle, $body) === strlen($body), 'Exclusive source archive creation failed.');
                } finally {
                    fclose($handle);
                }
            } else {
                $this->require(is_file($file), 'Exclusive source archive creation refused.');
            }
        }
        $this->require(hash_equals(hash('sha256', $body), hash('sha256', $this->readEvidence($disk, $path, strlen($body)))), 'Qualification archive read-back failed.');
    }

    private function periodValues(mixed $scores): array
    {
        $this->require(is_array($scores), 'Retained period observations unavailable.');
        $count = function (mixed $raw): int {
            if (is_int($raw)) {
                $this->require($raw >= 0, 'Retained period observation malformed.');

                return $raw;
            }
            $this->require(is_string($raw) && ctype_digit($raw), 'Retained period observation malformed.');
            $digits = ltrim($raw, '0');
            $maximum = (string) PHP_INT_MAX;
            $this->require(strlen($digits) < strlen($maximum)
                || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) <= 0),
                'Retained period observation malformed.');

            return (int) $raw;
        };

        return array_map(function (mixed $value) use ($count): int {
            if (! is_array($value)) {
                return $count($value);
            }
            $hasValue = array_key_exists('value', $value);
            $hasDisplay = array_key_exists('displayValue', $value);
            $this->require($hasValue || $hasDisplay, 'Retained period observation malformed.');
            $observed = $count($hasValue ? $value['value'] : $value['displayValue']);
            if ($hasValue && $hasDisplay) {
                $this->require($observed === $count($value['displayValue']), 'Retained period observation carriers conflict.');
            }

            return $observed;
        }, $scores);
    }

    private function integer(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) && strlen($value) < 10 ? (int) $value : null);
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}
