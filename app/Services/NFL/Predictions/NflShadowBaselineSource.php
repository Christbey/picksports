<?php

namespace App\Services\NFL\Predictions;

use App\Models\CalculationRelease;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\EventInputSnapshot;
use App\Models\NFL\Game;
use App\Models\PredictionMarket;
use App\Models\SportEvent;
use App\Services\Api\V2\CanonicalSportPredictionQuery;
use App\Services\NFL\NflEvidenceForecastSource;
use App\Services\NFL\NflTabularInputCapture;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\ModelRunRecorder;
use App\Services\Predictions\PredictionPersistenceChecks;
use App\Services\Predictions\SnapshotProvenanceResolver;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Support\Json\JsonAllocationBudget;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Current public baseline only. This source neither generates forecasts nor grants live observation credit. */
final class NflShadowBaselineSource
{
    public function capture(int $gameId, NflShadowCapacity $capacity): array
    {
        $capacity->assertExecutionAllowed();
        $checks = new PredictionPersistenceChecks(DB::connection());
        [$frame] = $this->read($gameId, $checks);
        $capacity->assertExecutionAllowed();

        return $frame;
    }

    /** Caller owns the final evidence transaction; no inference or object transport belongs in this scope. */
    public function lockAndWatch(array $captured, NflShadowCapacity $capacity, PredictionPersistenceChecks $checks, int $depth): array
    {
        $capacity->assertHeld(true);
        if (! is_int($captured['game_id'] ?? null) || ! is_string($captured['source_hash'] ?? null)) {
            throw new RuntimeException('Private NFL baseline requires its captured source identity.');
        }
        [$current, $rows] = $this->read($captured['game_id'], $checks, $captured);
        if (! hash_equals($captured['source_hash'], $current['source_hash'])) {
            throw new RuntimeException('Private NFL canonical baseline changed; retry the entire observation.');
        }
        $checks->mustCommitBefore(CarbonImmutable::parse($current['game_start_at_utc']));
        // Dedicated contexts keep source frames separate from the collector's new evidence frames.
        $context = $checks->context();
        foreach ($rows as $index => $row) {
            if ($index > 0 && $index % 8 === 0) {
                $context = $checks->context();
            }
            $context->watch($context->planExisting($row), $row, $depth);
        }
        $capacity->assertHeld(true);

        return $current;
    }

    private function read(int $gameId, PredictionPersistenceChecks $checks, ?array $locked = null): array
    {
        $connection = DB::connection();
        $checks->assertOwner($connection);
        $lock = $locked !== null;
        $release = $event = null;
        if ($lock) {
            // Same release-before-event authority order as canonical publication.
            $release = $this->row(new CalculationRelease, $locked['release_id'] ?? null, $checks, true);
            $event = $this->row(new SportEvent, $locked['event_id'] ?? null, $checks, true);
        }
        $game = $this->row(new Game, $gameId, $checks, $lock);
        $query = app(CanonicalSportPredictionQuery::class)->queryForSport('nfl', ['game_id' => $gameId])
            ->useWritePdo()->setEagerLoads([])->reorder()->limit(2);
        $ids = $query->pluck('predictions.id')->all();
        if (count($ids) !== 1) {
            throw new RuntimeException('Private NFL baseline requires exactly one current canonical publication.');
        }
        $membership = $connection->table('nfl_games')->useWritePdo()->where('sport_event_id', $game->sport_event_id)->orderBy('id')->limit(2);
        if ($lock) {
            $membership->lockForUpdate();
        }
        if (array_map('intval', $membership->pluck('id')->all()) !== [$gameId]) {
            throw new RuntimeException('Private NFL canonical event must own exactly one matching game.');
        }
        $prediction = $this->row(new CanonicalPrediction, $ids[0], $checks, $lock);
        $run = $this->row(new CalculationRun, $prediction->calculation_run_id, $checks, $lock);
        $release ??= $this->row(new CalculationRelease, $run->calculation_release_id, $checks);
        $event ??= $this->row(new SportEvent, $prediction->sport_event_id, $checks);
        $input = $this->row(new EventInputSnapshot, $run->event_input_snapshot_id, $checks, $lock);
        $marketQuery = PredictionMarket::query()->useWritePdo()->where('prediction_id', $prediction->id)
            ->orderBy('id')->limit(5)->select($checks->existingSelection(new PredictionMarket));
        if ($lock) {
            $marketQuery->lockForUpdate();
        }
        $markets = $marketQuery->get();
        foreach ($markets as $market) {
            $checks->assertHydrated($market);
        }
        if ($markets->count() !== 4) {
            throw new RuntimeException('Private NFL baseline requires the four reviewed canonical market outputs.');
        }
        $inputs = $input->inlineInputs();
        $context = data_get($inputs, 'recommendation_context');
        $start = app(SnapshotProvenanceResolver::class)->gameStartAt($game);
        $now = CarbonImmutable::now();
        if ($game->status !== 'STATUS_SCHEDULED' || ! in_array((string) $game->season_type, ['2', 'regular'], true)
            || $start === null || ! $now->lt($start) || $event->starts_at === null || ! $start->eq($event->starts_at)
            || (int) $game->sport_event_id !== (int) $event->id || $event->sport !== 'nfl' || $event->status !== 'STATUS_SCHEDULED'
            || $game->home_team_id === $game->away_team_id || ! $game->home_team_id || ! $game->away_team_id
            || (int) $prediction->sport_event_id !== (int) $event->id || (int) $run->sport_event_id !== (int) $event->id
            || (int) $input->sport_event_id !== (int) $event->id || (int) $run->calculation_release_id !== (int) $release->id
            || $release->sport !== 'nfl' || $release->phase !== 'pregame' || ! in_array($release->status, ['approved', 'retired'], true)
            || $release->invalidated_at !== null || $release->invalidated_at_utc !== null
            || $input->cutoff_at === null || ! $input->cutoff_at->eq($start)
            || $input->schema_version !== NflCalculationReleaseDefinition::INPUT_SCHEMA_VERSION
            || $input->schema_version !== $release->input_schema_version
            || $prediction->publication_state !== 'published' || $prediction->withdrawn_at !== null || $prediction->superseded_at !== null
            || $prediction->published_at === null || $prediction->published_at->gt($now) || $prediction->generated_at?->gt($now)
            || ! is_array($inputs) || ! is_array($context)
            || (int) data_get($inputs, 'event.game_id') !== $gameId
            || (int) data_get($inputs, 'home.team_id') !== (int) $game->home_team_id
            || (int) data_get($inputs, 'away.team_id') !== (int) $game->away_team_id
            || ($context['version'] ?? null) !== NflRecommendationInputBuilder::VERSION
            || ($context['evidence_source_version'] ?? null) !== NflEvidenceForecastSource::VERSION
            || ($context['runtime_configuration_hash'] ?? null) !== app(ModelRunRecorder::class)->configHash('nfl')
            || ! is_string(data_get($inputs, 'event.starts_at'))
            || ! CarbonImmutable::parse(data_get($inputs, 'event.starts_at'))->eq($start)) {
            throw new RuntimeException('Private NFL canonical baseline source, current context or clock refused.');
        }
        $hasher = app(CanonicalPayloadHasher::class);
        $provenance = null;
        $admission = data_get($input->metadata, 'elo_input_admission');
        if ($admission !== null) {
            if (! is_array($admission) || ! EloSqlClockPolicy::matchesPortablePolicy(data_get($input->metadata, 'elo_sql_clock_policy'))) {
                throw new RuntimeException('Private NFL canonical baseline managed input provenance refused.');
            }
            unset($admission['admitted_at_utc']);
            $provenance = ['version' => 'managed-snapshot-provenance-v1', 'elo_input_admission' => $admission,
                'sql_clock_policy' => EloSqlClockPolicy::policy()];
        }
        // Only an explicit existing UTC6 contract can restore precision. Never
        // reconstruct missing fractional facts from legacy SQL wall clocks.
        $frozen = isset($inputs['nfl_snapshot_clock']) ? app(NflFrozenInputSnapshot::class)->restore($input) : null;
        $inputHash = $hasher->hash(['schema_version' => $input->schema_version, 'phase' => $input->phase,
            'inputs' => $inputs, 'source_timestamps' => $input->source_timestamps,
            'cutoff_at' => $frozen?->cutoffAt ?? $input->cutoff_at,
            'latest_source_available_at' => $frozen?->latestSourceAvailableAt ?? $input->latest_source_available_at,
            ...($provenance === null ? [] : ['managed_input_provenance' => $provenance])]);
        if (! hash_equals((string) $input->content_hash, $inputHash)) {
            throw new RuntimeException('Private NFL canonical baseline input integrity refused.');
        }
        $outputRows = $markets->sortBy(fn ($m): string => $m->market_type.':'.$m->selection)->map(fn ($m): array => [
            'market_type' => $m->market_type, 'selection' => $m->selection,
            'projected_line' => $m->projected_line === null ? null : (float) $m->projected_line,
            'probability' => $m->probability === null ? null : (float) $m->probability,
            'confidence_score' => $m->confidence_score === null ? null : (float) $m->confidence_score,
        ])->values()->all();
        $outputHash = $hasher->hash(['markets' => $outputRows, 'metadata' => (array) $prediction->output_metadata]);
        if (! hash_equals((string) $prediction->output_hash, $outputHash) || ! hash_equals((string) $run->output_hash, $outputHash)) {
            throw new RuntimeException('Private NFL canonical baseline output integrity refused.');
        }
        $byKey = $markets->keyBy(fn ($m): string => $m->market_type.':'.$m->selection);
        $home = $byKey->get('moneyline:home')?->probability;
        $away = $byKey->get('moneyline:away')?->probability;
        $spread = $byKey->get('spread:home')?->projected_line;
        $total = $byKey->get('total:combined')?->projected_line;
        if (! is_numeric($home) || ! is_numeric($away) || $home < 0 || $home > 1 || $away < 0 || $away > 1
            || abs((float) $home + (float) $away - 1) > 0.000002 || ! is_numeric($spread) || ! is_numeric($total)
            || ! is_finite((float) $spread) || ! is_finite((float) $total) || (float) $total < abs((float) $spread)) {
            throw new RuntimeException('Private NFL canonical baseline market projections refused.');
        }
        $rows = [$release, $event, $game, $prediction, $run, $input, ...$markets];
        $source = array_map(fn (Model $row): array => ['table' => $row->getTable(), 'attributes' => $row->getRawOriginal()], $rows);
        $frame = ['game_context' => NflTabularInputCapture::gameContext($game), 'game_id' => $gameId, 'event_id' => (int) $event->id, 'prediction_id' => (int) $prediction->id,
            'release_id' => (int) $release->id, 'input_id' => (int) $input->id, 'run_id' => (string) $run->id,
            'source_hash' => $hasher->hash($source), 'game_start_at_utc' => $start->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'baseline_outputs' => ['win_probability' => (float) $home, 'predicted_spread' => -(float) $spread, 'predicted_total' => (float) $total],
            'input_content_hash' => $input->content_hash, 'market_context' => (array) data_get($inputs, 'pregame_market', [])];
        $checks->assertOwner($connection);

        return [$frame, $rows];
    }

    private function row(Model $prototype, mixed $id, PredictionPersistenceChecks $checks, bool $lock = false): Model
    {
        $checks->assertOwner($prototype->getConnection());
        $query = $prototype->newQuery()->useWritePdo()->whereKey($id)->select($checks->existingSelection($prototype));
        // Bound immutable source bodies in SQL before Eloquent allocates/decodes them.
        $length = $prototype->getConnection()->getDriverName() === 'mysql' ? 'OCTET_LENGTH' : 'length';
        foreach ($prototype instanceof EventInputSnapshot ? ['inputs', 'metadata', 'source_timestamps'] : ($prototype instanceof CanonicalPrediction ? ['output_metadata'] : []) as $field) {
            $query->where(fn ($q) => $q->whereNull($field)->orWhereRaw("$length($field) <= ?", [2097152]));
        }
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null) {
            throw new RuntimeException('Private NFL canonical source is missing or exceeds its byte budget.');
        }
        $checks->assertHydrated($row);
        foreach (['inputs', 'metadata', 'source_timestamps', 'output_metadata'] as $field) {
            $raw = $row->getRawOriginal($field);
            if (is_string($raw)) {
                JsonAllocationBudget::inspect($raw, 2097152, 50000, 24);
            }
        }

        return $row;
    }
}
