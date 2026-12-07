<?php

namespace App\Services\CBB\Data;

use App\Models\CBB\Game;
use App\Models\CBB\Play;
use App\Models\ProviderImportManifest;
use App\Models\ProviderSourceFile;
use App\Services\Predictions\CanonicalPayloadHasher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;

/** Current published ledger proof, separate from tracking, possession and EPA authority. */
class CbbPublishedScorebook
{
    public const DATASET = 'cbb_published_scorebook_v1';

    public const HTML = 'cbb_official_scorebook_html';

    public function __construct(private readonly CanonicalPayloadHasher $hasher, private readonly CbbOfficialTeamTotals $totals, private readonly CbbPublishedScorebookParser $parser) {}

    public function configured(Game $game): bool
    {
        return (int) $game->id === 7959 && (string) $game->espn_event_id === '401928625' && is_array(config('cbb_scorebooks.401928625'));
    }

    public function hasRegistration(Game $game): bool
    {
        return $this->configured($game) && $this->registrations($game)->exists();
    }

    /** Preserve source ownership even when configuration or event context has drifted. */
    public function hasProtectedBatch(Game $game): bool
    {
        return (int) $game->id === 7959 && ($this->registrations($game)->exists()
            || Play::on($game->getConnectionName())->where('game_id', $game->id)->whereNull('espn_play_id')->exists());
    }

    public function assertEpaAvailable(Game $game): void
    {
        $this->require(! $this->hasProtectedBatch($game), 'Published scorebook has no admitted possession or EPA capability; preserving unknown EPA fields.');
    }

    public function inspect(Game $game, string $html, string $pdf): array
    {
        $this->require($this->configured($game), 'No reviewed scorebook for this game.');
        $spec = $this->spec();
        $totalSpec = config('cbb_official_sources.team_totals.401928625');
        $this->require(strlen($pdf) === $totalSpec['primary']['bytes'] && str_starts_with($pdf, '%PDF-') && hash_equals($totalSpec['primary']['sha256'], hash('sha256', $pdf)), 'Exact reviewed primary PDF required.');
        $parsed = $this->parser->parse($html, $spec, $totalSpec);
        $core = $this->core($game);
        if ($this->hasRegistration($game)) {
            $proof = $this->qualified($game);

            return ['outcome' => 'already_applied', 'fingerprint' => $proof['qualification_sha256'], 'proof' => $proof];
        }
        $this->require($this->plays($game)->isEmpty(), 'Initial scorebook admission requires an empty play set.');
        $document = ['schema' => self::DATASET, 'scope' => 'published_scorebook_only', 'specification' => $spec, 'target' => $this->target($game),
            'execution_code_version' => config('app.code_version'), 'context' => $this->context($game), 'game_preimage_sha256' => $this->hasher->hash($game->getRawOriginal()),
            'unchanged_components' => $this->components($game), 'core_qualification_sha256' => $core['qualification_sha256'],
            'primary' => $totalSpec['primary'], 'registration_preimage_sha256' => $this->registrationHash($game), 'parsed' => $parsed,
            'authority_limit' => 'Current published rows only; no ESPN identity, tracking, possession, EPA, player, period or approval authority.'];

        return ['outcome' => 'inspect_only', 'fingerprint' => $this->hasher->hash($document), 'document' => $document, 'rows_written' => 0];
    }

    public function apply(Game $game, string $html, string $pdf, string $fingerprint, string $reference): array
    {
        $prepared = $this->inspect($game, $html, $pdf);
        $this->require(hash_equals($prepared['fingerprint'], $fingerprint) && $reference === $this->spec()['review_reference'], 'Exact reviewed scorebook plan/reference required.');
        if ($prepared['outcome'] === 'already_applied') {
            return [...$prepared['proof'], 'outcome' => 'qualified_retained', 'rows_written' => 0];
        }
        $document = $prepared['document'];
        $encoded = $this->hasher->encode($document);
        $disk = $this->totals->disk();
        $this->totals->putEvidence($disk, $this->path(self::HTML, $document['specification']['sha256'], 'html'), $html);
        $this->totals->putEvidence($disk, $this->path(self::DATASET, $fingerprint), $encoded);
        $connection = $game->getConnection();

        return $connection->transaction(function () use ($game, $connection, $html, $pdf, $document, $fingerprint, $encoded): array {
            $locked = Game::on($connection->getName())->whereKey($game->id)->lockForUpdate()->firstOrFail();
            $fresh = $this->inspect($locked, $html, $pdf);
            $this->require($fresh['outcome'] === 'inspect_only' && hash_equals($fingerprint, $fresh['fingerprint']), 'Scorebook whole preimage changed.');
            $mapping = [];
            foreach ($document['parsed']['rows'] as $source) {
                $row = (new Play)->setConnection($connection->getName());
                $row->forceFill(['game_id' => $locked->id, ...$source['attributes']])->save();
                $row->refresh();
                $mapping[] = ['row_id' => $row->id, 'source_key' => $source['source_key'], 'period_ordinal' => $source['period_ordinal'], 'cell_sha256' => $source['cell_sha256'], 'row_sha256' => $this->hasher->hash($row->getRawOriginal())];
            }
            $this->require($this->hasher->hash($locked->fresh()->getRawOriginal()) === $document['game_preimage_sha256'] && $this->components($locked) === $document['unchanged_components'], 'Scorebook import changed an unowned component.');
            $htmlFile = $this->totals->registerSource($connection->getName(), self::HTML, $document['specification']['sha256'], $this->path(self::HTML, $document['specification']['sha256'], 'html'), strlen($html), 'text/html', 'school_official', 'published_scorebook_only');
            $file = $this->totals->registerSource($connection->getName(), self::DATASET, $fingerprint, $this->path(self::DATASET, $fingerprint), strlen($encoded), 'application/json', 'school_official', 'published_scorebook_only');
            $options = ['schema' => self::DATASET, 'qualification_sha256' => $fingerprint, 'html_source_file_id' => $htmlFile->id, 'html_sha256' => $htmlFile->sha256,
                'context_sha256' => $this->hasher->hash($document['context']), 'core_qualification_sha256' => $document['core_qualification_sha256'], 'mapping' => $mapping];
            $manifest = ProviderImportManifest::on($connection->getName())->firstOrCreate(['provider_source_file_id' => $file->id, 'provider' => 'school_official', 'dataset' => self::DATASET],
                ['status' => 'completed', 'options' => $options, 'rows_read' => count($mapping), 'rows_imported' => count($mapping), 'rows_skipped' => 0, 'started_at' => now(), 'completed_at' => now()]);
            $this->require($this->hasher->hash($manifest->options) === $this->hasher->hash($options), 'Scorebook application linkage differs.');
            $proof = $this->qualified($locked->fresh());
            $this->require($this->hasher->hash($locked->fresh()->getRawOriginal()) === $document['game_preimage_sha256'] && $this->components($locked) === $document['unchanged_components'], 'Scorebook callback changed an unowned component.');

            $this->assertApplied($locked, $document, [$htmlFile, $file], $file, $options, $mapping);

            return [...$proof, 'outcome' => 'applied', 'rows_written' => count($mapping)];
        });
    }

    public function qualified(Game $game): array
    {
        $files = $this->registrations($game)->limit(2)->get();
        $this->require($this->configured($game) && $files->count() === 1, 'Exactly one acknowledged scorebook qualification required.');
        $file = $files->first();
        $body = $this->readSource($file, self::DATASET, 'application/json');
        $document = json_decode($body, true, 128, JSON_THROW_ON_ERROR);
        $core = $this->core($game);
        $this->require(($document['schema'] ?? null) === self::DATASET && $this->hasher->hash($document) === $file->sha256
            && $this->hasher->hash($document['specification']) === $this->hasher->hash($this->spec()) && $this->hasher->hash($document['target']) === $this->hasher->hash($this->target($game))
            && $this->hasher->hash($document['context']) === $this->hasher->hash($this->context($game)) && $document['core_qualification_sha256'] === $core['qualification_sha256'], 'Scorebook target/source/context/core proof changed.');
        $htmlFiles = ProviderSourceFile::on($game->getConnectionName())->where('provider', 'school_official')->where('dataset', self::HTML)->where('sha256', $this->spec()['sha256'])->when($game->getConnection()->transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->limit(2)->get();
        $this->require($htmlFiles->count() === 1, 'Exact school HTML registration required.');
        $htmlFile = $htmlFiles->first();
        $parsed = $this->parser->parse($this->readSource($htmlFile, self::HTML, 'text/html'), $this->spec(), config('cbb_official_sources.team_totals.401928625'));
        $this->require($this->hasher->hash($parsed) === $this->hasher->hash($document['parsed']), 'Published row projection changed.');
        $manifests = ProviderImportManifest::on($game->getConnectionName())->where('provider_source_file_id', $file->id)->where('provider', 'school_official')->where('dataset', self::DATASET)->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->limit(2)->get();
        $this->require($manifests->count() === 1, 'Exactly one scorebook application linkage required.');
        $options = $manifests->first()->options;
        $mapping = $options['mapping'] ?? null;
        $this->require(is_array($mapping) && array_is_list($mapping) && count($mapping) === count($parsed['rows']), 'Complete source-row mapping required.');
        $expectedOptions = ['schema' => self::DATASET, 'qualification_sha256' => $file->sha256, 'html_source_file_id' => $htmlFile->id, 'html_sha256' => $htmlFile->sha256,
            'context_sha256' => $this->hasher->hash($document['context']), 'core_qualification_sha256' => $document['core_qualification_sha256'], 'mapping' => $mapping];
        $this->require($this->hasher->hash($options) === $this->hasher->hash($expectedOptions), 'Scorebook linkage was altered.');
        $stored = $this->plays($game);
        $this->require($stored->count() === count($parsed['rows']) && $stored->pluck('id')->all() === array_column($mapping, 'row_id'), 'Complete mapped play set differs.');
        foreach ($stored as $index => $row) {
            $source = $parsed['rows'][$index];
            $map = $mapping[$index];
            $this->require(is_array($map) && count($map) === 5 && array_diff(['row_id', 'source_key', 'period_ordinal', 'cell_sha256', 'row_sha256'], array_keys($map)) === [], 'Exact source-row mapping field set required.');
            $this->require($map['source_key'] === $source['source_key'] && $map['period_ordinal'] === $source['period_ordinal'] && $map['cell_sha256'] === $source['cell_sha256']
                && $map['row_sha256'] === $this->hasher->hash($row->getRawOriginal()) && $this->hasher->hash($row->only(array_keys($source['attributes']))) === $this->hasher->hash($source['attributes']), 'Source-row projection or provenance was altered.');
        }

        return ['outcome' => 'qualified_retained', 'provider' => 'school_official', 'qualification_sha256' => $file->sha256, 'rows_written' => 0, 'published_rows' => count($mapping), 'capabilities' => $parsed['capabilities'], 'period_conflict' => $core['period_conflict']];
    }

    /** Raw SQL postconditions avoid model-retrieval callbacks after proof construction. */
    private function assertApplied(Game $game, array $document, array $sources, ProviderSourceFile $qualification, array $options, array $mapping): void
    {
        $connection = $game->getConnection();
        $rawGame = (array) $connection->table($game->getTable())->where('id', $game->id)->first();
        $this->require($this->hasher->hash($rawGame) === $document['game_preimage_sha256'] && $this->components($game) === $document['unchanged_components'], 'Scorebook SQL side-effect postcondition drift.');
        $rows = $connection->table('cbb_plays')->where('game_id', $game->id)->orderBy('id')->limit(1001)->get();
        $this->require($rows->count() === count($mapping), 'Scorebook SQL cohort postcondition drift.');
        foreach ($rows as $index => $row) {
            $this->require($row->id === $mapping[$index]['row_id'] && $this->hasher->hash((array) $row) === $mapping[$index]['row_sha256'], 'Scorebook SQL row postcondition drift.');
        }
        foreach ($sources as $source) {
            $actual = (array) $connection->table('provider_source_files')->where('id', $source->id)->first();
            foreach (['provider', 'dataset', 'sha256', 'disk', 'object_key', 'content_type'] as $field) {
                $this->require(($actual[$field] ?? null) === $source->{$field}, 'Scorebook SQL source postcondition drift.');
            }
            $this->require((int) ($actual['size_bytes'] ?? -1) === $source->size_bytes && $this->hasher->hash(json_decode($actual['metadata'], true, 128, JSON_THROW_ON_ERROR)) === $this->hasher->hash($source->metadata), 'Scorebook SQL metadata postcondition drift.');
        }
        $links = $connection->table('provider_import_manifests')->where('provider_source_file_id', $qualification->id)->where('provider', 'school_official')->where('dataset', self::DATASET)->limit(2)->get();
        $this->require($links->count() === 1 && $this->hasher->hash(json_decode($links->first()->options, true, 128, JSON_THROW_ON_ERROR)) === $this->hasher->hash($options), 'Scorebook SQL linkage postcondition drift.');
    }

    private function core(Game $game): array
    {
        $proof = $this->totals->qualified($game);
        $this->require($proof !== null && ($proof['generation'] ?? null) === 2 && ($proof['period_conflict']['resolved'] ?? false) === true, 'Independently current core and admitted period proof required.');

        return $proof;
    }

    private function registrations(Game $game): Builder
    {
        return ProviderSourceFile::on($game->getConnectionName())->where('provider', 'school_official')->where('dataset', self::DATASET)
            ->where(fn ($q) => $q->where('metadata->game_id', 7959)->orWhere('object_key', 'like', 'cbb/sources/7959/published-scorebook/%'))
            ->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate());
    }

    private function registrationHash(Game $game): string
    {
        return $this->hasher->hash($this->registrations($game)->orderBy('id')->get()->toArray());
    }

    private function plays(Game $game): Collection
    {
        $rows = Play::on($game->getConnectionName())->where('game_id', $game->id)->orderBy('id')->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->limit(1001)->get();
        $this->require($rows->count() <= 1000, 'Published play bound exceeded.');

        return $rows;
    }

    private function components(Game $game): array
    {
        $out = [];
        foreach (['cbb_team_stats' => 2, 'cbb_player_stats' => 500, 'cbb_predictions' => 100] as $table => $limit) {
            $rows = $game->getConnection()->table($table)->where('game_id', $game->id)->orderBy('id')->when($game->getConnection()->transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->limit($limit + 1)->get();
            $this->require($rows->count() <= $limit, 'Scorebook unchanged-component bound exceeded.');
            $out[$table] = $this->hasher->hash($rows->map(fn ($r) => (array) $r)->all());
        }

        return $out;
    }

    private function context(Game $game): array
    {
        return [...$game->only(['id', 'espn_event_id', 'season', 'status', 'period', 'game_time', 'home_team_id', 'away_team_id', 'home_score', 'away_score', 'home_linescores', 'away_linescores', 'venue_name', 'venue_city', 'venue_state', 'neutral_site']),
            'game_date' => $game->getRawOriginal('game_date')];
    }

    private function target(Game $game): array
    {
        $connection = $game->getConnection();
        if ($connection->getDriverName() === 'sqlite') {
            $this->require(config('app.env') === 'testing' && $connection->getDatabaseName() === ':memory:', 'Synthetic in-memory SQLite only.');

            return ['driver' => 'sqlite', 'database' => ':memory:', 'owner' => spl_object_id($connection->getPdo()), 'environment' => 'testing'];
        }
        $this->require($connection->getDriverName() === 'mysql', 'Native MySQL source target required.');
        $physical = (array) $connection->selectOne('SELECT @@server_uuid AS uuid,DATABASE() AS db', [], false);

        return ['driver' => 'mysql', ...$physical, 'environment' => config('app.env')];
    }

    private function path(string $dataset, string $hash, string $extension = 'json'): string
    {
        $this->require(preg_match('/\A[a-f0-9]{64}\z/', $hash) === 1, 'Exact source content hash required.');

        return 'cbb/sources/7959/published-scorebook/'.$dataset.'/'.$hash.'.'.$extension;
    }

    private function readSource(ProviderSourceFile $file, string $dataset, string $type): string
    {
        $path = $this->path($dataset, $file->sha256, $type === 'text/html' ? 'html' : 'json');
        $this->totals->verifySource($file, $dataset, $file->sha256, $path, $file->size_bytes, $type);
        $body = $this->totals->readEvidence($this->totals->disk(), $path, $file->size_bytes);
        $this->require(hash_equals($file->sha256, hash('sha256', $body)), 'Scorebook evidence bytes altered.');

        return $body;
    }

    private function spec(): array
    {
        return config('cbb_scorebooks.401928625');
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}
