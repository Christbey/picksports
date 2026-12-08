<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Authenticated immutable reference and independently current TEAM-only evidence; never a writer. */
final class CfbTeamSourceEquivalence
{
    public const SCHEMA = 'cfb-team-source-equivalence-v2';

    public function __construct(private readonly CfbTeamStatObservation $observation, private readonly CanonicalPayloadHasher $hasher) {}

    public function qualify(Game $game, array $spec, ?CarbonInterface $asOf = null): array
    {
        $anchor = $spec['reviewed_reference'];
        $head = $this->head($game);
        $snapshot = $this->capture($game, [(int) $anchor['check_id'], (int) $head['game_data_check_id']]);
        $reference = $this->authenticate($game, $snapshot, (int) $anchor['check_id'], (int) $anchor['receipt_id'], $asOf);
        $current = $this->authenticate($game, $snapshot, (int) $head['game_data_check_id'], (int) $head['id'], $asOf);
        foreach (['file_id', 'sha256', 'bytes', 'context_sha256', 'projection_sha256', 'validator_version'] as $key) {
            $this->need($reference[$key] === $anchor[$key], 'Reviewed reference identity or facts differ.');
        }
        $this->need($reference['context'] === $current['context'] && $reference['projection'] === $current['projection'], 'Current team facts/context differ from reviewed reference.');
        $this->seal($game, $snapshot);
        $this->need($this->head($game) === $head, 'Current source head changed.');

        return ['schema' => self::SCHEMA, 'reviewed_reference' => $reference, 'current_observation' => $current,
            'projection' => $current['projection'], 'raw_head_receipt_id' => (int) $head['id'],
            'map_sha256' => $this->hasher->hash(CfbPlayerCreditTeamAdmission::MAP),
            'projector_sha256' => hash_file('sha256', __DIR__.'/CfbTeamStatProjection.php'),
            'authority' => 'team_facts_only_not_player_or_raw_acceptance'];
    }

    public function verifyRecorded(Game $game, array $recorded, ?CarbonInterface $asOf = null): void
    {
        $snapshot = $this->capture($game, [$recorded['check_id']]);
        $this->need($this->authenticate($game, $snapshot, $recorded['check_id'], $recorded['receipt_id'], $asOf) === $recorded, 'Immutable executed source differs.');
        $this->seal($game, $snapshot);
    }

    public function head(Game $game): array
    {
        $rows = $this->read($game, "SELECT r.id,r.game_data_check_id,c.validator_version FROM cfb_source_assessment_revisions r JOIN cfb_game_data_checks c ON c.id=r.game_data_check_id WHERE c.game_id=? AND c.component='boxscore' AND r.evidence_kind='observed_assessment' ORDER BY r.id DESC LIMIT 1", [$game->id]);
        $this->need(count($rows) === 1 && $rows[0]['validator_version'] === CfbGameDataValidator::VERSION, 'Supported global observed head required.');

        return $rows[0];
    }

    /** Raw metadata snapshot is taken BEFORE any source reads/callbacks and sealed after them. */
    public function capture(Game $game, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $this->need(count($ids) > 0 && count($ids) <= 4, 'Bounded team evidence required.');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $checks = $this->read($game, 'SELECT * FROM cfb_game_data_checks WHERE id IN ('.$marks.') ORDER BY id', $ids);
        $this->need(count($checks) === count($ids), 'Missing team evidence check.');
        $files = [];
        foreach ($checks as $check) {
            $this->need((int) $check['game_id'] === (int) $game->id && in_array($check['component'], ['boxscore', CfbFinalTeamRepair::COMPONENT], true), 'Team evidence owner differs.');
            $found = $this->read($game, 'SELECT * FROM provider_source_files WHERE provider=? AND dataset=? AND sha256=? LIMIT 2', ['espn', 'cfb_'.$check['component'], $check['source_hash']]);
            $this->need(count($found) === 1, 'Unique team source registration required.');
            $files[$found[0]['id']] = $found[0];
        }
        ksort($files);
        $fileMarks = implode(',', array_fill(0, count($files), '?'));
        $snapshot = ['checks' => $checks, 'files' => array_values($files),
            'receipts' => $this->read($game, 'SELECT * FROM cfb_source_assessment_revisions WHERE game_data_check_id IN ('.$marks.') ORDER BY game_data_check_id,revision LIMIT 401', $ids),
            'links' => $this->read($game, 'SELECT * FROM provider_import_manifests WHERE provider_source_file_id IN ('.$fileMarks.') ORDER BY id LIMIT 101', array_keys($files))];
        $this->need(count($snapshot['receipts']) <= 400 && count($snapshot['links']) <= 100 && strlen($this->hasher->encode($snapshot)) <= 10485760, 'Team evidence capacity exceeded.');

        return $snapshot;
    }

    public function seal(Game $game, array $snapshot): void
    {
        $ids = array_column($snapshot['checks'], 'id');
        $this->need($this->capture($game, $ids) === $snapshot, 'Team evidence metadata drift.');
        $total = 0;
        foreach ($snapshot['files'] as $file) {
            $this->need(($total += (int) $file['size_bytes']) <= 16777216, 'Team evidence body total exceeded.');
            $this->body($file);
        }
        $this->need($this->capture($game, $ids) === $snapshot, 'Post-body team evidence metadata drift.');
    }

    private function authenticate(Game $game, array $snapshot, int $checkId, int $receiptId, ?CarbonInterface $asOf): array
    {
        $check = collect($snapshot['checks'])->firstWhere('id', $checkId);
        $this->need($check !== null && $check['component'] === 'boxscore' && $check['validator_version'] === CfbGameDataValidator::VERSION, 'Supported team source check required.');
        $chain = array_values(array_filter($snapshot['receipts'], fn ($r) => (int) $r['game_data_check_id'] === $checkId));
        $this->need(count($chain) > 0 && count($chain) <= 100, 'Bounded immutable team source chain required.');
        $chosen = $latestObserved = $last = null;
        foreach ($chain as $index => $raw) {
            $receipt = $raw;
            foreach (['context_snapshot', 'projection_snapshot', 'manifest_snapshot'] as $key) {
                $receipt[$key] = $raw[$key] === null ? null : json_decode($raw[$key], true, 128, JSON_THROW_ON_ERROR);
            }
            $receipt['revision'] = (int) $receipt['revision'];
            $payload = array_diff_key($receipt, array_flip(['id', 'recorded_at', 'receipt_hash']));
            $this->need($receipt['revision'] === $index + 1 && $this->hasher->hash($payload) === $raw['receipt_hash']
                && in_array($receipt['evidence_kind'], ['imported_unknown_baseline', 'observed_assessment', 'acceptance_transition', 'projection_transition', 'projection_drift'], true), 'Immutable team receipt differs.');
            if ($receipt['context_snapshot'] !== null) {
                $this->need($this->hasher->hash($receipt['context_snapshot']) === $receipt['context_hash'], 'Team receipt context hash differs.');
            }
            if ($receipt['evidence_kind'] === 'observed_assessment') {
                $validation = array_intersect_key($receipt['projection_snapshot'], array_flip(['state', 'discrepancies', 'evidence']));
                $manifest = array_intersect_key($receipt['manifest_snapshot'] ?? [], array_flip(['id', 'provider_source_file_id', 'provider', 'dataset']));
                $this->need($receipt['assessment_hash'] === $this->hasher->hash(['validation' => $validation, 'context' => $receipt['context_snapshot'], 'origin' => $manifest]), 'Team assessment hash differs.');
                $latestObserved = $receipt;
            }
            if ((int) $receipt['id'] === $receiptId) {
                $chosen = $receipt;
            }
            $last = $receipt;
        }
        $this->need($chosen !== null && $chosen['evidence_kind'] === 'observed_assessment' && $latestObserved !== null, 'Exact observed receipt required; imported baseline is not authority.');
        $this->need(($chosen['projection_snapshot']['state'] ?? null) === 'complete' && ($latestObserved['projection_snapshot']['state'] ?? null) === 'complete', 'Complete observed team source required.');
        if ($asOf !== null) {
            $this->need(CarbonImmutable::parse($chosen['recorded_at'], config('app.timezone'))->lte($asOf), 'Team source postdates requested proof.');
        }
        foreach (['game_id', 'component', 'source_hash', 'source_path', 'validator_version'] as $field) {
            $this->need((string) $chosen['projection_snapshot'][$field] === (string) $check[$field]
                && (string) $latestObserved['projection_snapshot'][$field] === (string) $check[$field], 'Observed team source identity differs.');
        }
        $validation = $latestObserved['projection_snapshot'];
        $this->need($check['state'] === $validation['state'] && $this->hasher->hash(json_decode($check['discrepancies'], true)) === $this->hasher->hash($validation['discrepancies']), 'Latest mutable team projection differs.');
        $evidence = json_decode($check['evidence'], true);
        foreach ($validation['evidence'] as $key => $value) {
            $this->need(array_key_exists($key, $evidence) && $this->hasher->hash($evidence[$key]) === $this->hasher->hash($value), 'Mutable team assessment evidence differs.');
        }
        if ($check['accepted_at'] !== null) {
            $accepted = CarbonImmutable::parse($check['accepted_at'], config('app.timezone'))->utc()->format('Y-m-d\TH:i:s.u\Z');
            $this->need(in_array($last['evidence_kind'], ['observed_assessment', 'acceptance_transition'], true) && ($last['projection_snapshot']['accepted_at'] ?? null) === $accepted, 'Unreceipted raw acceptance differs.');
        }
        $manifest = $chosen['manifest_snapshot'];
        $file = collect($snapshot['files'])->firstWhere('id', $manifest['provider_source_file_id'] ?? null);
        $link = collect($snapshot['links'])->firstWhere('id', $manifest['id'] ?? null);
        $this->need($file !== null && $link !== null && (int) $link['provider_source_file_id'] === (int) $file['id'] && $link['provider'] === 'espn' && $link['dataset'] === 'cfb_boxscore'
            && $manifest['provider'] === 'espn' && $manifest['dataset'] === 'cfb_boxscore' && $file['provider'] === 'espn' && $file['dataset'] === 'cfb_boxscore'
            && $file['sha256'] === $check['source_hash'] && $file['object_key'] === $check['source_path'] && $file['content_type'] === 'application/json'
            && (int) data_get(json_decode($file['metadata'], true), 'game_id') === (int) $game->id, 'Reviewed source receipt/file/body owner differs.');
        $contextRows = $this->read($game, 'SELECT id,espn_event_id,season,home_team_id,away_team_id,status,home_score,away_score FROM cfb_games WHERE id=?', [$game->id]);
        $this->need(count($contextRows) === 1 && $this->hasher->hash($chosen['context_snapshot']) === $this->hasher->hash($contextRows[0]), 'Observed eight-field team context differs.');
        $providers = [];
        foreach (['home', 'away'] as $side) {
            $rows = $this->read($game, 'SELECT id,espn_id FROM cfb_teams WHERE id=?', [$contextRows[0][$side.'_team_id']]);
            $this->need(count($rows) === 1 && $rows[0]['espn_id'] !== null, 'Known team provider owner required.');
            $duplicates = $this->read($game, 'SELECT id FROM cfb_teams WHERE espn_id=? LIMIT 2', [$rows[0]['espn_id']]);
            $this->need(count($duplicates) === 1, 'Unique team provider identity required.');
            $providers[$side] = (string) $rows[0]['espn_id'];
        }
        $projection = $this->observation->projectPayload(json_decode($this->body($file), true, 128, JSON_THROW_ON_ERROR), $contextRows[0], $providers);

        return ['check_id' => $checkId, 'receipt_id' => $receiptId, 'file_id' => (int) $file['id'], 'sha256' => $file['sha256'], 'bytes' => (int) $file['size_bytes'],
            'receipt_sha256' => $chosen['receipt_hash'], 'validator_version' => $check['validator_version'], 'context' => $contextRows[0], 'context_sha256' => $chosen['context_hash'], 'projection' => $projection,
            'projection_sha256' => $this->hasher->hash($projection), 'provider_ids' => $providers,
            'origin_raw_accepted' => ($chosen['projection_snapshot']['accepted_at'] ?? null) !== null];
    }

    private function body(array $file): string
    {
        $this->need((int) $file['size_bytes'] > 0 && (int) $file['size_bytes'] <= 5242880, 'Bounded retained team source required.');
        $body = Storage::disk($file['disk'])->get($file['object_key']);
        $this->need(is_string($body) && strlen($body) === (int) $file['size_bytes'] && hash('sha256', $body) === $file['sha256'], 'Retained team body hash/size differs.');

        return $body;
    }

    private function read(Game $game, string $sql, array $args): array
    {
        $statement = $game->getConnection()->getPdo()->prepare($sql);
        $this->need($statement->execute($args), 'Team source query failed.');

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    }
}
