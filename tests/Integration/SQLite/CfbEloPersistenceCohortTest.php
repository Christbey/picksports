<?php

use App\Actions\CFB\CalculateElo;
use App\Exceptions\EloAdmissionRefused;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use App\Models\CFB\TeamSeasonAffiliation;
use App\Services\CFB\Elo\EloRebuildService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\StandaloneEloTestCase;
use Tests\Support\ObservedCfbGameFixture;

uses(StandaloneEloTestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T00:00:00Z'));
});

final class CfbCandidateFetchStatement extends PDOStatement
{
    protected function __construct(private object $trace) {}

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        foreach ($rows as $row) {
            $values = is_object($row) ? (array) $row : $row;
            if (str_contains($this->queryString, 'cfb_elo_rebuilds')) {
                $this->trace->rows++;
            }
            if (! is_array($values)) {
                continue;
            }
            foreach (['payload', 'comparison'] as $field) {
                if (isset($values[$field]) && is_string($values[$field])) {
                    $this->trace->largest = max($this->trace->largest, strlen($values[$field]));
                }
            }
        }

        return $rows;
    }
}

function cfbAckGame(): Game
{
    [$home, $away] = Team::factory()->count(2)->create(['elo_rating' => 1500])->all();
    foreach ([$home, $away] as $team) {
        TeamSeasonAffiliation::create(['team_id' => $team->id, 'season' => 2026,
            'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_ack']);
    }
    $game = Game::factory()->create(['home_team_id' => $home->id, 'away_team_id' => $away->id,
        'season' => 2026, 'season_type' => 'regular', 'week' => 1,
        'game_date' => '2026-09-01', 'game_time' => '12:00:00', 'status' => 'STATUS_SCHEDULED',
        'home_score' => 0, 'away_score' => 3, 'neutral_site' => false]);
    $game = ObservedCfbGameFixture::observe($game, '2026-09-01T12:00:00Z');
    $game->update(['status' => 'STATUS_FINAL']);

    return $game->refresh();
}

function cfbAckRows(): array
{
    $rows = [];
    foreach (['cfb_games', 'cfb_teams', 'cfb_elo_ratings', 'cfb_elo_season_initializations', 'cfb_elo_rebuilds'] as $table) {
        $rows[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $rows;
}

it('refuses a later callback rewrite of earlier history or a leaked savepoint instead of acknowledging CFB', function (string $fault): void {
    $game = cfbAckGame();
    $before = cfbAckRows();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $dispatcher = Model::getEventDispatcher();
    expect($dispatcher)->not->toBeNull();
    Model::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Team::updating(function (Team $team) use ($game, $fault, $connection, &$hits): void {
        if ((int) $team->id !== (int) $game->away_team_id) {
            return;
        }
        $hits++;
        if ($fault === 'earlier_history') {
            $row = $connection->table('cfb_elo_ratings')->where('game_id', $game->id)
                ->where('team_id', $game->home_team_id)->first(['id', 'elo_rating']);
            if ($row === null || $connection->table('cfb_elo_ratings')->where('id', $row->id)
                ->update(['elo_rating' => (float) $row->elo_rating + 100]) !== 1) {
                throw new RuntimeException('Synthetic earlier-history fault did not execute.');
            }
        } else {
            $connection->beginTransaction();
        }
    });
    $error = null;
    $result = null;
    try {
        try {
            $result = app(CalculateElo::class)->execute($game);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        $after = cfbAckRows();
        $depth = $connection->transactionLevel();
        $physical = $pdo->inTransaction();
        fwrite(STDERR, json_encode(['case' => $fault, 'hits' => $hits, 'result' => $result,
            'exception' => $error === null ? null : $error::class, 'before' => $before, 'after' => $after,
            'transaction_level' => $depth, 'physical_transaction' => $physical,
            'original_pdo' => $connection->getPdo() === $pdo], JSON_THROW_ON_ERROR).PHP_EOL);
        expect($hits)->toBe(1);
        expect($error)->toBeInstanceOf(EloAdmissionRefused::class);
        expect($after)->toBe($before);
        expect($depth)->toBe(0);
        expect($physical)->toBeFalse();
        expect($connection->getPdo())->toBe($pdo);
    } finally {
        Model::setEventDispatcher($dispatcher);
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }
})->with(['earlier_history', 'savepoint']);

it('acknowledges unchanged CFB paired history and ends its physical transaction', function (): void {
    $game = cfbAckGame();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $result = app(CalculateElo::class)->execute($game);
    $history = DB::table('cfb_elo_ratings')->where('game_id', $game->id)->orderBy('team_id')->get();
    expect($result['skipped'])->toBeFalse();
    expect($history)->toHaveCount(2);
    foreach ($history as $row) {
        expect((float) Team::findOrFail($row->team_id)->elo_rating)->toBe((float) $row->elo_rating);
        expect($row->model_version)->toBe(CalculateElo::MODEL_VERSION);
        expect($row->result_fingerprint)->toBe(app(CalculateElo::class)->fingerprint($game));
    }
    expect($connection->transactionLevel())->toBe(0);
    expect($pdo->inTransaction())->toBeFalse();
    expect($connection->getPdo())->toBe($pdo);
});

it('rolls back activation when a later callback rewrites installed history or leaks a savepoint', function (string $fault): void {
    $game = cfbAckGame();
    $service = app(EloRebuildService::class);
    $candidate = $service->build();
    $before = cfbAckRows();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $dispatcher = Model::getEventDispatcher();
    expect($dispatcher)->not->toBeNull();
    Model::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    Team::updating(function (Team $team) use ($game, $fault, $connection, &$hits): void {
        if ((int) $team->id !== (int) $game->away_team_id) {
            return;
        }
        $hits++;
        if ($fault === 'earlier_history') {
            $row = $connection->table('cfb_elo_ratings')->where('game_id', $game->id)
                ->where('team_id', $game->home_team_id)->first(['id', 'elo_rating']);
            if ($row === null || $connection->table('cfb_elo_ratings')->where('id', $row->id)
                ->update(['elo_rating' => (float) $row->elo_rating + 100]) !== 1) {
                throw new RuntimeException('Synthetic earlier-history fault did not execute.');
            }
        } else {
            $connection->beginTransaction();
        }
    });
    $error = null;
    $result = null;
    try {
        try {
            $result = $service->activate($candidate['id']);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        $after = cfbAckRows();
        $depth = $connection->transactionLevel();
        $physical = $pdo->inTransaction();
        fwrite(STDERR, json_encode(['case' => 'activation_'.$fault, 'hits' => $hits, 'result' => $result,
            'exception' => $error === null ? null : $error::class, 'before' => $before, 'after' => $after,
            'transaction_level' => $depth, 'physical_transaction' => $physical,
            'original_pdo' => $connection->getPdo() === $pdo], JSON_THROW_ON_ERROR).PHP_EOL);
        expect($hits)->toBe(1);
        expect($error)->toBeInstanceOf(EloAdmissionRefused::class);
        expect($after)->toBe($before);
        expect($depth)->toBe(0);
        expect($physical)->toBeFalse();
        expect($connection->getPdo())->toBe($pdo);
    } finally {
        Model::setEventDispatcher($dispatcher);
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }
})->with(['earlier_history', 'savepoint']);

it('retains successful activation with complete paired history and a closed physical transaction', function (): void {
    $game = cfbAckGame();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $service = app(EloRebuildService::class);
    $candidate = $service->build();
    $result = $service->activate($candidate['id']);
    expect($result['status'])->toBe('active');
    expect(DB::table('cfb_elo_rebuilds')->where('id', $candidate['id'])->value('status'))->toBe('active');
    expect(DB::table('cfb_elo_ratings')->where('active_slot', 1)->where('game_id', $game->id)->count())->toBe(2);
    expect($connection->transactionLevel())->toBe(0);
    expect($pdo->inTransaction())->toBeFalse();
    expect($connection->getPdo())->toBe($pdo);
});

it('preserves retired facts and a single active candidate across activation callbacks', function (string $fault): void {
    $first = cfbAckGame();
    $connection = DB::connection();
    $pdo = $connection->getPdo();
    $service = app(EloRebuildService::class);
    $oldCandidate = $service->build();
    $service->activate($oldCandidate['id']);
    $oldHistory = $connection->table('cfb_elo_ratings')->where('game_id', $first->id)->where('team_id', $first->home_team_id)->sole();
    $oldInitialization = $connection->table('cfb_elo_season_initializations')->where('team_id', $first->away_team_id)->sole();
    TeamSeasonAffiliation::where('team_id', $first->away_team_id)->update(['subdivision' => 'FCS']);
    $other = Team::factory()->create(['elo_rating' => 1500]);
    TeamSeasonAffiliation::create(['team_id' => $other->id, 'season' => 2026,
        'subdivision' => 'FBS', 'conference' => 'Synthetic', 'source' => 'synthetic_ack']);
    $next = Game::factory()->create(['home_team_id' => $first->home_team_id, 'away_team_id' => $other->id,
        'season' => 2026, 'season_type' => 'regular', 'week' => 1, 'game_date' => '2026-09-01',
        'game_time' => '18:00:00', 'status' => 'STATUS_SCHEDULED', 'home_score' => 0, 'away_score' => 3, 'neutral_site' => false]);
    $next = ObservedCfbGameFixture::observe($next, '2026-09-01T18:00:00Z');
    $next->update(['status' => 'STATUS_FINAL']);
    $candidate = $service->build();
    $before = cfbAckRows();
    $dispatcher = Model::getEventDispatcher();
    $sqlDispatcher = $connection->getEventDispatcher();
    Model::setEventDispatcher(clone $dispatcher);
    $connection->setEventDispatcher(clone $sqlDispatcher);
    $hits = 0;
    if (in_array($fault, ['history_slot', 'initialization_slot', 'retired_facts'], true)) {
        Team::updating(function (Team $team) use ($fault, $other, $oldHistory, $oldInitialization, $connection, &$hits): void {
            if ((int) $team->id !== (int) $other->id) {
                return;
            }
            $hits++;
            $table = $fault === 'initialization_slot' ? 'cfb_elo_season_initializations' : 'cfb_elo_ratings';
            $id = $fault === 'initialization_slot' ? $oldInitialization->id : $oldHistory->id;
            $values = $fault === 'retired_facts' ? ['elo_rating' => (float) $oldHistory->elo_rating + 100] : ['active_slot' => 1];
            if ($connection->table($table)->where('id', $id)->update($values) !== 1) {
                throw new RuntimeException('Synthetic retired-cohort fault did not execute.');
            }
        });
    } elseif ($fault === 'candidate_status') {
        $connection->getEventDispatcher()->listen(QueryExecuted::class,
            function ($event) use ($connection, $oldCandidate, $candidate, &$hits): void {
                $bindings = $event->bindings;
                if ($event->connection === $connection && str_starts_with(strtolower($event->sql), 'update ')
                    && str_contains($event->sql, 'cfb_elo_rebuilds') && ($bindings[0] ?? null) === 'active'
                    && (int) ($bindings[2] ?? 0) === (int) $candidate['id'] && ($bindings[3] ?? null) === 'candidate') {
                    $hits++;
                    if ($connection->table('cfb_elo_rebuilds')->where('id', $oldCandidate['id'])->update(['status' => 'active']) !== 1) {
                        throw new RuntimeException('Synthetic superseded-candidate fault did not execute.');
                    }
                }
            });
    }
    $error = null;
    $result = null;
    try {
        try {
            $result = $service->activate($candidate['id']);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
        $after = cfbAckRows();
        fwrite(STDERR, json_encode(['case' => 'retirement_'.$fault, 'hits' => $hits,
            'exception' => $error === null ? null : $error::class, 'result' => $result, 'before' => $before, 'after' => $after,
            'depth' => $connection->transactionLevel(), 'physical' => $pdo->inTransaction()], JSON_THROW_ON_ERROR).PHP_EOL);
        if ($fault === 'none') {
            expect($hits)->toBe(0);
            expect($error)->toBeNull();
            expect($result['status'])->toBe('active');
            expect($connection->table('cfb_elo_ratings')->where('id', $oldHistory->id)->value('active_slot'))->toBeNull();
            expect((float) $connection->table('cfb_elo_ratings')->where('id', $oldHistory->id)->value('elo_rating'))->toBe((float) $oldHistory->elo_rating);
            expect($connection->table('cfb_elo_rebuilds')->where('id', $oldCandidate['id'])->value('status'))->toBe('superseded');
        } else {
            expect($hits)->toBe(1);
            expect($error)->toBeInstanceOf(EloAdmissionRefused::class);
            expect($after)->toBe($before);
        }
        expect($connection->transactionLevel())->toBe(0);
        expect($pdo->inTransaction())->toBeFalse();
        expect($connection->getPdo())->toBe($pdo);
    } finally {
        Model::setEventDispatcher($dispatcher);
        $connection->setEventDispatcher($sqlDispatcher);
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }
})->with(['history_slot', 'initialization_slot', 'retired_facts', 'candidate_status', 'none']);

it('refuses an oversized stored candidate before admitting its JSON bodies for activation', function (): void {
    cfbAckGame();
    $connection = DB::connection();
    $service = app(EloRebuildService::class);
    $candidate = $service->build();
    $row = $connection->table('cfb_elo_rebuilds')->where('id', $candidate['id'])->sole();
    $payload = json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR);
    $payload['synthetic_oversized_padding'] = str_repeat('x', 33554432);
    $connection->table('cfb_elo_rebuilds')->where('id', $candidate['id'])->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
    unset($payload, $row);
    $before = [Team::query()->orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all(),
        $connection->table('cfb_elo_ratings')->count(), $connection->table('cfb_elo_season_initializations')->count(),
        $connection->table('cfb_elo_rebuilds')->where('id', $candidate['id'])->value('status')];
    $error = null;
    $pdo = $connection->getPdo();
    $previousStatementClass = $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
    $trace = (object) ['largest' => 0, 'rows' => 0];
    try {
        if (! $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CfbCandidateFetchStatement::class, [$trace]])) {
            throw new RuntimeException('Synthetic candidate PDO statement trace was refused.');
        }
        try {
            $service->activate($candidate['id']);
        } catch (EloAdmissionRefused $caught) {
            $error = $caught;
        }
    } finally {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $previousStatementClass);
    }
    fwrite(STDERR, json_encode(['case' => 'oversized_candidate', 'actual_largest_candidate_body' => $trace->largest,
        'actual_candidate_rows' => $trace->rows, 'exception' => $error === null ? null : $error::class,
        'depth' => $connection->transactionLevel(), 'physical' => $connection->getPdo()->inTransaction()], JSON_THROW_ON_ERROR).PHP_EOL);
    expect($error)->toBeInstanceOf(EloAdmissionRefused::class);
    expect($error->reason)->toBe('cfb_rebuild_candidate_byte_budget');
    expect($trace->rows)->toBeGreaterThan(0);
    expect($trace->largest)->toBe(0);
    expect([Team::query()->orderBy('id')->get()->map(fn ($row) => $row->getAttributes())->all(),
        $connection->table('cfb_elo_ratings')->count(), $connection->table('cfb_elo_season_initializations')->count(),
        $connection->table('cfb_elo_rebuilds')->where('id', $candidate['id'])->value('status')])->toBe($before);
    expect($connection->transactionLevel())->toBe(0);
    expect($connection->getPdo()->inTransaction())->toBeFalse();
});

it('rejects a balanced stored candidate rewrite instead of treating its unchanged source digest as formula proof', function (bool $tamper): void {
    $game = cfbAckGame();
    $connection = DB::connection();
    $service = app(EloRebuildService::class);
    $candidate = $service->build();
    if ($tamper) {
        $payload = json_decode($connection->table('cfb_elo_rebuilds')->where('id', $candidate['id'])->value('payload'), true, 64, JSON_THROW_ON_ERROR);
        foreach ($payload['rows'] as &$row) {
            $change = (int) $row['team_id'] === (int) $game->home_team_id ? 100 : -100;
            $row['elo_change'] = $change;
            $row['elo_rating'] = $row['elo_before'] + $change;
            $payload['ratings'][$row['team_id']] = $row['elo_rating'];
        }
        unset($row);
        $connection->table('cfb_elo_rebuilds')->where('id', $candidate['id'])->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
    }
    $before = cfbAckRows();
    $error = null;
    $result = null;
    try {
        $result = $service->activate($candidate['id']);
    } catch (EloAdmissionRefused $caught) {
        $error = $caught;
    }
    $after = cfbAckRows();
    fwrite(STDERR, json_encode(['case' => 'balanced_candidate_'.($tamper ? 'tampered' : 'unchanged'),
        'exception' => $error === null ? null : $error::class, 'result' => $result, 'before' => $before, 'after' => $after,
        'depth' => $connection->transactionLevel(), 'physical' => $connection->getPdo()->inTransaction()], JSON_THROW_ON_ERROR).PHP_EOL);
    if ($tamper) {
        expect($error)->toBeInstanceOf(EloAdmissionRefused::class);
        expect($error->reason)->toBe('cfb_rebuild_candidate_plan_changed');
        expect($after)->toBe($before);
    } else {
        expect($error)->toBeNull();
        expect($result['status'])->toBe('active');
        $expected = app(CalculateElo::class)->calculateFromRatings($game, 1500, 1500);
        expect((float) Team::findOrFail($game->home_team_id)->elo_rating)->toBe((float) $expected['home_new_elo']);
        expect((float) Team::findOrFail($game->away_team_id)->elo_rating)->toBe((float) $expected['away_new_elo']);
    }
    expect($connection->transactionLevel())->toBe(0);
    expect($connection->getPdo()->inTransaction())->toBeFalse();
})->with([true, false]);
