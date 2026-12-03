<?php

namespace App\Services\Predictions;

use App\Exceptions\EloAdmissionRefused;
use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CanonicalPrediction;
use App\Models\PredictionMarket;
use App\Models\SportEvent;
use App\Services\NFL\Predictions\NflPregameReleaseAuthority;
use App\Services\NFL\Predictions\NflPublicationSourceAdmission;
use App\Services\Sports\Elo\EloAdmissionMode;
use App\Services\Sports\Elo\EloSqlClockPolicy;
use App\Services\Sports\Elo\EloWriterProtocol;
use App\Services\Sports\Elo\EloWriteTargetIdentity;
use App\Support\Sports\CanonicalEventStart;
use Illuminate\Support\Facades\DB;

class PredictionPublisher
{
    public function __construct(
        private readonly CanonicalPayloadHasher $hasher,
        private readonly PublicationEffectDelivery $effects,
    ) {}

    public function publish(CanonicalPrediction $prediction): CanonicalPrediction
    {
        if (! $prediction->exists || $prediction->getTable() !== 'predictions' || $prediction->getKeyName() !== 'id'
            || $prediction->getConnection() !== DB::connection()) {
            throw new PredictionLifecycleException('Publication requires its persisted prediction on the primary connection.');
        }
        $connection = DB::connection();
        $query = $connection->table('predictions')->where('id', $prediction->getKey())->limit(2)
            ->select(['sport', 'phase', 'publication_state', 'calculation_run_id']);
        $statement = $connection->getPdo()->prepare($query->toSql());
        $statement->execute($connection->prepareBindings($query->getBindings()));
        $identities = $statement->fetchAll(\PDO::FETCH_OBJ);
        if (count($identities) !== 1) {
            throw new PredictionLifecycleException('Publication prediction is missing.');
        }
        $identity = $identities[0];
        $nfl = $identity->sport === 'nfl' && $identity->phase === 'pregame';
        $checks = $nfl ? new PredictionPersistenceChecks(DB::connection()) : null;
        $managed = app(EloAdmissionMode::class)->managed($identity->sport, $prediction->getConnection());
        if ($managed) {
            app(EloWriterProtocol::class)->requireCapability($identity->sport);
            if ($prediction->getConnection() !== DB::connection()) {
                throw new EloAdmissionRefused('sql_clock_mixed_source_connection', [], []);
            }
            app(EloSqlClockPolicy::class)->assertCurrent($prediction->getConnection(), true);
        }

        $sourceAdmission = $nfl ? app(NflPublicationSourceAdmission::class)->prepare((int) $prediction->id) : null;

        $write = function () use ($prediction, $managed, $identity, $checks, $sourceAdmission): CanonicalPrediction {
            // Release admission precedes Event/Prediction locks, matching the
            // release-first authority order used by current CFB producers.
            $releaseId = DB::table('predictions')->join('calculation_runs', 'calculation_runs.id', '=', 'predictions.calculation_run_id')
                ->where('predictions.id', $prediction->getKey())->value('calculation_runs.calculation_release_id');
            $fence = null;
            if ($checks !== null) {
                $authority = app(NflPregameReleaseAuthority::class);
                $authority->guardContext(DB::connection(), $checks);
                $locked = $authority->lock(DB::connection());
                $authority->admitPublication(DB::connection(), $locked, (int) $releaseId, $identity->publication_state === 'published');
                if ($sourceAdmission !== null) {
                    app(NflPublicationSourceAdmission::class)->admit($sourceAdmission, $checks, DB::connection()->transactionLevel(), $locked);
                }
                $fence = $authority->guardPublication(DB::connection(), $checks, $locked,
                    (int) $releaseId, (int) $prediction->id, $identity->publication_state === 'published');
            }
            $this->assertReleaseAdmitted($releaseId, $identity->sport, $identity->phase);
            if ($checks !== null) {
                // Recovery owns Run before Event; acquire the known run without joining/locking Prediction early.
                $run = DB::table('calculation_runs')->where('id', $identity->calculation_run_id)->lockForUpdate()->first(['calculation_release_id']);
                if ($run === null || (int) $run->calculation_release_id !== (int) $releaseId) {
                    throw new PredictionLifecycleException('NFL publication run identity changed during admission.');
                }
            }
            $eventId = CanonicalPrediction::query()->whereKey($prediction->getKey())->value('sport_event_id');
            $event = SportEvent::query()->lockForUpdate()->findOrFail($eventId);

            $prediction = CanonicalPrediction::query()
                ->with(['calculationRun', 'markets', 'sportEvent'])
                ->lockForUpdate()
                ->findOrFail($prediction->getKey());
            $prediction->setRelation('sportEvent', $event);
            if ($prediction->sport !== $identity->sport || $prediction->phase !== $identity->phase
                || $prediction->publication_state !== $identity->publication_state) {
                throw new PredictionLifecycleException('Publication stored identity changed during admission.');
            }
            if ($fence !== null) {
                $fence->event_id = (int) $event->id;
                $fence->event_start = $event->getRawOriginal('starts_at');
            }
            if ((int) $prediction->calculationRun?->calculation_release_id !== (int) $releaseId) {
                throw new PredictionLifecycleException('Publication calculation release changed during admission.');
            }
            $this->assertReleaseAdmitted($releaseId, $prediction->sport, $prediction->phase);
            $snapshot = $prediction->calculationRun?->inputSnapshot;
            $evidence = data_get($snapshot?->metadata, 'elo_input_admission');
            if ($managed || $evidence !== null) {
                if ($prediction->getConnection() !== DB::connection()) {
                    throw new EloAdmissionRefused('sql_clock_mixed_source_connection', [], []);
                }
                app(EloSqlClockPolicy::class)->assertCurrent($prediction->getConnection());
                if (! is_array($evidence) || ! EloSqlClockPolicy::matchesPortablePolicy(data_get($snapshot?->metadata, 'elo_sql_clock_policy'))
                    || ($evidence['target_fingerprint'] ?? null) !== app(EloWriteTargetIdentity::class)->describe($prediction->getConnection())['fingerprint']) {
                    throw new EloAdmissionRefused('managed_publication_provenance_unqualified', [], []);
                }
            }

            if ($prediction->publication_state === 'published') {
                if ($fence !== null) {
                    $fence->complete = true;
                }
                DB::afterCommit(fn () => $this->effects->wakeUp($prediction->id));

                return $prediction;
            }

            if ($prediction->publication_state !== 'draft') {
                throw new PredictionLifecycleException('Only draft canonical prediction revisions can be published.');
            }

            if ($prediction->calculationRun?->status !== 'succeeded'
                || ! hash_equals((string) $prediction->output_hash, (string) $prediction->calculationRun?->output_hash)) {
                throw new PredictionLifecycleException('A prediction requires a successful matching calculation run before publication.');
            }

            if (! hash_equals((string) $prediction->output_hash, $this->storedOutputHash($prediction))) {
                throw new PredictionLifecycleException('Canonical prediction output changed after its successful calculation run.');
            }

            $admittedStart = ($event->sport === 'cfb' ? CanonicalEventStart::forCurrentCfbEvent($event, true) : CanonicalEventStart::forEvent($event, true));
            if ($prediction->phase === 'pregame'
                && ($admittedStart === null || now()->greaterThanOrEqualTo($admittedStart) || ! CanonicalEventStart::snapshot($event, $prediction->calculationRun?->inputSnapshot, true))) {
                throw new PredictionLifecycleException('Pregame canonical predictions must be published before the event starts.');
            }

            if ($fence !== null) {
                $fence->cutoff_utc = $admittedStart->utc()->format('Y-m-d\TH:i:s.u\Z');
            }

            if (CanonicalPrediction::query()
                ->where('sport_event_id', $prediction->sport_event_id)
                ->where('phase', $prediction->phase)
                ->where('revision', '>', $prediction->revision)
                ->whereNotNull('published_at')
                ->lockForUpdate()
                ->first(['id']) !== null) {
                throw new PredictionLifecycleException('A newer revision has already been published for this event and phase.');
            }

            $current = CanonicalPrediction::query()
                ->where('sport_event_id', $prediction->sport_event_id)
                ->where('phase', $prediction->phase)
                ->where('publication_state', 'published')
                ->whereKeyNot($prediction->getKey())
                ->lockForUpdate()
                ->first();

            if ($current !== null) {
                $current->update([
                    'publication_state' => 'superseded',
                    'superseded_at' => now(),
                ]);
            }

            $prediction->update([
                'publication_state' => 'published',
                'published_at' => now(),
            ]);

            $this->effects->record($prediction);
            // A local model callback can invalidate the release in this same
            // transaction despite the shared lock excluding peer transitions.
            $this->assertReleaseAdmitted($releaseId, $prediction->sport, $prediction->phase);
            DB::afterCommit(fn () => $this->effects->wakeUp($prediction->id));

            $result = $prediction->fresh(['markets', 'calculationRun.release', 'calculationRun.inputSnapshot']);
            if ($fence !== null) {
                $fence->complete = true;
            }

            return $result;
        };

        if ($checks === null) {
            return DB::transaction($write);
        }
        $completed = (object) ['value' => false];
        $checks->guardCommit(function () use ($completed): void {
            if (! $completed->value) {
                throw new PredictionLifecycleException('NFL publication cannot physically commit before its owning operation completes.');
            }
        });

        return $checks->transaction(function () use ($write, $completed): CanonicalPrediction {
            $result = $write();
            $completed->value = true;

            return $result;
        });
    }

    private function assertReleaseAdmitted(mixed $id, string $sport, string $phase): void
    {
        $release = DB::table('calculation_releases')->where('id', $id)->sharedLock()->first();
        if ($release === null || ! in_array($release->status, ['approved', 'retired'], true)
            || $release->invalidated_at !== null || $release->invalidated_at_utc !== null
            || $release->sport !== $sport || $release->phase !== $phase) {
            throw new PredictionLifecycleException('Publication requires an approved, non-invalidated matching calculation release.');
        }
    }

    private function storedOutputHash(CanonicalPrediction $prediction): string
    {
        $markets = $prediction->markets
            ->sortBy(fn (PredictionMarket $market): string => $market->market_type.':'.$market->selection)
            ->map(fn (PredictionMarket $market): array => [
                'market_type' => $market->market_type,
                'selection' => $market->selection,
                'projected_line' => $market->projected_line === null ? null : (float) $market->projected_line,
                'probability' => $market->probability === null ? null : (float) $market->probability,
                'confidence_score' => $market->confidence_score === null ? null : (float) $market->confidence_score,
            ])
            ->values()
            ->all();

        return $this->hasher->hash([
            'markets' => $markets,
            'metadata' => (array) $prediction->output_metadata,
        ]);
    }
}
