<?php

use App\Actions\CFB\CalculateElo;
use App\Actions\CFB\CalculateTeamMetrics;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\FpiRating;
use App\Models\CFB\Game;
use App\Models\CFB\Play;
use App\Models\CFB\Player;
use App\Models\CFB\PlayerInjury;
use App\Models\CFB\PlayerStat;
use App\Models\CFB\Team;
use App\Models\CFB\TeamMetric;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Models\CFB\TeamStat;
use App\Models\CfbdTeamMapping;
use App\Services\CollegeFootballData\CollegeFootballDataService;
use App\Services\Predictions\CalculationReleaseManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;

require_once __DIR__.'/../../Fixtures/cfb_prospective_producer.php';
uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    config(['app.code_version' => str_repeat('a', 40), 'services.collegefootballdata.api_key' => 'synthetic-metric-provider-key']);
    Http::preventStrayRequests();
    Queue::fake();
});
afterEach(fn () => $this->travelBack());

function metricWriterFixture(): array
{
    [$game, , , , $release] = detailsReceiptFixture();
    $game->forceFill(['week' => 1, 'season_type' => 'regular', 'neutral_site' => false])->saveQuietly();
    foreach ([$game->homeTeam, $game->awayTeam] as $team) {
        $team->forceFill(['elo_rating' => 1500, 'cfbd_team_id' => $team->id === $game->home_team_id ? 1001 : 1002])->saveQuietly();
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026, 'subdivision' => 'FBS',
            'conference' => 'Synthetic', 'source' => 'synthetic_metric_writer']);
        TeamStat::create(['team_id' => $team->id, 'game_id' => $game->id,
            'team_type' => $team->id === $game->home_team_id ? 'home' : 'away',
            'total_yards' => 350, 'passing_yards' => 200, 'rushing_yards' => 150,
            'interceptions' => 0, 'fumbles_lost' => 0]);
    }
    expect(app(CalculateElo::class)->execute($game->fresh())['skipped'])->toBeFalse();

    return [$game->fresh(), Team::findOrFail($game->home_team_id), $release];
}

function metricWriterRows(): array
{
    return DB::table('cfb_team_metrics')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
}

function metricWriterProvider(?Closure $duringFetch = null): void
{
    $provider = Mockery::mock(CollegeFootballDataService::class);
    $provider->shouldReceive('getWepaTeamSeason')->with(2026)->once()->andReturnUsing(function () use ($duringFetch): array {
        expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();
        $duringFetch?->__invoke();

        return [];
    });
    $provider->shouldReceive('getAdvancedTeamSeasonStats')->with(2026, null, null, true)->once()->andReturnUsing(function (): array {
        expect(DB::connection()->transactionLevel())->toBe(0)->and(DB::connection()->getPdo()->inTransaction())->toBeFalse();

        return [];
    });
    app()->instance(CollegeFootballDataService::class, $provider);
}

it('refuses revoked metric authority before any external acquisition', function (): void {
    [, $team, $release] = metricWriterFixture();
    app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic metric authority revoked before acquisition.');
    $provider = Mockery::mock(CollegeFootballDataService::class);
    $provider->shouldNotReceive('getWepaTeamSeason')->shouldNotReceive('getAdvancedTeamSeasonStats');
    app()->instance(CollegeFootballDataService::class, $provider);
    $before = metricWriterRows();
    expect(fn () => app(CalculateTeamMetrics::class)->execute($team, 2026))->toThrow(EloAdmissionRefused::class);
    expect(metricWriterRows())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('rechecks the same metric release after actual external acquisition', function (): void {
    [, $team, $release] = metricWriterFixture();
    metricWriterProvider(fn () => app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic metric authority revoked during acquisition.'));
    $before = metricWriterRows();
    expect(fn () => app(CalculateTeamMetrics::class)->execute($team, 2026))->toThrow(EloAdmissionRefused::class);
    expect(metricWriterRows())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('refuses a corrected Elo source before replacing a stored metric', function (): void {
    [$game, $team] = metricWriterFixture();
    TeamMetric::query()->create(['team_id' => $team->id, 'season' => 2026, 'net_rating' => 9, 'calculation_date' => '2026-09-02']);
    DB::table('cfb_games')->where('id', $game->id)->update(['home_score' => 31]);
    metricWriterProvider();
    $before = metricWriterRows();
    expect(fn () => app(CalculateTeamMetrics::class)->execute($team, 2026))->toThrow(EloAdmissionRefused::class, 'cfb_start_evidence_current_facts_mismatch');
    expect(metricWriterRows())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('refuses a mutable team rating which disagrees with genuine prospective history', function (): void {
    [, $team] = metricWriterFixture();
    DB::table('cfb_teams')->where('id', $team->id)->update(['elo_rating' => 1900]);
    metricWriterProvider();
    $before = metricWriterRows();
    expect(fn () => app(CalculateTeamMetrics::class)->execute($team->fresh(), 2026))->toThrow(EloAdmissionRefused::class);
    expect(metricWriterRows())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('persists a coherent prospective metric with external work outside its owned transaction', function (): void {
    [, $team] = metricWriterFixture();
    metricWriterProvider();
    $metric = app(CalculateTeamMetrics::class)->execute($team, 2026);
    expect($metric)->not->toBeNull()->and($metric->fresh()->wins)->toBe(1)
        ->and($metric->fresh()->rating_consensus_sources)->toHaveKey('elo')
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('refuses a caller owned metric transaction without rolling back the callers frame', function (): void {
    [, $team] = metricWriterFixture();
    $provider = Mockery::mock(CollegeFootballDataService::class);
    $provider->shouldNotReceive('getWepaTeamSeason')->shouldNotReceive('getAdvancedTeamSeasonStats');
    app()->instance(CollegeFootballDataService::class, $provider);
    DB::beginTransaction();
    try {
        $before = metricWriterRows();
        expect(fn () => app(CalculateTeamMetrics::class)->execute($team, 2026))->toThrow(EloAdmissionRefused::class);
        expect(metricWriterRows())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(1)
            ->and(DB::connection()->getPdo()->inTransaction())->toBeTrue();
    } finally {
        DB::rollBack();
    }
});

it('rolls back metric persistence cancellation or raw postimage substitution', function (string $fault): void {
    [, $team] = metricWriterFixture();
    TeamMetric::query()->create(['team_id' => $team->id, 'season' => 2026, 'net_rating' => 9, 'calculation_date' => '2026-09-02']);
    metricWriterProvider();
    $before = metricWriterRows();
    $dispatcher = TeamMetric::getEventDispatcher();
    TeamMetric::setEventDispatcher(clone $dispatcher);
    if ($fault === 'cancel') {
        TeamMetric::saving(fn () => false);
    } else {
        TeamMetric::saved(fn (TeamMetric $row) => DB::table('cfb_team_metrics')->where('id', $row->id)->update(['net_rating' => 77]));
    }
    try {
        expect(fn () => app(CalculateTeamMetrics::class)->execute($team, 2026))->toThrow(EloAdmissionRefused::class);
    } finally {
        TeamMetric::setEventDispatcher($dispatcher);
    }
    expect(metricWriterRows())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['cancel', 'substitute']);

it('rolls back a metric and an Elo source changed by its actual save callback', function (): void {
    [$game, $team] = metricWriterFixture();
    metricWriterProvider();
    $before = metricWriterRows();
    $sourceBefore = (array) DB::table('cfb_games')->where('id', $game->id)->first();
    $dispatcher = TeamMetric::getEventDispatcher();
    TeamMetric::setEventDispatcher(clone $dispatcher);
    TeamMetric::saved(fn () => DB::table('cfb_games')->where('id', $game->id)->update(['home_score' => 99]));
    try {
        expect(fn () => app(CalculateTeamMetrics::class)->execute($team, 2026))
            ->toThrow(EloAdmissionRefused::class, 'cfb_metric_elo_sources_changed_during_write');
    } finally {
        TeamMetric::setEventDispatcher($dispatcher);
    }
    expect(metricWriterRows())->toBe($before)
        ->and((array) DB::table('cfb_games')->where('id', $game->id)->first())->toBe($sourceBefore)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('keeps existing metrics when external refresh authority is revoked', function (string $when): void {
    [, $team, $release] = metricWriterFixture();
    TeamMetric::query()->create(['team_id' => $team->id, 'season' => 2026, 'net_rating' => 9, 'calculation_date' => '2026-09-02']);
    if ($when === 'before') {
        app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic external refresh revoked.');
        $provider = Mockery::mock(CollegeFootballDataService::class);
        $provider->shouldNotReceive('getWepaTeamSeason')->shouldNotReceive('getAdvancedTeamSeasonStats');
        app()->instance(CollegeFootballDataService::class, $provider);
    } else {
        metricWriterProvider(fn () => app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic refresh revoked during fetch.'));
    }
    $before = metricWriterRows();
    expect(fn () => app(CalculateTeamMetrics::class)->refreshExternalMetrics($team, 2026))->toThrow(EloAdmissionRefused::class);
    expect(metricWriterRows())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['before', 'during']);

it('refuses a revoked cleanup and conserves the otherwise removable non FBS metric', function (): void {
    [, , $release] = metricWriterFixture();
    $other = Team::factory()->create(['elo_rating' => 1500]);
    TeamSeasonAffiliation::create(['team_id' => $other->id, 'season' => 2026, 'subdivision' => 'FCS',
        'conference' => 'Synthetic', 'source' => 'synthetic_metric_cleanup']);
    TeamMetric::query()->create(['team_id' => $other->id, 'season' => 2026, 'net_rating' => 9, 'calculation_date' => '2026-09-02']);
    app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic cleanup revoked.');
    $before = metricWriterRows();
    expect(fn () => app(CalculateTeamMetrics::class)->purgeNonFbsMetrics(2026))->toThrow(EloAdmissionRefused::class);
    expect(metricWriterRows())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
});

it('performs a metric writer positive external refresh without relabeling the full calculation date', function (): void {
    [, $team] = metricWriterFixture();
    $row = TeamMetric::query()->create(['team_id' => $team->id, 'season' => 2026,
        'net_rating' => 9, 'calculation_date' => '2026-08-31']);
    metricWriterProvider();
    $result = app(CalculateTeamMetrics::class)->refreshExternalMetrics($team, 2026);
    expect($result)->not->toBeNull()->and($result->id)->toBe($row->id)
        ->and((float) $result->fresh()->net_rating)->toBe(9.0)
        ->and($result->fresh()->calculation_date->toDateString())->toBe('2026-08-31')
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('performs a metric writer positive non FBS cleanup while preserving the complete FBS row', function (): void {
    [, $team] = metricWriterFixture();
    $other = Team::factory()->create(['elo_rating' => 1500]);
    TeamSeasonAffiliation::create(['team_id' => $other->id, 'season' => 2026, 'subdivision' => 'FCS',
        'conference' => 'Synthetic', 'source' => 'synthetic_metric_cleanup']);
    $keep = TeamMetric::query()->create(['team_id' => $team->id, 'season' => 2026,
        'net_rating' => 9, 'calculation_date' => '2026-09-02']);
    $remove = TeamMetric::query()->create(['team_id' => $other->id, 'season' => 2026,
        'net_rating' => -9, 'calculation_date' => '2026-09-02']);
    $before = (array) DB::table('cfb_team_metrics')->where('id', $keep->id)->first();
    expect(app(CalculateTeamMetrics::class)->purgeNonFbsMetrics(2026))->toBe(1)
        ->and((array) DB::table('cfb_team_metrics')->where('id', $keep->id)->first())->toBe($before)
        ->and(DB::table('cfb_team_metrics')->where('id', $remove->id)->exists())->toBeFalse()
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('rolls back an actual metric save when its ancillary source is changed by the save callback', function (string $source): void {
    [$game, $team] = metricWriterFixture();
    $play = Play::create(['game_id' => $game->id, 'possession_team_id' => $team->id,
        'espn_play_id' => 'synthetic-ancillary-home', 'sequence_number' => 1, 'period' => 1,
        'is_epa_eligible' => true, 'true_epa' => 1]);
    $fpi = FpiRating::create(['team_id' => $team->id, 'season' => 2026, 'week' => 1, 'fpi' => 5]);
    metricWriterProvider();
    $snapshot = fn () => collect(['cfb_team_metrics', 'cfb_plays', 'cfb_team_stats', 'cfb_fpi_ratings'])
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->all();
    $before = $snapshot();
    $dispatcher = TeamMetric::getEventDispatcher();
    TeamMetric::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    TeamMetric::saved(function () use ($source, $play, $fpi, $game, $team, &$hits): void {
        expect(++$hits)->toBe(1);
        match ($source) {
            'play-update' => DB::table('cfb_plays')->where('id', $play->id)->update(['true_epa' => 7]),
            'play-delete' => DB::table('cfb_plays')->where('id', $play->id)->delete(),
            'play-insert' => DB::table('cfb_plays')->insert(['game_id' => $game->id, 'possession_team_id' => $team->id,
                'espn_play_id' => 'synthetic-ancillary-insert', 'sequence_number' => 3, 'period' => 1,
                'is_epa_eligible' => true, 'true_epa' => 7]),
            'stat-update' => DB::table('cfb_team_stats')->where('game_id', $game->id)->where('team_id', $team->id)->update(['total_yards' => 999]),
            'fpi-update' => DB::table('cfb_fpi_ratings')->where('id', $fpi->id)->update(['fpi' => 99]),
        };
    });
    try {
        expect(fn () => app(CalculateTeamMetrics::class)->execute($team, 2026))
            ->toThrow(EloAdmissionRefused::class, 'cfb_metric_ancillary_sources_changed_during_write');
    } finally {
        TeamMetric::setEventDispatcher($dispatcher);
    }
    expect($hits)->toBe(1)->and($snapshot())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['play-update', 'play-delete', 'play-insert', 'stat-update', 'fpi-update']);

it('rolls back a metric when availability inputs change during its save callback', function (string $source): void {
    [$game, $team] = metricWriterFixture();
    config(['cfb.predictions.player_availability.enabled' => $source !== 'fallback']);
    $player = Player::create(['espn_id' => 'synthetic-availability', 'team_id' => $team->id, 'full_name' => 'Synthetic Player', 'position' => 'QB']);
    $injury = PlayerInjury::create(['player_id' => $player->id, 'team_id' => $team->id, 'injury_key' => 'synthetic-injury', 'status' => 'Out', 'is_active' => true]);
    $stat = PlayerStat::create(['player_id' => $player->id, 'team_id' => $team->id, 'game_id' => $game->id, 'passing_attempts' => 30, 'passing_yards' => 200]);
    metricWriterProvider();
    $snapshot = fn () => collect(['cfb_team_metrics', 'cfb_players', 'cfb_player_injuries', 'cfb_player_stats'])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])->all();
    $before = $snapshot();
    $dispatcher = TeamMetric::getEventDispatcher();
    TeamMetric::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    TeamMetric::saved(function () use ($source, $player, $injury, $stat, $team, &$hits): void {
        expect(++$hits)->toBe(1);
        match ($source) {
            'status', 'fallback' => DB::table('cfb_player_injuries')->where('id', $injury->id)->update(['status' => 'Questionable']),
            'delete' => DB::table('cfb_player_injuries')->where('id', $injury->id)->delete(),
            'insert' => DB::table('cfb_player_injuries')->insert(['player_id' => $player->id, 'team_id' => $team->id, 'injury_key' => 'synthetic-insert', 'status' => 'Out', 'is_active' => true]),
            'position' => DB::table('cfb_players')->where('id', $player->id)->update(['position' => 'WR']),
            'production' => DB::table('cfb_player_stats')->where('id', $stat->id)->update(['passing_yards' => 900]),
        };
    });
    try {
        expect(fn () => app(CalculateTeamMetrics::class)->execute($team, 2026))->toThrow(EloAdmissionRefused::class, 'cfb_metric_ancillary_sources_changed_during_write');
    } finally {
        TeamMetric::setEventDispatcher($dispatcher);
    }
    expect($hits)->toBe(1)->and($snapshot())->toBe($before)->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['status', 'delete', 'insert', 'position', 'production', 'fallback']);

it('rechecks consumed mapping predicates after a metric save callback', function (string $source): void {
    [, $team] = metricWriterFixture();
    $mapping = CfbdTeamMapping::create(['sport' => 'cfb', 'cfbd_team_id' => 1001, 'cfbd_team_name' => 'Synthetic Mapping', 'espn_team_name' => 'Synthetic Mapping']);
    metricWriterProvider();
    $before = DB::table('cfbd_team_mappings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $dispatcher = TeamMetric::getEventDispatcher();
    TeamMetric::setEventDispatcher(clone $dispatcher);
    TeamMetric::saved(function () use ($source, $mapping): void {
        if ($source === 'update') {
            DB::table('cfbd_team_mappings')->where('id', $mapping->id)->update(['cfbd_team_id' => 1002]);
        } else {
            DB::table('cfbd_team_mappings')->insert(['sport' => 'cfb', 'cfbd_team_id' => 1003, 'cfbd_team_name' => 'Synthetic New Mapping', 'espn_team_name' => 'Synthetic New Mapping']);
        }
    });
    try {
        expect(fn () => app(CalculateTeamMetrics::class)->execute($team, 2026))->toThrow(EloAdmissionRefused::class, 'cfb_metric_ancillary_sources_changed_during_write');
    } finally {
        TeamMetric::setEventDispatcher($dispatcher);
    }
    expect(metricWriterRows())->toBe([])->and(DB::table('cfbd_team_mappings')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($before);
})->with(['update', 'insert']);

it('rechecks metric inputs after the final Elo source world model callbacks', function (): void {
    [$game, $team] = metricWriterFixture();
    $play = Play::create(['game_id' => $game->id, 'possession_team_id' => $team->id, 'espn_play_id' => 'synthetic-late-play', 'is_epa_eligible' => true, 'true_epa' => 1]);
    metricWriterProvider();
    $gameDispatcher = Game::getEventDispatcher();
    $metricDispatcher = TeamMetric::getEventDispatcher();
    Game::setEventDispatcher(clone $gameDispatcher);
    TeamMetric::setEventDispatcher(clone $metricDispatcher);
    $saved = false;
    $hits = 0;
    TeamMetric::saved(function () use (&$saved): void {
        $saved = true;
    });
    Game::retrieved(function () use (&$saved, &$hits, $play): void {
        if ($saved && $hits === 0) {
            $hits++;
            DB::table('cfb_plays')->where('id', $play->id)->update(['true_epa' => 7]);
        }
    });
    try {
        expect(fn () => app(CalculateTeamMetrics::class)->execute($team, 2026))->toThrow(EloAdmissionRefused::class, 'cfb_metric_ancillary_sources_changed_during_write');
    } finally {
        Game::setEventDispatcher($gameDispatcher);
        TeamMetric::setEventDispatcher($metricDispatcher);
    }
    expect($hits)->toBe(1)->and(metricWriterRows())->toBe([])->and((float) $play->fresh()->true_epa)->toBe(1.0)->and(DB::connection()->transactionLevel())->toBe(0);
});
