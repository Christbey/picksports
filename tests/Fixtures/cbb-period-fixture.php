<?php

use App\Models\CBB\Game;
use App\Models\CBB\Team;
use App\Services\CBB\Data\CbbOfficialPeriodCorrection;
use App\Services\CBB\Data\CbbOfficialTeamTotals;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

function cbbPeriodSyntheticHtml(array $changes = []): string
{
    $stripe = ['gid' => '401928625', 'uid' => 's:40~l:41~e:401928625', 'dt' => '2026-12-01T01:00Z', 'nm' => 'basketball', 'lgId' => '41', 'statusState' => 'post', 'config' => ['maxPeriods' => 2], 'tms' => [
        ['id' => '2815', 'isHome' => false, 'score' => '84', 'linescores' => [['displayValue' => '33'], ['displayValue' => '51']]],
        ['id' => '2623', 'isHome' => true, 'score' => '61', 'linescores' => [['displayValue' => '30'], ['displayValue' => '31']]],
    ]];
    $stripe = array_replace_recursive($stripe, $changes);
    $package = ['gmStrp' => $stripe, 'gmInfo' => ['attnd' => 2267, 'dtTm' => '2026-12-01T01:00Z', 'loc' => 'Great Southern Bank Arena', 'locAddr' => ['city' => 'Springfield', 'state' => 'MO']]];

    return "<script>window['__espnfitt__']=".json_encode(['page' => ['content' => ['gamepackage' => $package]]], JSON_THROW_ON_ERROR).';</script>';
}

function cbbPeriodSeedFixture(object $fixture, ?array $awayPeriods = null): void
{
    Storage::fake('cbb-period-test');
    config()->set('filesystems.disks.cbb-period-test.visibility', 'private');
    config()->set('filesystems.disks.cbb-period-test.driver', 'local');
    config()->set('cbb_official_sources.disk', 'cbb-period-test');
    $fixture->pdf = "%PDF-1.7\nsynthetic reviewed primary fixture";
    config()->set('cbb_official_sources.team_totals.401928625.primary.sha256', hash('sha256', $fixture->pdf));
    config()->set('cbb_official_sources.team_totals.401928625.primary.bytes', strlen($fixture->pdf));
    config()->set('cbb_period_corrections.401928625.final_period_authority.primary.sha256', hash('sha256', $fixture->pdf));
    config()->set('cbb_period_corrections.401928625.final_period_authority.primary.bytes', strlen($fixture->pdf));
    $fixture->html = cbbPeriodSyntheticHtml();
    config()->set('cbb_period_corrections.401928625.original_observation.sha256', hash('sha256', $fixture->html));
    config()->set('cbb_period_corrections.401928625.original_observation.bytes', strlen($fixture->html));
    Team::factory()->create(['id' => 176, 'espn_id' => '2623']);
    Team::factory()->create(['id' => 373, 'espn_id' => '2815']);
    $fixture->game = Game::factory()->create(['id' => 7959, 'espn_event_id' => '401928625', 'season' => 2027, 'home_team_id' => 176, 'away_team_id' => 373, 'game_date' => '2026-12-01', 'game_time' => '01:00:00', 'status' => 'STATUS_FINAL', 'period' => 2, 'home_score' => 61, 'away_score' => 84, 'home_linescores' => [['displayValue' => '30'], ['displayValue' => '31']], 'away_linescores' => $awayPeriods ?? [['displayValue' => '33'], ['displayValue' => '51']], 'venue_name' => 'Great Southern Bank Arena', 'venue_city' => 'Springfield', 'venue_state' => 'MO', 'neutral_site' => false, 'details_status' => 'failed']);
    $fixture->totals = app(CbbOfficialTeamTotals::class);
    $inspect = $fixture->totals->inspect($fixture->game, $fixture->pdf);
    $fixture->totals->apply($fixture->game, $fixture->pdf, $inspect['fingerprint'], 'cbb7959-primary-team-totals-20261207');
    $fixture->correction = app(CbbOfficialPeriodCorrection::class);
    $fixture->applyPeriod = function () use ($fixture): array {
        $plan = $fixture->correction->inspect($fixture->game->fresh(), $fixture->html);

        return $fixture->correction->apply($fixture->game->fresh(), $fixture->html, $plan['fingerprint'], config('cbb_period_corrections.401928625.review_reference'));
    };
    Http::preventStrayRequests();
}
