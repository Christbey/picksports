<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\NFL\Team;
use App\Models\SportEloEntityHead;
use App\Models\SportEloWriterGate;
use App\Services\Sports\Elo\EloBaselineAdmission;
use App\Services\Sports\Elo\EloSportRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\StandaloneEloTestCase;
use Tests\Support\EloClockFixture;

uses(StandaloneEloTestCase::class);

function baselineFinalSourceRows(): array
{
    $rows = [];
    foreach (['nfl_teams', 'sport_elo_writer_gates', 'sport_elo_season_initializations', 'sport_elo_entity_heads',
        'sport_elo_applications', 'sport_elo_application_effects'] as $table) {
        $query = DB::table($table);
        $items = $query->limit(101)->get()->map(fn ($row) => (array) $row)->all();
        if (count($items) > 100) {
            throw new RuntimeException('Synthetic baseline state exceeds its reviewed bound.');
        }
        usort($items, fn ($a, $b) => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
        $rows[$table] = $items;
    }

    return $rows;
}

it('acknowledges a reviewed baseline only while its consumed Team source remains unchanged after head creation', function (bool $rewrite): void {
    EloClockFixture::prepare();
    Http::preventStrayRequests();
    config(['elo_integrity.enabled' => true]);
    $definition = app(EloSportRegistry::class)->resolve('nfl', 'team');
    SportEloWriterGate::whereKey('nfl')->update(['mode' => 'admitting', 'protocol_version' => 1,
        'calculation_version' => $definition['version'], 'configuration_hash' => $definition['configuration_hash'],
        'drain_reference' => 'synthetic-final-source-review', 'drain_verified_at' => now()->subMinute()]);
    $team = Team::factory()->create(['elo_rating' => 1500]);
    $service = app(EloBaselineAdmission::class);
    $plan = $service->inspect('nfl', 2026, 'team', [$team->id]);
    expect($plan['items'][0]['rating'])->toBe('1500.0000');
    $before = baselineFinalSourceRows();
    $dispatcher = Model::getEventDispatcher();
    Model::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    SportEloEntityHead::created(function (SportEloEntityHead $head) use ($team, $rewrite, &$hits): void {
        if ($head->sport !== 'nfl' || (int) $head->entity_id !== (int) $team->id) {
            return;
        }
        $hits++;
        if ($rewrite && DB::table('nfl_teams')->where('id', $team->id)->update(['elo_rating' => 1600]) !== 1) {
            throw new RuntimeException('Synthetic consumed-source rewrite did not execute.');
        }
    });
    $caught = null;
    $result = null;
    try {
        try {
            $result = $service->apply('nfl', 2026, 'team', [$team->id], $plan['fingerprint'], 'synthetic-reviewed-source-baseline');
        } catch (EloAdmissionRefused $error) {
            $caught = $error;
        }
    } finally {
        Model::setEventDispatcher($dispatcher);
    }
    $after = baselineFinalSourceRows();
    $connection = DB::connection();
    fwrite(STDERR, json_encode(['case' => $rewrite ? 'later-head-callback-rewrites-consumed-Team' : 'unchanged-source-positive',
        'hits' => $hits, 'result' => $result, 'exception' => $caught?->reason,
        'before' => $before, 'after' => $after, 'depth' => $connection->transactionLevel(),
        'physical' => $connection->getPdo()->inTransaction()], JSON_THROW_ON_ERROR).PHP_EOL);
    expect($hits)->toBe(1);
    if ($rewrite) {
        expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($result)->toBeNull()->and($after)->toBe($before);
    } else {
        expect($caught)->toBeNull()->and($result['receipt_ids'])->toHaveCount(1)
            ->and($result['legacy_projections_changed'])->toBeFalse()
            ->and((float) $team->fresh()->elo_rating)->toBe(1500.0)
            ->and((float) SportEloEntityHead::sole()->rating)->toBe(1500.0);
    }
    expect($connection->transactionLevel())->toBe(0)->and($connection->getPdo()->inTransaction())->toBeFalse();
})->with(['later-source-rewrite' => true, 'unchanged-source' => false]);
