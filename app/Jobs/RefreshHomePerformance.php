<?php

namespace App\Jobs;

use App\Services\HomePerformanceSnapshot;
use App\Services\PerformanceStatistics;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RefreshHomePerformance implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 240;

    public int $uniqueFor = 600;

    public int $tries = 1;

    public function __construct()
    {
        $this->onConnection('redis')->onQueue('sync');
    }

    public function handle(HomePerformanceSnapshot $snapshot, PerformanceStatistics $statistics): void
    {
        $snapshot->refresh($statistics);
    }
}
