<?php

use App\Actions\CFB\CalculateElo;
use App\Actions\CFB\CalculateTeamMetrics;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\EloRating;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Models\CFB\TeamStat;
use App\Services\CFB\PlayerAvailabilityImpactService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;

require_once __DIR__.'/../../Fixtures/cfb_prospective_producer.php';
uses(StandaloneEloTestCase::class);

it('retains the genuinely calculated active model in persisted historical metric consensus', function (bool $prospective): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    config(['app.code_version' => str_repeat('a', 40)]);
    Http::fake(['*' => Http::response([])]);
    Queue::fake();
    [$game] = detailsReceiptFixture($prospective);
    $game->forceFill(['week' => 1, 'season_type' => 'regular', 'neutral_site' => false])->saveQuietly();
    foreach ([$game->homeTeam, $game->awayTeam] as $team) {
        $team->forceFill(['elo_rating' => 1500])->saveQuietly();
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026, 'subdivision' => 'FBS',
            'conference' => 'Synthetic', 'source' => 'synthetic_prospective_metrics']);
        TeamStat::create(['team_id' => $team->id, 'game_id' => $game->id,
            'team_type' => $team->id === $game->home_team_id ? 'home' : 'away',
            'total_yards' => 350, 'passing_yards' => 200, 'rushing_yards' => 150,
            'interceptions' => 0, 'fumbles_lost' => 0]);
    }
    expect(app(CalculateElo::class)->execute($game->fresh())['skipped'])->toBeFalse();
    $history = EloRating::where('team_id', $game->home_team_id)->sole();
    expect($history->model_version)->toBe($prospective ? 'cfb-elo-2.0.3' : CalculateElo::MODEL_VERSION);
    $expected = round(((float) $history->elo_rating - (float) config('cfb.elo.default_rating', 1500))
        * (float) config('cfb.predictions.points_per_elo', 0.08), 3);
    $this->travelTo(CarbonImmutable::parse('2027-09-02T12:00:00Z'));
    $this->mock(PlayerAvailabilityImpactService::class)
        ->shouldNotReceive('adjustedTeamRating')->shouldNotReceive('totalAdjustment');
    $metric = app(CalculateTeamMetrics::class)->execute($game->homeTeam->fresh(), 2026);
    expect($metric)->not->toBeNull();
    $persisted = $metric->fresh();
    expect($persisted->rating_consensus_sources)->toHaveKey('elo')
        ->and((float) $persisted->rating_consensus_sources['elo']['value'])->toBe($expected)
        ->and(DB::connection()->transactionLevel())->toBe(0);
    $this->travelBack();
})->with(['legacy' => false, 'prospective' => true]);

it('refuses a changed prospective history receipt before persisting historical metrics', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    config(['app.code_version' => str_repeat('a', 40)]);
    Http::fake(['*' => Http::response([])]);
    Queue::fake();
    [$game] = detailsReceiptFixture();
    $game->forceFill(['week' => 1, 'season_type' => 'regular', 'neutral_site' => false])->saveQuietly();
    foreach ([$game->homeTeam, $game->awayTeam] as $team) {
        $team->forceFill(['elo_rating' => 1500])->saveQuietly();
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026, 'subdivision' => 'FBS',
            'conference' => 'Synthetic', 'source' => 'synthetic_prospective_metrics']);
        TeamStat::create(['team_id' => $team->id, 'game_id' => $game->id,
            'team_type' => $team->id === $game->home_team_id ? 'home' : 'away',
            'total_yards' => 350, 'passing_yards' => 200, 'rushing_yards' => 150,
            'interceptions' => 0, 'fumbles_lost' => 0]);
    }
    expect(app(CalculateElo::class)->execute($game->fresh())['skipped'])->toBeFalse();
    $this->travelTo(CarbonImmutable::parse('2027-09-02T12:00:00Z'));
    DB::table('cfb_elo_ratings')->where('team_id', $game->home_team_id)
        ->update(['receipt_hash' => str_repeat('0', 64)]);
    $before = DB::table('cfb_team_metrics')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    expect(fn () => app(CalculateTeamMetrics::class)->execute($game->homeTeam->fresh(), 2026))
        ->toThrow(EloAdmissionRefused::class, 'cfb_receipt_missing_or_changed_requires_review');
    expect(DB::table('cfb_team_metrics')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all())->toBe($before)
        ->and(DB::connection()->transactionLevel())->toBe(0);
    $this->travelBack();
});
