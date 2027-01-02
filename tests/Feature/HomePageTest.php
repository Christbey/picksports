<?php

use App\Jobs\RefreshHomePerformance;
use App\Services\HomePerformanceSnapshot;
use App\Services\PerformanceStatistics;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

test('home page presents measured performance without synthetic fallback data', function () {
    $zeroOverall = [
        'total_predictions' => 0,
        'winner_accuracy' => 0,
        'avg_spread_error' => 0,
        'avg_total_error' => 0,
        'win_record' => '0-0',
    ];
    $zeroRoi = [
        'total_bets' => 0,
        'total_wins' => 0,
        'total_losses' => 0,
        'total_wagered' => 0,
        'total_profit' => 0,
        'roi_percentage' => 0,
        'win_percentage' => 0,
        'verified' => true,
        'methodology' => 'settled_pregame_bet_decisions',
    ];

    $performance = Mockery::mock(PerformanceStatistics::class);
    $performance->shouldReceive('getOverallStats')->once()->andReturn($zeroOverall);
    $performance->shouldReceive('getRecentPerformance')->once()->andReturn([
        'overall' => $zeroOverall,
        'by_sport' => [],
        'roi' => $zeroRoi,
    ]);
    $performance->shouldReceive('calculateROI')->once()->andReturn($zeroRoi);
    app()->instance(PerformanceStatistics::class, $performance);

    $this->withoutVite();
    app()->call([new RefreshHomePerformance, 'handle']);

    $this->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Welcome')
            ->where('performance.overall.total_predictions', 0)
            ->where('performance.overall.win_record', '0-0')
            ->where('performance.recent.overall.total_predictions', 0)
            ->where('performance.roi.total_bets', 0)
        );

    $this->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Welcome')
            ->where('performance.overall', $zeroOverall)
            ->where('performance.recent.roi', $zeroRoi)
            ->where('performance.roi', $zeroRoi)
        );
});

it('serves an unavailable state without building or dispatching on a miss', function () {
    $this->withoutVite();
    Queue::fake();
    $this->mock(PerformanceStatistics::class)->shouldNotReceive('getOverallStats', 'getRecentPerformance', 'calculateROI');
    foreach ([null, ['overall' => [], 'roi' => ['verified' => false]]] as $value) {
        Cache::put(HomePerformanceSnapshot::KEY, $value);
        $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('performance', null)->where('performanceAsOf', null));
    }
    Queue::assertNothingPushed();
});

it('retains the verified snapshot across midnight, job failure and invalid replacement', function () {
    $this->withoutVite();
    $this->travelTo(now()->endOfDay()->subMinute());
    $service = app(HomePerformanceSnapshot::class);
    $service->refresh(new PerformanceStatistics);
    $good = $service->latest();
    expect($good)->not->toBeNull();
    $this->travel(10)->minutes();

    $failure = Mockery::mock(PerformanceStatistics::class);
    $failure->shouldReceive('getOverallStats')->once()->andThrow(new RuntimeException('interrupted'));
    expect(fn () => $service->refresh($failure))->toThrow(RuntimeException::class, 'interrupted');
    $invalid = Mockery::mock(PerformanceStatistics::class);
    $invalid->shouldReceive('getOverallStats')->andReturn($good['overall']);
    $invalid->shouldReceive('getRecentPerformance')->andReturn($good['recent']);
    $invalid->shouldReceive('calculateROI')->andReturn(['verified' => false] + $good['roi']);
    expect(fn () => $service->refresh($invalid))->toThrow(UnexpectedValueException::class);
    expect($service->latest())->toBe($good);
    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->where('performance.overall', $good['overall'])
        ->where('performanceAsOf', gmdate('M j, Y g:i A', $good['as_of']).' UTC'));
    $service->refresh(new PerformanceStatistics);
    expect($service->latest()['as_of'])->toBeGreaterThan($good['as_of']);
});

it('skips concurrent and late duplicate work and rejects a lost lease', function () {
    $service = app(HomePerformanceSnapshot::class);
    $other = Cache::lock(HomePerformanceSnapshot::KEY.':refresh', 300);
    expect($other->get())->toBeTrue();
    $unused = Mockery::mock(PerformanceStatistics::class);
    $unused->shouldNotReceive('getOverallStats', 'getRecentPerformance', 'calculateROI');
    $service->refresh($unused);
    expect($service->latest())->toBeNull()->and($other->isOwnedByCurrentProcess())->toBeTrue();
    $other->release();
    $service->refresh(new PerformanceStatistics);
    $service->refresh($unused);
    $good = $service->latest();
    $this->travel(6)->minutes();
    $slow = Mockery::mock(PerformanceStatistics::class);
    $slow->shouldReceive('getOverallStats')->andReturn($good['overall']);
    $slow->shouldReceive('getRecentPerformance')->andReturn($good['recent']);
    $slow->shouldReceive('calculateROI')->andReturnUsing(function () use ($other, $good) {
        $this->travel(6)->minutes();
        expect($other->get())->toBeTrue();

        return $good['roi'];
    });
    expect(fn () => $service->refresh($slow))->toThrow(UnexpectedValueException::class);
    expect($service->latest())->toBe($good)->and($other->isOwnedByCurrentProcess())->toBeTrue();
});

it('refreshes independently of the sports queue and skips late legacy jobs', function () {
    Queue::fake();
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'home:refresh-performance'));
    expect($events)->toHaveCount(1);
    $event = $events->first();
    expect($event->expression)->toBe('*/5 * * * *')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->runInBackground)->toBeTrue();

    $this->artisan('home:refresh-performance')->assertSuccessful();
    expect(app(HomePerformanceSnapshot::class)->latest())->not->toBeNull();
    app()->instance(PerformanceStatistics::class, Mockery::mock(PerformanceStatistics::class));
    $this->artisan('home:refresh-performance')->assertSuccessful();
    app()->call([new RefreshHomePerformance, 'handle']);
    Queue::assertNothingPushed();
});
