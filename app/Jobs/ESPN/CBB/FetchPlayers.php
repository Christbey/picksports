<?php

namespace App\Jobs\ESPN\CBB;

use App\Actions\ESPN\CBB\SyncPlayers;
use App\Jobs\ESPN\BulkEspnJob;
use App\Models\CBB\Team;
use App\Services\ESPN\CBB\EspnService;
use Illuminate\Support\Facades\Log;

class FetchPlayers extends BulkEspnJob
{
    public function __construct(
        public ?string $teamEspnId = null
    ) {
        parent::__construct();
    }

    public function handle(): void
    {
        $service = new EspnService;
        $action = new SyncPlayers($service);

        if ($this->teamEspnId) {
            $count = $action->execute($this->teamEspnId);
            Log::info("CBB: Synced {$count} players for team {$this->teamEspnId} from ESPN");
        } else {
            $dispatched = 0;
            Team::query()->select(['id', 'espn_id'])->chunkById(100, function ($teams) use (&$dispatched): void {
                foreach ($teams as $team) {
                    if (preg_match('/\A[1-9][0-9]*\z/', (string) $team->espn_id) !== 1) {
                        continue;
                    }
                    self::dispatch((string) $team->espn_id)->onConnection($this->connection)->onQueue($this->queue ?? 'sync');
                    $dispatched++;
                }
            });
            Log::info("CBB: Dispatched player sync jobs for {$dispatched} teams");
        }
    }
}
