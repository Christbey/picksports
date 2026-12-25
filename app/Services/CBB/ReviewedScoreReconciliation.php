<?php

namespace App\Services\CBB;

use App\Actions\CBB\GradePredictions;
use App\Models\CBB\Game;
use App\Models\CBB\Prediction;
use App\Models\SportEloSeasonInitialization;
use App\Services\Predictions\CanonicalPayloadHasher;
use App\Services\Predictions\CanonicalTeamGameEvaluator;
use App\Services\Predictions\LegacyPredictionGradeRecorder;
use App\Services\Predictions\SportEventResultRecorder;
use App\Services\Sports\Elo\EloReviewedBaseline;
use App\Support\Odds\CbbBookmakerSpread;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final readonly class ReviewedScoreReconciliation
{
    private const BATCH = 'cbb-2026-ats-four-finals-v1';

    // Archived ESPN summary headers, UTF-8 JSON with recursively sorted keys and no whitespace.
    private const HEADER_SHA256 = [
        '401804962' => '038674ba8b4f1ef0ba1bc4507cc7d7b691f582fd74b31aaf8b00b9e71b41c337',
        '401822973' => 'fca699f3357ee955c4c3bcd52d987c281c1236b8d26bd1e31d4c018912212e29',
        '401851489' => '1c86c2ad94b14ffc3c8b301c200aa374d99476b1be1ec2988f9e5a510503e582',
        '401851558' => '96d3d687ff0dde753df313d6f7d7daa81c21a165a82e72fc6c449298dc147e03',
    ];

    // ESPN event, home/away ESPN IDs, original final, verified halves, prediction, margin, total, frozen line.
    private const FINALS = [
        2853 => ['401804962', '2229', '2393', [65, 73], [[34, 33], [33, 40]], 2049, 1.5, 127.2, 1.39],
        997 => ['401822973', '269', '41', [66, 62], [[33, 35], [35, 27]], 2068, -10.5, 116.5, -5.84],
        5320 => ['401851489', '93', '82', [80, 94], [[32, 47], [50, 42]], 2186, 0.6, 126.9, 0.08],
        5409 => ['401851558', '2', '344', [77, 61], [[30, 49], [33, 28]], 2285, 6.2, 116.3, 4.86],
    ];

    public function __construct(
        private ReviewedScoreReplay $replay,
        private GradePredictions $grader,
        private LegacyPredictionGradeRecorder $grades,
        private CanonicalTeamGameEvaluator $canonical,
        private SportEventResultRecorder $results,
        private CanonicalPayloadHasher $hasher,
        private EloReviewedBaseline $baselines,
    ) {}

    public function run(?string $fingerprint = null, ?string $reference = null): array
    {
        $apply = $fingerprint !== null;
        if ($apply && blank($reference)) {
            throw new DomainException('A review reference is required.');
        }

        return DB::transaction(function () use ($apply, $fingerprint, $reference): array {
            $lock = fn ($query) => $query->lockForUpdate();
            $gate = DB::table('sport_elo_writer_gates')->where('sport', 'cbb')->when($apply, $lock)->first();
            if (! Schema::hasTable('cbb_elo_reconciliations') || ! Schema::hasTable('cbb_score_corrections')) {
                throw new DomainException('Both CBB reconciliation migrations must be installed.');
            }
            $audit = DB::table('cbb_elo_reconciliations')->where('batch', self::BATCH);
            if ($prior = $audit->when($apply, $lock)->first()) {
                if ($apply && ! hash_equals($prior->fingerprint, $fingerprint)) {
                    throw new DomainException('A different batch fingerprint was already applied.');
                }

                return ['status' => 'already_applied', 'fingerprint' => $prior->fingerprint];
            }
            if ($gate?->mode !== 'active') {
                throw new DomainException('The managed CBB Elo writer gate must remain active.');
            }
            $ids = array_keys(self::FINALS);
            $games = Game::query()->where('season', 2026)->where('status', 'STATUS_FINAL')
                ->where('game_date', '>=', '2026-03-05')
                ->where(fn ($q) => $q->whereIn('id', $ids)->orWhereIn('home_team_id', [157, 315, 97])->orWhereIn('away_team_id', [157, 315, 97]))
                ->orderBy('game_date')->orderBy('game_time')->orderBy('id')->when($apply, $lock)->get()->keyBy('id');
            $history = DB::table('cbb_elo_ratings')->where('season', 2026)->whereIn('game_id', $games->keys())
                ->orderBy('id')->when($apply, $lock)->get()->groupBy('game_id');
            $teams = DB::table('cbb_teams')->whereIn('id', $games->pluck('home_team_id')->merge($games->pluck('away_team_id')))
                ->orderBy('id')->when($apply, $lock)->pluck('espn_id', 'id');
            $predictions = Prediction::query()->whereIn('game_id', $ids)->orderBy('id')->when($apply, $lock)->get();
            if ($predictions->count() !== 4 || $games->only($ids)->count() !== 4) {
                throw new DomainException('Expected four reviewed finals and four predictions.');
            }
            $corrections = [];
            foreach (self::FINALS as $id => [$event,$home,$away,$old,$halves,$pid,$margin,$total,$line]) {
                $game = $games[$id];
                $prediction = $predictions->find($pid);
                if ((string) $game->espn_event_id !== $event || (string) $teams->get($game->home_team_id) !== $home
                    || (string) $teams->get($game->away_team_id) !== $away || [$game->home_score, $game->away_score] !== $old
                    || ! $prediction || $prediction->game_id !== $id || ! $prediction->graded_at
                    || (float) $prediction->predicted_spread !== $margin || (float) $prediction->predicted_total !== $total
                    || (float) $prediction->vegas_spread !== $line || CbbBookmakerSpread::verifiedLine($prediction, $game) !== null
                    || ! $this->held($prediction)) {
                    throw new DomainException("Changed game, forecast or ATS hold for {$id}.");
                }
                $evaluations = $this->grades->evaluationQuery($prediction)->when($apply, $lock)->limit(2)->get();
                if ($evaluations->count() > 1) {
                    throw new DomainException("Ambiguous evaluation for {$pid}.");
                }
                [$h,$a] = array_map('array_sum', $halves);
                $winner = ($h - $a) * $margin > 0;
                if ($prediction->winner_correct !== $winner || $prediction->actual_spread != $old[0] - $old[1] || $prediction->actual_total != array_sum($old)) {
                    throw new DomainException("Unexpected existing grade for {$pid}.");
                }
                $corrections[$id] = ['event' => $event, 'header_sha256' => self::HEADER_SHA256[$event], 'old' => $old, 'final' => [$h, $a], 'halves' => $halves, 'prediction' => $pid,
                    'winner_correct' => $winner, 'spread_error' => round(abs($h - $a - $margin), 1), 'total_error' => round(abs($h + $a - $total), 1),
                    'linked' => $this->linkedResult($game, $old, $apply),
                    'evaluation_hash' => $this->hasher->hash($evaluations->first()?->getAttributes()),
                    'previous_errors' => [$prediction->spread_error, $prediction->total_error],
                    'forecast_hash' => $this->hasher->hash($prediction->getAttributes()), 'game_hash' => $this->hasher->hash($game->getAttributes())];
            }
            $replay = $this->replay->replay($games, $history, $corrections);
            $receipts = SportEloSeasonInitialization::where('sport', 'cbb')->where('season', 2027)->where('entity_type', 'team')
                ->whereIn('entity_id', array_keys($replay['closing']))->orderBy('entity_id')->when($apply, $lock)->get();
            if ($receipts->pluck('entity_id')->all() !== array_keys($replay['closing'])) {
                throw new DomainException('Missing reviewed 2027 boundary.');
            }
            foreach ($receipts as $receipt) {
                if ($receipt->kind !== 'baseline_admission' || $receipt->baseline_kind !== 'reviewed_legacy_current' || ! $this->baselines->fingerprintsMatch($receipt)) {
                    throw new DomainException("Invalid 2027 baseline {$receipt->id}.");
                }
            }
            $plan = ['corrections' => $corrections, 'baselines' => $receipts->pluck('receipt_hash', 'entity_id')->all(),
                'gate' => [$gate?->mode, $gate?->generation]] + $replay;
            $hash = $this->hasher->hash($plan);
            if (! $apply) {
                return ['status' => 'dry_run', 'fingerprint' => $hash] + $plan;
            }
            if (! hash_equals($hash, $fingerprint)) {
                throw new DomainException('Stale fingerprint. Review a new dry run.');
            }
            // Managed history remains immutable. Publish only a versioned historical replay.
            DB::table('cbb_elo_reconciliations')->insert(['batch' => self::BATCH, 'fingerprint' => $hash,
                'evidence' => $this->hasher->encode(['review_reference' => trim($reference)] + $plan), 'applied_at' => now()]);
            foreach ($corrections as $id => $change) {
                $this->correct($games[$id], $change, $hash);
            }

            return ['status' => 'applied', 'fingerprint' => $hash] + $plan;
        }, 3);
    }

    private function linkedResult(Game $game, array $old, bool $apply): ?array
    {
        if ($game->sport_event_id === null) {
            return null;
        }
        $event = $game->sportEvent()->when($apply, fn ($q) => $q->lockForUpdate())->first();
        if (! $event || $event->sport !== 'cbb' || (int) $event->season !== 2026) {
            throw new DomainException("Invalid linked event for {$game->id}.");
        }
        $game->setRelation('sportEvent', $event);
        $latest = $event->results()->latest('revision')->when($apply, fn ($q) => $q->lockForUpdate())->first();
        if ($latest && ($latest->status !== 'official' || [$latest->home_score, $latest->away_score] !== $old)) {
            throw new DomainException("Conflicting linked result for {$game->id}.");
        }
        $published = $event->predictions()->where('phase', 'pregame')->whereIn('publication_state', ['published', 'superseded'])
            ->whereNotNull('published_at')->orderBy('revision')->when($apply, fn ($q) => $q->lockForUpdate())->pluck('id')->all();

        return ['event' => $event->id, 'result' => $latest?->id, 'published' => $published];
    }

    private function held(Prediction $prediction): bool
    {
        return $prediction->ats_pick_side === null && $prediction->ats_pick_edge === null && $prediction->ats_pick_result === null;
    }

    private function correct(Game $game, array $change, string $hash): void
    {
        [$home,$away] = $change['final'];
        $lines = fn (array $scores) => array_map(fn (int $score) => ['displayValue' => (string) $score], $scores);
        DB::table('cbb_score_corrections')->insert(['game_id' => $game->id, 'espn_event_id' => $change['event'], 'season' => 2026,
            'old_home_score' => $game->home_score, 'old_away_score' => $game->away_score, 'home_score' => $home, 'away_score' => $away,
            'summary_sha256' => $change['header_sha256'], 'verified_at' => now(),
            'elo_status' => 'reviewed_replay', 'elo_evidence' => $this->hasher->encode(['batch' => self::BATCH, 'fingerprint' => $hash, 'source' => 'espn_summary_header'])]);
        $revision = $this->grades->latest(Prediction::findOrFail($change['prediction']))?->revision;
        if (! $game->update(['home_score' => $home, 'away_score' => $away, 'home_linescores' => $lines($change['halves'][0]),
            'away_linescores' => $lines($change['halves'][1])]) || $this->grader->repairForGameIds([$game->id])['graded'] !== 1) {
            throw new DomainException("Failed score or grade update for {$game->id}.");
        }
        $prediction = Prediction::findOrFail($change['prediction']);
        if ($this->grades->latest($prediction)?->revision !== ($revision === null ? 2 : $revision + 1)
            || $this->grades->needsGrading($prediction, $game, true)
            || $prediction->actual_spread != $home - $away || $prediction->actual_total != $home + $away
            || ! $this->held($prediction) || $prediction->winner_correct !== $change['winner_correct']
            || $prediction->spread_error != $change['spread_error'] || $prediction->total_error != $change['total_error']) {
            throw new DomainException("Grade verification failed for {$game->id}.");
        }
        if (! empty($change['linked']['published'])) {
            if (! $this->canonical->evaluate($game, 'cbb')) {
                throw new DomainException("Cannot safely regrade the canonical prediction for {$game->id}.");
            }
        } elseif (isset($change['linked']['result'])) {
            $this->results->record($game->sportEvent, $home, $away, 'espn', $change['event'], metadata: ['cbb_game_id' => $game->id]);
        }
    }
}
