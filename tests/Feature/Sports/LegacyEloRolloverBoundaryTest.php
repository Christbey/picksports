<?php

use App\Models\CBB\EloRating;
use App\Models\CBB\Game;
use App\Models\CBB\Team;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once dirname(__DIR__, 2).'/Support/LegacyEloTrace.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
});

function legacyRolloverRows(string $sport): array
{
    $team = new ('App\\Models\\'.$sport.'\\Team');
    $history = new ('App\\Models\\'.$sport.'\\EloRating');

    return [
        'teams' => DB::table($team->getTable())->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        'history' => DB::table($history->getTable())->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
    ];
}

it('does not compound an explicit empty CBB preseason rollover on retry', function (): void {
    $home = Team::factory()->create(['elo_rating' => 1600]);
    $away = Team::factory()->create(['elo_rating' => 1400]);
    expect(Game::query()->count())->toBe(0);
    expect(EloRating::query()->count())->toBe(0);
    $this->artisan('cbb:calculate-elo', ['--season' => 2026, '--regress' => true])->assertSuccessful();
    legacyEloTrace('CBB-first-empty-rollover', ['rows' => legacyRolloverRows('CBB')]);
    $factor = (float) config('cbb.elo.offseason_regression_factor', 0.3);
    $default = (float) (config('cbb.elo.default') ?? config('cbb.elo.default_rating'));
    expect((int) $home->fresh()->elo_rating)->toBe((int) round(1600 * (1 - $factor) + $default * $factor));
    expect((int) $away->fresh()->elo_rating)->toBe((int) round(1400 * (1 - $factor) + $default * $factor));
    $once = legacyRolloverRows('CBB');
    $this->artisan('cbb:calculate-elo', ['--season' => 2026, '--regress' => true])->assertSuccessful();
    legacyEloTrace('CBB-empty-rollover-retry', ['once' => $once, 'twice' => legacyRolloverRows('CBB')]);
    expect(legacyRolloverRows('CBB'))->toBe($once);
});

it('rolls back NFL team projections and week-zero history together after a marker failure', function (): void {
    App\Models\NFL\Team::factory()->create(['elo_rating' => 1600]);
    $last = App\Models\NFL\Team::factory()->create(['elo_rating' => 1400]);
    $before = legacyRolloverRows('NFL');
    $event = 'eloquent.creating: '.App\Models\NFL\EloRating::class;
    $originalDispatcher = Model::getEventDispatcher();
    $ownedDispatcher = clone $originalDispatcher;
    Model::setEventDispatcher($ownedDispatcher);
    $ownedDispatcher->listen($event, function ($history) use ($last): void {
        if ((int) $history->team_id === (int) $last->id) {
            throw new RuntimeException('Owned NFL marker failure');
        }
    });
    $caught = null;
    try {
        $this->artisan('nfl:calculate-elo', ['--season' => 2026, '--regress' => true])->run();
    } catch (RuntimeException $exception) {
        $caught = $exception;
    } finally {
        Model::setEventDispatcher($originalDispatcher);
    }
    legacyEloTrace('NFL-marker-failure', ['before' => $before, 'after' => legacyRolloverRows('NFL'), 'error' => $caught?->getMessage()]);
    expect($caught?->getMessage())->toBe('Owned NFL marker failure');
    expect(legacyRolloverRows('NFL'))->toBe($before);
});

it('preserves complete successful NFL rollover history on the identical retry', function (): void {
    App\Models\NFL\Team::factory()->create(['elo_rating' => 1600]);
    App\Models\NFL\Team::factory()->create(['elo_rating' => 1400]);
    $this->artisan('nfl:calculate-elo', ['--season' => 2026, '--regress' => true])->assertSuccessful();
    legacyEloTrace('NFL-first-complete-rollover', ['rows' => legacyRolloverRows('NFL')]);
    expect(App\Models\NFL\EloRating::query()->where('season', 2026)->where('week', 0)->count())->toBe(2);
    $once = legacyRolloverRows('NFL');
    $this->artisan('nfl:calculate-elo', ['--season' => 2026, '--regress' => true])->assertSuccessful();
    legacyEloTrace('NFL-rollover-retry', ['once' => $once, 'twice' => legacyRolloverRows('NFL')]);
    expect(legacyRolloverRows('NFL'))->toBe($once);
});
