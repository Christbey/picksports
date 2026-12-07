<?php

use App\Exceptions\EloAdmissionRefused;
use App\Models\CalculationRelease;
use App\Services\Predictions\CalculationReleaseManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\StandaloneEloTestCase;

uses(StandaloneEloTestCase::class);
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-02T12:00:00Z'));
    config(['app.code_version' => str_repeat('a', 40)]);
    Http::preventStrayRequests();
    Queue::fake();
});
afterEach(fn () => $this->travelBack());

require_once __DIR__.'/../../Fixtures/cfb_prospective_producer.php';

/** Compare JSON objects strictly while preserving scalar types and list order. */
function canonicalDetailsReceiptValue(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }
    if (! array_is_list($value)) {
        ksort($value, SORT_STRING);
    }

    return array_map(canonicalDetailsReceiptValue(...), $value);
}

it('preserves the exact first observation receipt on repeated genuine identical summary polls', function (): void {
    [$game, , $payload, $receipt] = detailsReceiptFixture();
    $raw = $game->getRawOriginal('kickoff_observation');
    $this->travelTo(now()->addHour());
    $fetches = 0;
    $action = detailsReceiptAction($payload, fetches: $fetches);
    expect($action->execute('901')['game_updated'])->toBeTrue();
    expect($game->fresh()->getRawOriginal('kickoff_observation'))->toBe($raw)
        ->and(canonicalDetailsReceiptValue($game->fresh()->kickoff_observation))->toBe(canonicalDetailsReceiptValue($receipt));
    $this->travelTo(now()->addHour());
    $action->execute('901');
    expect($game->fresh()->getRawOriginal('kickoff_observation'))->toBe($raw)->and($fetches)->toBe(2);
});

it('records a changed genuine summary once and conserves its acquisition time on the next identical poll', function (): void {
    [$game, , $payload, $receipt] = detailsReceiptFixture();
    $payload['header']['competitions'][0]['competitors'][0]['score'] = '30';
    $this->travelTo(now()->addHour());
    $action = detailsReceiptAction($payload);
    $action->execute('901');
    $changed = $game->fresh()->kickoff_observation;
    expect($changed['version'])->toBe(2)->and($changed['facts']['home_score'])->toBe(30)
        ->and($changed['receipt_hash'])->not->toBe($receipt['receipt_hash'])
        ->and($changed['first_observed_at_utc'])->toBe(now()->utc()->format('Y-m-d\TH:i:s.u\Z'));
    $raw = $game->fresh()->getRawOriginal('kickoff_observation');
    $this->travelTo(now()->addHour());
    $action->execute('901');
    expect($game->fresh()->getRawOriginal('kickoff_observation'))->toBe($raw);
});

it('refuses revoked release authority before spending a summary request', function (): void {
    [$game, $event, $payload, , $release] = detailsReceiptFixture();
    app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic authority revoked before fetch.');
    $before = $game->fresh()->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    $fetches = 0;
    $action = detailsReceiptAction($payload, fetches: $fetches);
    expect(fn () => $action->execute('901'))->toThrow(EloAdmissionRefused::class);
    expect($fetches)->toBe(0)->and($game->fresh()->getAttributes())->toBe($before)
        ->and($event->fresh()->getAttributes())->toBe($eventBefore);
});

it('rechecks actual release authority after provider work before any game or canonical event write', function (): void {
    [$game, $event, $payload, , $release] = detailsReceiptFixture();
    $before = $game->fresh()->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    $fetches = 0;
    $action = detailsReceiptAction($payload, fn () => app(CalculationReleaseManager::class)->invalidate($release, 'Synthetic concurrent revocation during fetch.'), $fetches);
    expect(fn () => $action->execute('901'))->toThrow(EloAdmissionRefused::class);
    expect($fetches)->toBe(1)->and($game->fresh()->getAttributes())->toBe($before)
        ->and($event->fresh()->getAttributes())->toBe($eventBefore)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});

it('refuses current team provider identity changes during fetch without replacing either business row', function (): void {
    [$game, $event, $payload] = detailsReceiptFixture();
    $before = $game->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    $fetches = 0;
    $action = detailsReceiptAction($payload, fn () => DB::table('cfb_teams')->where('id', $game->home_team_id)->update(['espn_id' => '103']), $fetches);
    expect(fn () => $action->execute('901'))->toThrow(EloAdmissionRefused::class);
    expect($fetches)->toBe(1)->and($game->fresh()->getAttributes())->toBe($before)
        ->and($event->fresh()->getAttributes())->toBe($eventBefore);
});

it('rolls back a summary whose actual participants conflict with the current fenced teams', function (): void {
    [$game, $event, $payload] = detailsReceiptFixture();
    $before = $game->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    $payload['header']['competitions'][0]['competitors'][0]['team']['id'] = '999';
    expect(fn () => detailsReceiptAction($payload)->execute('901'))->toThrow(EloAdmissionRefused::class);
    expect($game->fresh()->getAttributes())->toBe($before)->and($event->fresh()->getAttributes())->toBe($eventBefore);
});

it('refuses mismatched existing receipt carriers rather than silently repairing unreviewed history', function (): void {
    [$game, $event, $payload] = detailsReceiptFixture();
    DB::table('cfb_games')->where('id', $game->id)->update(['game_time' => '19:00:00']);
    $before = $game->fresh()->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    expect(fn () => detailsReceiptAction($payload)->execute('901'))
        ->toThrow(EloAdmissionRefused::class, 'cfb_clock_producer_existing_carriers_require_reconciliation');
    expect($game->fresh()->getAttributes())->toBe($before)->and($event->fresh()->getAttributes())->toBe($eventBefore);
});

it('checks the raw final receipt after event synchronization and rolls back callback substitution', function (): void {
    [$game, $event, $payload] = detailsReceiptFixture();
    $before = $game->getAttributes();
    $eventBefore = $event->fresh()->getAttributes();
    $pdo = DB::connection()->getPdo();
    $substituted = false;
    DB::listen(function ($query) use ($pdo, $game, &$substituted): void {
        if ($substituted || ! preg_match('/^update ["`]?cfb_games/i', $query->sql)) {
            return;
        }
        foreach ($query->bindings as $binding) {
            $value = is_string($binding) && str_starts_with($binding, '{') ? json_decode($binding, true) : null;
            if (is_array($value) && ($value['version'] ?? null) === 2) {
                $substituted = true;
                $statement = $pdo->prepare('UPDATE cfb_games SET kickoff_observation = ? WHERE id = ?');
                $statement->execute([json_encode(['corrupt' => true], JSON_THROW_ON_ERROR), $game->id]);
                break;
            }
        }
    });
    expect(fn () => detailsReceiptAction($payload)->execute('901'))
        ->toThrow(EloAdmissionRefused::class, 'cfb_clock_producer_final_receipt_changed');
    expect($substituted)->toBeTrue()->and($game->fresh()->getAttributes())->toBe($before)
        ->and($event->fresh()->getAttributes())->toBe($eventBefore);
});

it('preserves ordinary v1 summary behavior without creating or approving a release', function (): void {
    [$game, , $payload, $receipt] = detailsReceiptFixture(false);
    expect(CalculationRelease::count())->toBe(0);
    $action = detailsReceiptAction($payload);
    expect($action->execute('901')['game_updated'])->toBeTrue()
        ->and(canonicalDetailsReceiptValue($game->fresh()->kickoff_observation))->toBe(canonicalDetailsReceiptValue($receipt))
        ->and(CalculationRelease::count())->toBe(0)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});
