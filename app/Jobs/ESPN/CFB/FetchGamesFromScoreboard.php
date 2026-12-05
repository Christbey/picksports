<?php

namespace App\Jobs\ESPN\CFB;

use App\Actions\ESPN\CFB\SyncGamesFromScoreboard;
use App\Services\ESPN\CFB\EspnService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class FetchGamesFromScoreboard implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 3600;

    public bool $scheduleDiscovery = false;

    public function __construct(
        public string $date,
        bool $scheduleDiscovery = false,
    ) {
        $this->scheduleDiscovery = $scheduleDiscovery;
    }

    public function uniqueId(): string
    {
        return $this->date;
    }

    public function handle(): void
    {
        $service = new EspnService;
        $action = new SyncGamesFromScoreboard($service);
        if ($this->scheduleDiscovery) {
            $action = $action->forScheduleDiscovery();
        }

        $count = $action->execute($this->date);

        Log::info("CFB: Synced {$count} games from ESPN scoreboard for date {$this->date}");
    }
}
