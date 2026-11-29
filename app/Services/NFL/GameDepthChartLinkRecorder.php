<?php

namespace App\Services\NFL;

use App\Models\NFL\DepthChartSnapshot;
use App\Models\NFL\Game;
use App\Models\NFL\GameDepthChartLink;
use App\Models\PredictionFeatureSnapshot;
use App\Services\Predictions\PredictionPersistenceChecks;
use App\Support\NFL\NflGameStart;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use RuntimeException;

class GameDepthChartLinkRecorder
{
    public function record(Game $game, PredictionFeatureSnapshot $revision, ?PredictionPersistenceChecks $checks = null): void
    {
        if ($revision->sport !== 'nfl' || (int) $revision->game_id !== (int) $game->id
            || $revision->generated_at === null) {
            return;
        }

        $connection = $game->getConnection();
        $checks ??= new PredictionPersistenceChecks($connection);
        foreach ([$revision, new DepthChartSnapshot, new GameDepthChartLink] as $model) {
            $checks->assertOwner($model->getConnection());
        }
        $checks->assertOwner($connection);

        // Current stored observation owns kickoff availability; a cached event cannot supply a missing clock.
        $kickoff = NflGameStart::for($game);
        if ($kickoff === null) {
            return;
        }
        $canonicalStart = $game->sportEvent?->starts_at;
        if ($canonicalStart !== null && ! $canonicalStart->equalTo($kickoff)) {
            return;
        }

        $bySide = [];
        foreach ($this->links($revision->model_metadata ?? []) as $evidence) {
            $side = $evidence['side'] ?? null;
            if (in_array($side, ['home', 'away'], true)) {
                $bySide[$side][] = $evidence;
            }
        }

        $plans = [];
        foreach ($bySide as $side => $candidates) {
            $evidence = $candidates[0];
            // Repeated identical evidence is harmless; conflicting selections are not.
            if (array_filter($candidates, fn (array $candidate): bool => $candidate != $evidence)) {
                continue;
            }
            if (! in_array($side, ['home', 'away'], true)
                || (int) ($evidence['game_id'] ?? 0) !== (int) $game->id
                || (int) ($evidence['team_id'] ?? 0) !== (int) $game->{$side.'_team_id'}
                || ! is_string($evidence['as_of'] ?? null)
                || trim($evidence['as_of']) === '') {
                continue;
            }
            try {
                $asOf = CarbonImmutable::parse($evidence['as_of']);
            } catch (InvalidFormatException) {
                continue;
            }
            $snapshot = DepthChartSnapshot::find($evidence['snapshot_id'] ?? null);
            if (! $snapshot || (int) $snapshot->team_id !== (int) $evidence['team_id']
                || (int) $snapshot->season !== (int) $game->season
                || $snapshot->snapshot_uuid !== ($evidence['snapshot_uuid'] ?? null)
                || ! $snapshot->observed_at || $snapshot->observed_at->gte($kickoff)
                || $snapshot->observed_at->gt($asOf) || $asOf->gt($kickoff)
                || $asOf->gt($revision->generated_at)
                || $snapshot->source_updated_at?->gt($asOf)) {
                continue;
            }

            // A depth chart is projection evidence, never proof of who actually started.
            $plans[] = ['identity' => [
                'prediction_feature_snapshot_id' => $revision->id,
                'side' => $side,
            ], 'attributes' => [
                'game_id' => $game->id,
                'team_id' => $snapshot->team_id,
                'snapshot_id' => $snapshot->id,
                'observed_at' => $snapshot->observed_at,
                'as_of' => $asOf,
                'selected_at' => now(),
                'source' => $snapshot->provider,
                'identity_status' => 'projected_not_confirmed_starter',
                'selection_mode' => now()->gte($kickoff) ? 'historical_reconstruction' : 'observed_pregame',
                'evidence' => $evidence,
            ]];
        }
        if ($plans === []) {
            return;
        }
        $checks->transaction(function (int $depth) use ($checks, $plans): void {
            $prototype = new GameDepthChartLink;
            // Freeze both sides and legitimate retained selection clocks before the first creating callback.
            foreach ($plans as &$plan) {
                $existing = $prototype->newQuery()->useWritePdo()->where($plan['identity'])->lockForUpdate()
                    ->select($checks->existingSelection($prototype))->first();
                $attributes = [...$plan['identity'], ...$plan['attributes']];
                if ($existing !== null) {
                    $checks->assertHydrated($existing);
                    $mode = $existing->getRawOriginal('selection_mode');
                    if (! in_array($mode, ['observed_pregame', 'historical_reconstruction'], true)) {
                        throw new RuntimeException('Depth chart link retained selection mode is invalid.');
                    }
                    $attributes['selected_at'] = $existing->getRawOriginal('selected_at');
                    $attributes['selection_mode'] = $mode;
                }
                $plan['existing'] = $existing;
                $plan['frame'] = $checks->plan($prototype, $attributes);
            }
            unset($plan);
            foreach ($plans as $plan) {
                $row = $plan['existing'] ?? $prototype->newQuery()->useWritePdo()
                    ->select($checks->existingSelection($prototype))->firstOrCreate($plan['identity'], $plan['attributes']);
                if (! $row->exists || $row->getKey() === null) {
                    throw new RuntimeException('Depth chart link persistence was cancelled.');
                }
                if ($plan['existing'] === null) {
                    $checks->assertHydrated($row);
                }
                $checks->watch($plan['frame'], $row, $depth);
            }
            $checks->verify($depth);
        });
    }

    private function links(array $metadata): iterable
    {
        foreach ($metadata as $key => $value) {
            if (! is_array($value)) {
                continue;
            }
            if ($key === 'depth_chart_game_link') {
                yield $value;
            } else {
                yield from $this->links($value);
            }
        }
    }
}
