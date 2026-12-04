<?php

use App\Actions\CFB\CalculateElo;
use App\Models\CFB\EloRating;
use App\Models\CFB\Game;
use App\Models\CFB\Team;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CfbEloAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('cfb_elo_ratings', function (Blueprint $table) {
            $table->unsignedBigInteger('game_id')->nullable();
            $table->date('date')->nullable();
        });
    }

    public function test_batch_preserves_rating_when_team_changes_home_away_role(): void
    {
        $a = Team::factory()->create(['division' => 'FBS', 'elo_rating' => 1500]);
        $b = Team::factory()->create(['division' => 'FBS', 'elo_rating' => 1500]);
        $c = Team::factory()->create(['division' => 'FBS', 'elo_rating' => 1500]);
        $g1 = Game::factory()->create(['home_team_id' => $a->id, 'away_team_id' => $b->id, 'season' => 2026, 'week' => 1, 'season_type' => 'regular', 'status' => 'STATUS_FINAL', 'game_date' => '2026-09-05', 'home_score' => 42, 'away_score' => 7, 'neutral_site' => false]);
        $g2 = Game::factory()->create(['home_team_id' => $c->id, 'away_team_id' => $a->id, 'season' => 2026, 'week' => 2, 'season_type' => 'regular', 'status' => 'STATUS_FINAL', 'game_date' => '2026-09-12', 'home_score' => 7, 'away_score' => 35, 'neutral_site' => false]);
        $this->artisan('cfb:calculate-elo', ['--season' => 2026])->assertSuccessful();
        $h1 = EloRating::where('game_id', $g1->id)->where('team_id', $a->id)->firstOrFail();
        $h2 = EloRating::where('game_id', $g2->id)->where('team_id', $a->id)->firstOrFail();
        $this->assertEqualsWithDelta((float) $h1->elo_rating, (float) $h2->elo_rating - (float) $h2->elo_change, 0.51, 'Second game must start at first game postgame Elo');
    }

    public function test_partial_history_is_not_treated_as_completed_pair(): void
    {
        $a = Team::factory()->create(['division' => 'FBS', 'elo_rating' => 1500]);
        $b = Team::factory()->create(['division' => 'FBS', 'elo_rating' => 1500]);
        $g = Game::factory()->create(['home_team_id' => $a->id, 'away_team_id' => $b->id, 'season' => 2026, 'week' => 1, 'season_type' => 'regular', 'status' => 'STATUS_FINAL', 'home_score' => 30, 'away_score' => 10]);
        EloRating::create(['team_id' => $a->id, 'game_id' => $g->id, 'season' => 2026, 'week' => 1, 'season_type' => 'regular', 'date' => $g->game_date, 'elo_rating' => 1520, 'elo_change' => 20]);
        $result = app(CalculateElo::class)->execute($g);
        $this->assertFalse($result['skipped'], 'A partial pair must be detected rather than silently treated as complete');
    }
}
