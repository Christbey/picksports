<?php

namespace Tests\Integration\MySql;

use App\Application\Predictions\Data\CalculationReleaseData;
use App\Application\Predictions\Data\EventInputSnapshotData;
use App\Application\Predictions\Data\PredictionMarketOutput;
use App\Application\Predictions\Data\PredictionOutput;
use App\Contracts\Predictions\EventInputSnapshotBuilder;
use App\Contracts\Predictions\SportCalculator;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Models\CanonicalPrediction;
use App\Models\PredictionPublicationEffect;
use App\Models\SportEvent;
use App\Services\Predictions\CalculationReleaseManager;
use App\Services\Predictions\PredictionLifecycleOrchestrator;
use App\Services\Predictions\PredictionPublisher;
use App\Services\Predictions\PublicationEffectDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PublicationSnapshotConcurrencyTest extends TestCase
{
    private string $directory;

    /** @var list<Process> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->directory = sys_get_temp_dir().'/picksports-publication-snapshot-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(0, 9);
            }
        }
        if (isset($this->directory)) {
            File::deleteDirectory($this->directory);
        }
        parent::tearDown();
    }

    public function test_a_prior_consistent_snapshot_cannot_hide_a_newer_publication(): void
    {
        [$older, $newer] = $this->drafts();
        $this->runSnapshotRace($older, $newer, 'newer');
        $this->assertTrue(CanonicalPrediction::query()->where('publication_state', 'published')->sole()->is($newer));
        $this->assertSame('draft', $older->fresh()->publication_state);
    }

    public function test_a_prior_consistent_snapshot_cannot_hide_a_rescheduled_kickoff(): void
    {
        [$older, $newer] = $this->drafts();
        $this->runSnapshotRace($older, $newer, 'reschedule');
        $this->assertSame(0, CanonicalPrediction::query()->whereNotNull('published_at')->count());
        $this->assertTrue($older->sportEvent->fresh()->starts_at->isPast());
    }

    public function test_publication_holds_the_release_against_peer_invalidation_until_commit(): void
    {
        [$prediction] = $this->drafts();
        $release = $prediction->calculationRun->release;
        $peer = $this->releasePeer();
        $peerRelease = CalculationRelease::on($peer->getName())->findOrFail($release->id);
        $dispatcher = SportEvent::getEventDispatcher();
        SportEvent::setEventDispatcher(clone $dispatcher);
        $blocked = null;
        $calls = 0;
        SportEvent::retrieved(function (SportEvent $event) use ($prediction, $peerRelease, &$blocked, &$calls): void {
            if ($event->id !== $prediction->sport_event_id || $calls !== 0) {
                return;
            }
            $calls++;
            try {
                app(CalculationReleaseManager::class)->invalidate($peerRelease, 'Synthetic concurrent invalidation');
            } catch (\PDOException $error) {
                $blocked = $error;
            }
        });
        try {
            app(PredictionPublisher::class)->publish($prediction);
            $this->assertSame(1, $calls);
            $this->assertInstanceOf(\PDOException::class, $blocked);
            $this->assertSame(1205, (int) ($blocked->errorInfo[1] ?? 0));
            $this->assertSame('published', $prediction->fresh()->publication_state);
            $this->assertSame('approved', $release->fresh()->status);
            $this->assertSame(0, $peer->transactionLevel());
            $this->assertFalse($peer->getPdo()->inTransaction());
            app(CalculationReleaseManager::class)->invalidate($peerRelease, 'Same peer after publication commit');
            $this->assertSame('invalidated', $release->fresh()->status);
        } finally {
            SportEvent::setEventDispatcher($dispatcher);
            DB::purge($peer->getName());
        }
    }

    public function test_publication_sees_peer_invalidation_despite_an_inherited_approved_snapshot(): void
    {
        [$prediction] = $this->drafts();
        $release = $prediction->calculationRun->release;
        $peer = $this->releasePeer();
        $peerRelease = CalculationRelease::on($peer->getName())->findOrFail($release->id);
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::beginTransaction();
        try {
            $before = $prediction->fresh()->getAttributes();
            $this->assertSame('approved', DB::table('calculation_releases')->where('id', $release->id)->value('status'));
            app(CalculationReleaseManager::class)->invalidate($peerRelease, 'Synthetic committed peer invalidation');
            $this->assertSame('approved', DB::table('calculation_releases')->where('id', $release->id)->value('status'));
            $refused = false;
            try {
                app(PredictionPublisher::class)->publish($prediction);
            } catch (PredictionLifecycleException $error) {
                $refused = str_contains($error->getMessage(), 'non-invalidated matching calculation release');
            }
            $this->assertTrue($refused);
            $this->assertSame($before, $prediction->fresh()->getAttributes());
            $this->assertSame(0, PredictionPublicationEffect::count());
        } finally {
            DB::rollBack();
            DB::purge($peer->getName());
        }
        $this->assertSame('invalidated', $release->fresh()->status);
        $this->assertSame('draft', $prediction->fresh()->publication_state);
    }

    public function test_effect_admission_locks_the_release_before_the_event_and_releases_it_after_rollback(): void
    {
        [$prediction, $effect] = $this->queuedNarrative();
        $release = $prediction->calculationRun->release;
        $peer = $this->releasePeer();
        $peerRelease = CalculationRelease::on($peer->getName())->findOrFail($release->id);
        $dispatcher = SportEvent::getEventDispatcher();
        SportEvent::setEventDispatcher(clone $dispatcher);
        $blocked = null;
        $calls = 0;
        SportEvent::retrieved(function (SportEvent $event) use ($prediction, $peerRelease, &$blocked, &$calls): void {
            if ($event->id !== $prediction->sport_event_id) {
                return;
            }
            $calls++;
            try {
                app(CalculationReleaseManager::class)->invalidate($peerRelease, 'Synthetic effect peer invalidation');
            } catch (\PDOException $error) {
                $blocked = $error;
            }
            throw new \RuntimeException('Synthetic stop before handler admission');
        });
        try {
            $stopped = false;
            try {
                app(PublicationEffectDelivery::class)->process($effect->id, $effect->owner_token);
            } catch (\RuntimeException $error) {
                $stopped = $error->getMessage() === 'Synthetic stop before handler admission';
            }
            $this->assertTrue($stopped);
            $this->assertSame(1, $calls);
            $this->assertInstanceOf(\PDOException::class, $blocked);
            $this->assertSame(1205, (int) ($blocked->errorInfo[1] ?? 0));
            $this->assertSame('queued', $effect->fresh()->state);
            $this->assertSame('approved', $release->fresh()->status);
            $this->assertSame(0, DB::connection()->transactionLevel());
            app(CalculationReleaseManager::class)->invalidate($peerRelease, 'Effect peer succeeds after rollback');
            $this->assertSame('invalidated', $release->fresh()->status);
        } finally {
            SportEvent::setEventDispatcher($dispatcher);
            DB::purge($peer->getName());
        }
    }

    public function test_effect_admission_reads_committed_invalidation_behind_an_inherited_snapshot(): void
    {
        [$prediction, $effect] = $this->queuedNarrative();
        $release = $prediction->calculationRun->release;
        $peer = $this->releasePeer();
        $peerRelease = CalculationRelease::on($peer->getName())->findOrFail($release->id);
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::beginTransaction();
        try {
            $this->assertSame('approved', DB::table('calculation_releases')->where('id', $release->id)->value('status'));
            app(CalculationReleaseManager::class)->invalidate($peerRelease, 'Effect peer committed invalidation');
            $this->assertSame('approved', DB::table('calculation_releases')->where('id', $release->id)->value('status'));
            app(PublicationEffectDelivery::class)->process($effect->id, $effect->owner_token);
            $this->assertSame('cancelled', $effect->fresh()->state);
            $this->assertSame('calculation_release_unavailable', $effect->fresh()->reason_code);
            DB::commit();
            $this->assertSame('invalidated', $release->fresh()->status);
            $this->assertSame('published', $prediction->fresh()->publication_state);
        } finally {
            while (DB::connection()->transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::purge($peer->getName());
        }
    }

    private function queuedNarrative(): array
    {
        Http::preventStrayRequests();
        Queue::fake();
        config(['prediction_lifecycle.canonical_pipeline.nba' => true, 'prediction_lifecycle.canonical_reads.nba' => true,
            'game_analysis.publisher_enabled' => false]);
        [$prediction] = $this->drafts();
        app(PredictionPublisher::class)->publish($prediction);
        $effect = PredictionPublicationEffect::where('canonical_prediction_id', $prediction->id)->where('effect', 'narrative')->sole();
        $this->assertSame('queued', $effect->state);

        return [$prediction, $effect];
    }

    private function releasePeer(): Connection
    {
        $configuration = DB::connection()->getConfig();
        unset($configuration['name']);
        config()->set('database.connections.publication_release_peer', $configuration);
        $peer = DB::connection('publication_release_peer');
        $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $sql = 'SELECT @@server_uuid AS server_uuid, DATABASE() AS database_name, CONNECTION_ID() AS session_id';
        $owner = DB::selectOne($sql);
        $other = $peer->selectOne($sql);
        $this->assertSame($owner->server_uuid, $other->server_uuid);
        $this->assertSame($owner->database_name, $other->database_name);
        $this->assertNotSame($owner->session_id, $other->session_id);
        $this->assertNotSame(DB::connection()->getPdo(), $peer->getPdo());

        return $peer;
    }

    /** @return array{CanonicalPrediction, CanonicalPrediction} */
    private function drafts(): array
    {
        $captured = CarbonImmutable::now()->startOfSecond();
        $event = SportEvent::factory()->create(['sport' => 'nba', 'starts_at' => $captured->addHours(4)]);
        CalculationRelease::factory()->approved()->create(['sport' => 'nba', 'phase' => 'pregame']);
        $builder = new class($captured) implements EventInputSnapshotBuilder
        {
            public int $revision = 1;

            public function __construct(private readonly CarbonImmutable $captured) {}

            public function build(SportEvent $event, CalculationReleaseData $release): EventInputSnapshotData
            {
                return new EventInputSnapshotData(schemaVersion: $release->inputSchemaVersion,
                    inputs: ['revision' => $this->revision], capturedAt: $this->captured,
                    cutoffAt: $this->captured, latestSourceAvailableAt: $this->captured, pregameSafetyStatus: 'verified');
            }
        };
        $calculator = new class implements SportCalculator
        {
            public function calculate(EventInputSnapshotData $snapshot, CalculationReleaseData $release): PredictionOutput
            {
                return new PredictionOutput([new PredictionMarketOutput('moneyline', 'home', probability: 0.61)]);
            }
        };
        $orchestrator = app(PredictionLifecycleOrchestrator::class);
        $older = $orchestrator->generate($event, $builder, $calculator);
        $builder->revision = 2;

        return [$older, $orchestrator->generate($event, $builder, $calculator)];
    }

    private function runSnapshotRace(CanonicalPrediction $older, CanonicalPrediction $newer, string $mode): void
    {
        $writer = $this->snapshotWorker($newer, $mode);
        $this->waitSnapshotBarrier('writer-ready', $writer);
        $reader = $this->snapshotWorker($older, 'older');
        $this->waitSnapshotBarrier('snapshot-ready', $reader);
        $snapshot = json_decode(file_get_contents($this->directory.'/snapshot-ready'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(0, $snapshot['transaction_level']);
        file_put_contents($this->directory.'/commit-writer', 'commit');
        $writer->wait();
        $reader->wait();
        $this->assertSame(0, $writer->getExitCode(), $writer->getErrorOutput());
        $this->assertSame(0, $reader->getExitCode(), $reader->getErrorOutput());
        $this->assertSame('refused', json_decode($reader->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status']);
    }

    private function snapshotWorker(CanonicalPrediction $prediction, string $mode): Process
    {
        $connection = config('database.connections.mysql');
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/publication-snapshot-worker.php'), (string) $prediction->id, $this->directory, $mode], base_path(), [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_CONNECTION' => 'mysql', 'DB_URL' => '',
            'DB_HOST' => $connection['host'], 'DB_PORT' => (string) $connection['port'], 'DB_SOCKET' => $connection['unix_socket'],
            'DB_DATABASE' => $connection['database'], 'DB_USERNAME' => $connection['username'], 'DB_PASSWORD' => $connection['password'],
            'PICKSPORTS_TEST_MYSQL_DATABASE' => Env::get('PICKSPORTS_TEST_MYSQL_DATABASE'),
            'PICKSPORTS_TEST_MYSQL_SOCKET' => Env::get('PICKSPORTS_TEST_MYSQL_SOCKET') ?? '',
            'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array',
            'NIGHTWATCH_ENABLED' => 'false', 'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false',
        ]);
        $worker->setTimeout(25);
        $worker->start();
        $this->workers[] = $worker;

        return $worker;
    }

    private function waitSnapshotBarrier(string $file, Process $worker): void
    {
        $deadline = microtime(true) + 10;
        while (! is_file($this->directory.'/'.$file)) {
            $worker->checkTimeout();
            if (! $worker->isRunning() || microtime(true) > $deadline) {
                $this->fail('Publication worker failed at barrier '.$file.' '.$worker->getErrorOutput());
            }
            usleep(20000);
        }
    }
}
