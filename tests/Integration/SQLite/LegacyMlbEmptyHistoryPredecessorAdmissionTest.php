<?php

use App\Actions\MLB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\MLB\EloRating;
use App\Models\MLB\Game;
use App\Models\MLB\PitcherEloRating;
use App\Models\MLB\Player;
use App\Models\MLB\PlayerStat;
use App\Models\MLB\Team;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Support\MLB\MlbGameStart;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedMlbGameFixture;

uses(StandaloneEloTestCase::class);

function mlbEmptyHistoryRows(): array
{
    $connection = DB::connection();
    $names = array_column($connection->getSchemaBuilder()->getTables(), 'name');
    $names = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'sport_elo_')
        || str_starts_with($name, 'mlb_') || in_array($name, ['sport_events', 'sport_event_results', 'event_input_snapshots'], true)));
    sort($names);
    if (count($names) > 100) {
        throw new RuntimeException('Legacy predecessor fixture table budget exceeded.');
    }
    $state = [];
    foreach ($names as $name) {
        $rows = $connection->table($name)->useWritePdo()->limit(2001)->get()->map(static fn ($row): array => (array) $row)->all();
        if (count($rows) > 2000) {
            throw new RuntimeException('Legacy predecessor fixture row budget exceeded.');
        }
        usort($rows, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
        $state[$name] = $rows;
    }

    return $state;
}

function mlbEmptyHistoryTrace(array $state): void
{
    $path = getenv('REVIEW_MLB_EMPTY_HISTORY_TRACE');
    if ($path === false || $path === '') {
        return;
    }
    $line = json_encode($state, JSON_THROW_ON_ERROR)."\n";
    if (! str_starts_with($path, '/private/tmp/') || is_link($path)
        || strlen($line) + (is_file($path) ? filesize($path) : 0) > 4194304
        || file_put_contents($path, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
        throw new RuntimeException('Legacy predecessor trace refused.');
    }
}

it('admits only the earliest observed MLB participant final when legacy team and pitcher history is empty', function (bool $targetLater): void {
    expect(DB::connection()->getDriverName())->toBe('sqlite')->and(DB::connection()->getDatabaseName())->toBe(':memory:');
    config(['elo_integrity.enabled' => false]);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-29T12:00:00Z'));
    $gate = DB::table('sport_elo_writer_gates')->where('sport', 'mlb')->first();
    expect($gate)->not->toBeNull()->and($gate->mode)->toBe('disabled')->and((int) $gate->generation)->toBe(0)
        ->and($gate->calculation_version)->toBeNull()->and($gate->configuration_hash)->toBeNull()
        ->and(DB::table('sport_elo_season_initializations')->where('sport', 'mlb')->count())->toBe(0)
        ->and(app(EloAdmissionMode::class)->managed('mlb', DB::connection()))->toBeFalse();
    $participant = Team::factory()->create(['elo_rating' => 1500]);
    $earlierOpponent = Team::factory()->create(['elo_rating' => 1500]);
    $laterOpponent = Team::factory()->create(['elo_rating' => 1500]);
    $participantPitcher = Player::factory()->pitcher()->create(['team_id' => $participant->id, 'elo_rating' => 1500]);
    $earlierPitcher = Player::factory()->pitcher()->create(['team_id' => $earlierOpponent->id, 'elo_rating' => 1500]);
    $laterPitcher = Player::factory()->pitcher()->create(['team_id' => $laterOpponent->id, 'elo_rating' => 1500]);
    $make = static function (Team $opponent, Player $opponentPitcher, CarbonImmutable $start, int $week) use ($participant, $participantPitcher): Game {
        $game = Game::factory()->create(['home_team_id' => $participant->id, 'away_team_id' => $opponent->id,
            'season' => 2026, 'season_type' => config('mlb.season.types.regular'), 'week' => $week,
            'game_date' => $start->toDateString(), 'game_time' => $start->toTimeString(),
            'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3]);
        $game = ObservedMlbGameFixture::observe($game, $start);
        $game->update(['status' => 'STATUS_FINAL']);
        PlayerStat::factory()->pitching()->create(['game_id' => $game->id, 'team_id' => $participant->id,
            'player_id' => $participantPitcher->id, 'innings_pitched' => 6.0]);
        PlayerStat::factory()->pitching()->create(['game_id' => $game->id, 'team_id' => $opponent->id,
            'player_id' => $opponentPitcher->id, 'innings_pitched' => 5.0]);
        expect(MlbGameStart::for($game))->not->toBeNull()
            ->and(MlbGameStart::for($game)->equalTo($start))->toBeTrue();

        return $game->fresh();
    };
    $earlier = $make($earlierOpponent, $earlierPitcher, CarbonImmutable::parse('2026-06-15T18:00:00Z'), 12);
    $later = $make($laterOpponent, $laterPitcher, CarbonImmutable::parse('2026-06-16T18:00:00Z'), 12);
    expect(EloRating::count())->toBe(0)->and(PitcherEloRating::count())->toBe(0)
        ->and($earlier->home_score)->toBe(0)->and($later->home_score)->toBe(0);
    $before = mlbEmptyHistoryRows();
    $caught = null;
    $result = null;
    try {
        try {
            $result = (new CalculateElo)->execute($targetLater ? $later : $earlier);
        } catch (EloAdmissionRefused $exception) {
            $caught = $exception;
        } finally {
            $after = mlbEmptyHistoryRows();
            mlbEmptyHistoryTrace(['target_later' => $targetLater, 'earlier_game_id' => $earlier->id, 'later_game_id' => $later->id,
                'earlier_observed_start' => MlbGameStart::for($earlier)->toIso8601String(),
                'later_observed_start' => MlbGameStart::for($later)->toIso8601String(),
                'before' => $before, 'after' => $after, 'result' => $result,
                'refusal' => $caught === null ? null : ['class' => $caught::class, 'message' => $caught->getMessage()]]);
        }
        if ($targetLater) {
            expect($caught)->toBeInstanceOf(EloAdmissionRefused::class)->and($after)->toBe($before);
        } else {
            expect($caught)->toBeNull()->and($result['skipped'])->toBeFalse()
                ->and($result['home_team_change'])->toBeLessThan(0)->and($result['home_pitcher_change'])->toBeLessThan(0)
                ->and(EloRating::where('game_id', $earlier->id)->count())->toBe(2)
                ->and(PitcherEloRating::where('game_id', $earlier->id)->count())->toBe(2)
                ->and(EloRating::where('game_id', $later->id)->count())->toBe(0)
                ->and(PitcherEloRating::where('game_id', $later->id)->count())->toBe(0)
                ->and((float) $participant->fresh()->elo_rating)->toBeLessThan(1500)
                ->and((float) $participantPitcher->fresh()->elo_rating)->toBeLessThan(1500)
                ->and((float) $laterOpponent->fresh()->elo_rating)->toBe(1500.0)
                ->and((float) $laterPitcher->fresh()->elo_rating)->toBe(1500.0);
        }
    } finally {
        $this->travelBack();
    }
})->with(['later observed unrecorded predecessor' => true, 'earliest observed final remains admitted' => false])
    ->group('sqlite-engine-only-contract');
