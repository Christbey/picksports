<?php

use App\Application\Predictions\Data\PredictionMarketOutput;
use App\Application\Predictions\Data\PredictionOutput;
use App\Models\CalculationRelease;
use App\Models\CalculationRun;
use App\Models\CanonicalPrediction;
use App\Models\EventInputSnapshot;
use App\Models\SportEvent;
use App\Services\Predictions\CanonicalPayloadHasher;

/** Coherent prekickoff canonical reader fixture shared by feature and native contracts. */
function cfbLiveQualifiedFixturePrediction(SportEvent $event): CanonicalPrediction
{
    $generated = now()->subHours(2);
    $available = $generated->copy()->subMinute();
    $release = CalculationRelease::factory()->approved()->create(['sport' => 'cfb', 'phase' => 'pregame',
        'effective_at' => $available, 'approved_at' => $available,
        'effective_at_utc' => $available->copy()->utc()->format('Y-m-d H:i:s.u'),
        'approved_at_utc' => $available->copy()->utc()->format('Y-m-d H:i:s.u')]);
    $input = EventInputSnapshot::factory()->create(['sport' => 'cfb', 'sport_event_id' => $event->id,
        'phase' => 'pregame', 'pregame_safety_status' => 'verified', 'captured_at' => $generated, 'cutoff_at' => $event->starts_at,
        'latest_source_available_at' => $available, 'source_timestamps' => ['ratings' => $available->toIso8601String()]]);
    $output = new PredictionOutput([
        new PredictionMarketOutput('spread', 'home', projectedLine: -20),
        new PredictionMarketOutput('total', 'combined', projectedLine: 60),
        new PredictionMarketOutput('moneyline', 'home', probability: .96),
    ], metadata: ['input_quality' => ['qualified' => true]]);
    $hash = app(CanonicalPayloadHasher::class)->hash($output->hashablePayload());
    $run = CalculationRun::factory()->create(['sport_event_id' => $event->id,
        'event_input_snapshot_id' => $input->id, 'calculation_release_id' => $release->id, 'status' => 'succeeded', 'output_hash' => $hash,
        'created_at' => $generated, 'updated_at' => $generated]);
    $prediction = CanonicalPrediction::factory()->create(['sport' => 'cfb', 'sport_event_id' => $event->id,
        'calculation_run_id' => $run->id, 'output_hash' => $hash, 'phase' => 'pregame', 'publication_state' => 'draft',
        'generated_at' => $generated, 'created_at' => $generated,
        'detail_source' => null, 'detail_sport' => null, 'detail_id' => null,
        'output_metadata' => $output->metadata, 'model_version' => '1.6.2']);
    foreach ($output->markets as $market) {
        $prediction->markets()->create($market->toArray());
    }
    $prediction->update(['publication_state' => 'published', 'published_at' => $generated]);

    return $prediction;
}
