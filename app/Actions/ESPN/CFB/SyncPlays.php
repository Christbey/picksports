<?php

namespace App\Actions\ESPN\CFB;

use App\Actions\ESPN\AbstractSyncPlays;
use App\DataTransferObjects\ESPN\FootballPlayData;
use App\Models\CFB\Game;
use App\Models\CFB\GameDataCheck;
use App\Models\CFB\Play;
use App\Models\CFB\SourceAssessmentRevision;
use App\Models\CFB\Team;
use App\Services\CFB\Data\CfbArchivedPlays;
use App\Services\CFB\Data\CfbGameDataValidator;
use App\Services\CFB\Data\CfbPlayObservation;
use App\Services\CFB\Data\CfbSourceAssessmentRecorder;
use App\Services\CFB\Data\CfbSourceRevision;
use App\Services\ESPN\CFB\EspnService;
use App\Services\Predictions\CanonicalPayloadHasher;

class SyncPlays extends AbstractSyncPlays
{
    protected const GAME_MODEL_CLASS = Game::class;

    protected const PLAY_MODEL_CLASS = Play::class;

    protected const TEAM_MODEL_CLASS = Team::class;

    protected const PLAY_DTO_CLASS = FootballPlayData::class;

    public function __construct(EspnService $espnService)
    {
        parent::__construct($espnService);
    }

    public function execute(string $eventId): int
    {
        $observation = $this->observe($eventId);

        return $observation === null ? 0 : $this->apply($observation);
    }

    /** Provider I/O and unaccepted source retention precede any business replacement. */
    public function observe(string $eventId): ?CfbPlayObservation
    {
        $game = Game::where('espn_event_id', $eventId)->first();
        if (! $game) {
            return null;
        }
        $identity = $this->capturePlayContext($game);
        $hasher = app(CanonicalPayloadHasher::class);
        $contextHash = $hasher->hash(app(CfbSourceAssessmentRecorder::class)->context($game));
        $response = $this->espnService->getPlays($eventId, $eventId);
        if (! is_array($response)) {
            return null;
        }
        $validation = app(CfbGameDataValidator::class)->plays($response, $game);
        $version = isset($validation['evidence']['score_snapshot_reconciliation'])
            ? CfbGameDataValidator::RECONCILED_PLAYS_VERSION.':'.substr(hash('sha256', json_encode($validation['evidence']['score_snapshot_reconciliation'], JSON_THROW_ON_ERROR)), 0, 20)
            : CfbGameDataValidator::VERSION;

        // Source storage and provider work stay outside the binding/game transaction.
        $check = app(CfbSourceRevision::class)->record($game, 'plays', $response, $validation, validatorVersion: $version);
        $projectionHash = $this->checkProjectionHash($check);

        return $game->getConnection()->transaction(function () use ($game, $identity, $contextHash, $response, $validation, $check, $projectionHash, $hasher): CfbPlayObservation {
            $locked = $this->lockPlayGame($game, $identity);
            $current = GameDataCheck::on($locked->getConnectionName())->whereKey($check->id)->lockForUpdate()->firstOrFail();
            $head = $this->observedHead($locked);
            $projected = array_intersect_key($head?->projection_snapshot ?? [], array_flip(['state', 'discrepancies', 'evidence']));
            $actual = $current->only(['state', 'discrepancies', 'evidence']);
            if ($head === null || (int) $head->game_data_check_id !== (int) $check->id
                || (int) $current->game_id !== (int) $locked->id || $current->component !== 'plays'
                || $current->source_hash !== $check->source_hash || $this->checkProjectionHash($current) !== $projectionHash
                || $hasher->hash($projected) !== $hasher->hash($actual)) {
                throw new \RuntimeException('Play observation is not the current matching observed source head.');
            }

            // This seals the matching current receipt, which identical provider reads can reuse.
            return new CfbPlayObservation($locked->getConnection(), $locked->getConnection()->getPdo(), (int) $locked->id,
                $identity, $contextHash, $response, $validation, (int) $current->id, $current->source_hash,
                $projectionHash, (int) $head->id, $head->receipt_hash, $hasher->hash($head->attributesToArray()),
                $validation['state'] === 'complete' && $current->state === 'complete'
                    && $head->context_hash === $contextHash
                    && $hasher->hash(app(CfbSourceAssessmentRecorder::class)->context($locked)) === $contextHash);
        }, 3);
    }

    /** Reuse exactly one capture, refusing a changed context or newer observed head. */
    public function apply(CfbPlayObservation $observation): int
    {
        return $this->persistObservation($observation, false);
    }

    public function applyArchived(CfbPlayObservation $observation): int
    {
        return $this->persistObservation($observation, true);
    }

    private function persistObservation(CfbPlayObservation $observation, bool $archive): int
    {
        if (! $observation->complete) {
            return 0;
        }
        $game = Game::on($observation->connection->getName())->findOrFail($observation->gameId);
        if ($game->getConnection() !== $observation->connection || $game->getConnection()->getPdo() !== $observation->pdo) {
            throw new \RuntimeException('Play observation connection changed; preserving stored plays.');
        }
        if ($archive) {
            app(CfbArchivedPlays::class)->verify($observation->gameId, $observation->sourceHash);
        }
        $response = $observation->payload;
        $identity = $observation->identity;
        // Parse the whole payload before any play replacement. Assessments/archive
        // evidence above are distinct from acceptance or business play mutations.
        $dtos = [];
        foreach ($response['items'] as $index => $raw) {
            $dtos[] = FootballPlayData::fromEspnResponse($raw, $index);
        }

        return $game->getConnection()->transaction(function () use ($game, $response, $identity, $dtos, $observation, $archive) {
            $locked = $this->lockPlayGame($game, $identity);
            $hasher = app(CanonicalPayloadHasher::class);
            $head = $this->observedHead($locked);
            $check = GameDataCheck::on($locked->getConnectionName())->whereKey($observation->checkId)->lockForUpdate()->first();
            if ($hasher->hash(app(CfbSourceAssessmentRecorder::class)->context($locked)) !== $observation->contextHash
                || $head === null || (int) $head->id !== $observation->observedReceiptId
                || $head->receipt_hash !== $observation->observedReceiptHash || $head->context_hash !== $observation->contextHash
                || $hasher->hash($head->attributesToArray()) !== $observation->observedReceiptContentHash
                || (int) $head->game_data_check_id !== $observation->checkId
                || $check === null || (int) $check->game_id !== $observation->gameId || $check->component !== 'plays'
                || $check->source_hash !== $observation->sourceHash
                || hash('sha256', json_encode($response, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)) !== $observation->sourceHash
                || $this->checkProjectionHash($check) !== $observation->checkProjectionHash) {
                throw new \RuntimeException('Play observation context or observed source head changed; preserving stored plays.');
            }
            try {
                $this->preparePlayTeams($locked, $dtos, $response['items'], $identity);
                $validation = app(CfbGameDataValidator::class)->plays($response, $locked);
                if ($validation['state'] !== 'complete' || $check->state !== 'complete') {
                    return 0;
                }
                if ($hasher->hash($validation) !== $hasher->hash($observation->validation)) {
                    throw new \RuntimeException('Play observation assessment changed; preserving stored plays.');
                }
                $rows = [];
                foreach ($dtos as $index => $dto) {
                    $attrs = $dto->toArray();
                    $attrs['possession_team_id'] = null;
                    $this->applyTeamRelations($attrs, $dto);
                    $rows[$dto->espnPlayId] = [...$attrs, 'source_revision' => $check->source_hash, 'source_state' => $response['items'][$index]];
                }
                $connection = $locked->getConnection()->getName();
                $stored = Play::on($connection)->where('game_id', $locked->id)->orderBy('id')->lockForUpdate()->get()->keyBy('espn_play_id');
                if ($archive && ($locked->status !== 'STATUS_FINAL' || array_diff_key($stored->all(), $rows))) {
                    throw new \RuntimeException('Archived admission must preserve every stored final-game play.');
                }
                $same = $stored->count() === count($rows);
                foreach ($rows as $id => $attrs) {
                    $prior = $stored->get($id);
                    if (! $prior) {
                        $same = false;
                        break;
                    }
                    $dirty = (clone $prior)->fill($attrs)->getDirty();
                    // MySQL JSON may reorder object keys; preserve scalar types and list order.
                    if (array_key_exists('source_state', $dirty)
                        && $this->canonicalPlaySourceState($prior->source_state) === $this->canonicalPlaySourceState($attrs['source_state'])) {
                        unset($dirty['source_state']);
                    }
                    if ($dirty !== []) {
                        $same = false;
                        break;
                    }
                }
                // The new processing assessment may clear the mutable accepted_at.
                // Preserve an equal play projection only with a real prior observed
                // acceptance for this raw source and this exact game context.
                $contextHash = app(CanonicalPayloadHasher::class)->hash(
                    app(CfbSourceAssessmentRecorder::class)->context($locked)
                );
                $priorAcceptance = SourceAssessmentRevision::on($connection)
                    ->join('cfb_game_data_checks as assessed', 'assessed.id', '=', 'cfb_source_assessment_revisions.game_data_check_id')
                    ->where('assessed.game_id', $locked->id)->where('assessed.component', 'plays')->where('assessed.source_hash', $check->source_hash)
                    ->where('cfb_source_assessment_revisions.context_hash', $contextHash)
                    ->whereIn('cfb_source_assessment_revisions.evidence_kind', ['observed_assessment', 'acceptance_transition'])
                    ->whereNotNull('cfb_source_assessment_revisions.projection_snapshot->accepted_at')
                    ->orderByDesc('cfb_source_assessment_revisions.id')->lockForUpdate()->first(['cfb_source_assessment_revisions.id']);
                if ($same && $priorAcceptance !== null) {
                    if (! $check->isCurrentAccepted()) {
                        $check->update(['accepted_at' => now()]);
                    }

                    return 0;
                }
                $retainedIds = [];
                foreach ($rows as $attrs) {
                    $id = $attrs['espn_play_id'];
                    $query = Play::on($connection)->where('game_id', $locked->id)->where('espn_play_id', $id);
                    $column = $query->getConnection()->getQueryGrammar()->wrap('espn_play_id');
                    match ($query->getConnection()->getDriverName()) {
                        'mysql' => $query->whereRaw('BINARY '.$column.' = ?', [$id]),
                        'sqlite' => $query->whereRaw($column.' COLLATE BINARY = ?', [$id]),
                        default => throw new \RuntimeException('Exact play identity comparison is unsupported.'),
                    };
                    $row = $query->lockForUpdate()->first() ?? (new Play)->setConnection($connection)->forceFill(['game_id' => $locked->id]);
                    if ($archive) {
                        $attrs['source_state'] = CfbArchivedPlays::POINTER;
                    }
                    $row->fill([...$attrs, 'true_epa' => null, 'expected_points_before' => null, 'expected_points_after' => null, 'epa_calculated_at' => null])->save();
                    $retainedIds[] = $row->getKey();
                }
                Play::on($connection)->where('game_id', $locked->id)->whereNotIn('id', $retainedIds)->delete();
                $check->update(['accepted_at' => now()]);

                return count($rows);
            } finally {
                $this->clearPlayTeams();
            }
        }, 3);
    }

    private function observedHead(Game $game): ?SourceAssessmentRevision
    {
        return SourceAssessmentRevision::on($game->getConnectionName())
            ->select('cfb_source_assessment_revisions.*')
            ->join('cfb_game_data_checks as assessed', 'assessed.id', '=', 'cfb_source_assessment_revisions.game_data_check_id')
            ->where('assessed.game_id', $game->id)->where('assessed.component', 'plays')
            ->where('cfb_source_assessment_revisions.evidence_kind', 'observed_assessment')
            ->orderByDesc('cfb_source_assessment_revisions.id')->lockForUpdate()->first();
    }

    private function checkProjectionHash(GameDataCheck $check): string
    {
        return app(CanonicalPayloadHasher::class)->hash([
            'state' => $check->state, 'discrepancies' => $check->discrepancies, 'evidence' => $check->evidence,
            'accepted_at' => $check->getRawOriginal('accepted_at'), 'validator_version' => $check->validator_version,
            'source_path' => $check->source_path,
        ]);
    }

    private function canonicalPlaySourceState(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map($this->canonicalPlaySourceState(...), $value);
    }
}
