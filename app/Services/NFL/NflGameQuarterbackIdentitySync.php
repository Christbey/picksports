<?php

namespace App\Services\NFL;

use App\Models\NFL\Game;
use App\Support\ScoreObservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Schedule-listed and source-qualified postgame roles, never pregame confirmation. */
class NflGameQuarterbackIdentitySync
{
    public const SOURCE_URL = 'https://raw.githubusercontent.com/nflverse/nfldata/master/data/games.csv';

    public function sync(string $csv, int $season, bool $apply = false): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);
        $header = fgetcsv($stream, escape: '');
        $required = ['game_id', 'espn', 'season', 'game_type', 'week', 'gameday', 'home_team', 'away_team', 'home_score', 'away_score', 'home_qb_id', 'away_qb_id', 'home_qb_name', 'away_qb_name'];
        if (! is_array($header) || array_diff($required, $header) !== []) {
            fclose($stream);
            throw new RuntimeException('Missing required nflverse schedule columns.');
        }
        $byEvent = [];
        while (($values = fgetcsv($stream, escape: '')) !== false) {
            if (count($values) !== count($header)) {
                continue;
            }
            $row = array_combine($header, $values);
            if ((int) $row['season'] === $season && trim($row['espn']) !== '') {
                $byEvent[$row['espn']][] = $row;
            }
        }
        fclose($stream);
        $hash = hash('sha256', $csv);
        $report = ['season' => $season, 'apply' => $apply, 'source_url' => self::SOURCE_URL,
            'source_sha256' => $hash, 'observed_at' => now()->toIso8601String(),
            'games' => [], 'changed_games' => 0, 'unresolved_games' => 0];
        $games = Game::query()->with(['homeTeam', 'awayTeam'])->where('season', $season)
            ->whereIn('season_type', ['2', 'regular', '3', 'postseason'])->where('status', 'STATUS_FINAL')->orderBy('id')->get();
        foreach ($games as $game) {
            $rows = $byEvent[(string) $game->espn_event_id] ?? [];
            if (count($rows) !== 1 || ! $this->matchesFinalGame($game, $rows[0])) {
                $report['games'][] = ['game_id' => $game->id, 'status' => 'missing_ambiguous_or_mismatched_source'];
                $report['unresolved_games']++;

                continue;
            }
            $row = $rows[0];
            $result = DB::transaction(function () use ($game, $row, $hash, $report, $apply) {
                $locked = Game::query()->when($apply, fn ($query) => $query->lockForUpdate())->findOrFail($game->id);
                if ((string) $locked->espn_event_id !== (string) $row['espn'] || ! $this->matchesFinalGame($locked, $row)) {
                    return ['game_id' => $game->id, 'status' => 'game_changed_during_repair'];
                }
                if (data_get($locked->quarterback_identity_evidence, 'play_observations.version') === 1) {
                    return ['game_id' => $game->id, 'status' => 'unchanged', 'reason' => 'stored_play_roles_preserved'];
                }
                $updates = [];
                $evidence = $locked->quarterback_identity_evidence ?? [];
                foreach (['home', 'away'] as $side) {
                    $name = trim($row[$side.'_qb_name']);
                    $id = trim($row[$side.'_qb_id']);
                    if ($name === '' || ! preg_match('/^00-\d{7}$/', $id) || in_array(strtoupper($name), ['NA', 'NULL'], true)) {
                        return ['game_id' => $game->id, 'status' => 'missing_source_starter'];
                    }
                    foreach (['name' => $name, 'id' => $id] as $field => $value) {
                        $key = $side.'_qb_'.$field;
                        if (filled($locked->$key) && $this->identity((string) $locked->$key) !== $this->identity($value)) {
                            return ['game_id' => $game->id, 'status' => 'conflicting_existing_starter', 'side' => $side];
                        }
                        if (blank($locked->$key)) {
                            $updates[$key] = $value;
                        }
                    }
                    if (isset($updates[$side.'_qb_name']) || isset($updates[$side.'_qb_id'])) {
                        $evidence[$side] = ['status' => 'schedule_listed_final_starter', 'provider' => 'nflverse_schedules',
                            'source_url' => self::SOURCE_URL, 'source_sha256' => $hash, 'observed_at' => $report['observed_at'],
                            'pregame_observed' => false, 'source_game_id' => $row['game_id'], 'espn_event_id' => $row['espn'],
                            'qb_id' => $id, 'qb_name' => $name];
                    }
                }
                if ($updates !== [] && $apply) {
                    // Intentionally no prediction, revision, market, score, or depth-chart writes.
                    $locked->fill([...$updates, 'quarterback_identity_evidence' => $evidence])->save();
                }

                return ['game_id' => $game->id, 'status' => $updates === [] ? 'unchanged' : ($apply ? 'updated' : 'would_update'),
                    'fields' => $updates, 'source_game_id' => $row['game_id']];
            });
            $report['games'][] = $result;
            $report['changed_games'] += (int) in_array($result['status'], ['updated', 'would_update'], true);
            $report['unresolved_games'] += (int) ! in_array($result['status'], ['updated', 'would_update', 'unchanged'], true);
        }

        return $report;
    }

    /** Persist postgame roles only; this evidence must never select a pregame QB. */
    public function syncStoredPlays(int $season, bool $apply = false, ?int $gameId = null, array $reviewedStarters = []): array
    {
        if ($reviewedStarters !== [] && ($gameId === null || array_diff(array_keys($reviewedStarters), ['home', 'away']) !== [])) {
            throw new RuntimeException('Reviewed starter evidence requires one explicit game and home/away sides.');
        }
        $report = ['season' => $season, 'apply' => $apply, 'games' => [], 'changed_games' => 0, 'unresolved_games' => 0,
            'unresolved_starting_roles' => 0, 'unresolved_finishing_roles' => 0, 'conflicting_starter_sources' => 0];
        $ids = Game::query()->where('season', $season)->where('status', 'STATUS_FINAL')->whereIn('season_type', ['2', 'regular', 'REG', '3', 'postseason', 'POST'])
            ->when($gameId !== null, fn ($q) => $q->whereKey($gameId))->orderBy('id')->pluck('id');
        if ($gameId !== null && $ids->isEmpty()) {
            return [...$report, 'unresolved_games' => 1, 'games' => [['game_id' => $gameId, 'status' => 'held', 'reason' => 'not_an_eligible_final_game']]];
        }
        foreach ($ids as $id) {
            $result = DB::transaction(function () use ($id, $apply, $reviewedStarters) {
                $game = Game::with(['homeTeam', 'awayTeam'])->when($apply, fn ($q) => $q->lockForUpdate())->findOrFail($id);
                $roles = $this->storedPlayRoles($game, $reviewedStarters);
                if (($roles['status'] ?? null) === 'held') {
                    return ['game_id' => $id, ...$roles];
                }
                $evidence = $game->quarterback_identity_evidence ?? [];
                $previous = $evidence['play_observations'] ?? [];
                $updates = [];
                foreach (['home', 'away'] as $side) {
                    // Preserve the original listed identity and its source before any correction.
                    $roles[$side]['prior_listed_starter'] = $previous[$side]['prior_listed_starter'] ?? [
                        'qb_id' => $game->{$side.'_qb_id'}, 'qb_name' => $game->{$side.'_qb_name'},
                        'evidence' => $evidence[$side] ?? null,
                    ];
                    if ($roles[$side]['starting'] !== null || $roles[$side]['starter_conflict']) {
                        $updates[$side.'_qb_id'] = $roles[$side]['starting']['qb_id'] ?? null;
                        $updates[$side.'_qb_name'] = $roles[$side]['starting']['qb_name'] ?? null;
                        $evidence[$side] = [
                            'status' => $roles[$side]['starting'] !== null ? $roles[$side]['starting_status'] : 'unresolved_conflicting_sources',
                            'provider' => isset($roles[$side]['reviewed_starter']) ? 'reviewed_official_document_and_nflverse_pbp' : 'nflverse_pbp', 'pregame_observed' => false,
                            'qb_id' => $updates[$side.'_qb_id'], 'qb_name' => $updates[$side.'_qb_name'],
                            'source_game_id' => $roles['source_game_id'], 'source_fingerprint' => $roles['source_fingerprint'],
                            'play_row_id' => $roles[$side]['starting']['play_row_id'] ?? null,
                        ];
                    }
                }
                $evidence['play_observations'] = $roles;
                $game->fill($updates);
                // MySQL JSON storage may reorder object keys; that is not new evidence.
                if ($this->evidenceForComparison($game->quarterback_identity_evidence ?? []) !== $this->evidenceForComparison($evidence)) {
                    $game->quarterback_identity_evidence = $evidence;
                }
                $changed = $game->isDirty();
                if ($apply && $changed) {
                    $game->save();
                }

                return ['game_id' => $id, 'status' => $changed ? ($apply ? 'updated' : 'would_update') : 'unchanged', 'roles' => $roles];
            });
            $report['games'][] = $result;
            $report['changed_games'] += (int) in_array($result['status'], ['updated', 'would_update'], true);
            $report['unresolved_games'] += (int) ($result['status'] === 'held');
            foreach (['home', 'away'] as $side) {
                $report['unresolved_starting_roles'] += (int) (data_get($result, 'roles.'.$side.'.starting') === null);
                $report['unresolved_finishing_roles'] += (int) (data_get($result, 'roles.'.$side.'.finishing') === null);
                $report['conflicting_starter_sources'] += (int) data_get($result, 'roles.'.$side.'.starter_conflict', false);
            }
        }

        return $report;
    }

    private function storedPlayRoles(Game $game, array $reviewedStarters = []): array
    {
        $held = ['status' => 'held', 'reason' => 'incomplete_or_mismatched_play_evidence'];
        if ($game->status !== 'STATUS_FINAL' || $game->home_score === null || $game->away_score === null) {
            return $held;
        }
        $plays = DB::table('nflverse_pbp_plays')->where('nfl_game_id', $game->id)->limit(1001)->get([
            'id', 'play_id', 'nflverse_game_id', 'season', 'week', 'season_type', 'home_team', 'away_team',
            'possession_team_id', 'possession_team', 'fixed_drive', 'quarter', 'down', 'game_seconds_remaining', 'play_type',
            'passer_player_id', 'rusher_player_id',
        ]);
        $terminal = DB::table('nfl_plays')->where('game_id', $game->id)->orderByDesc('sequence_number')->first(['period', 'home_score', 'away_score']);
        $regular = in_array((string) $game->season_type, ['2', 'regular', 'REG'], true);
        if ($plays->isEmpty() || $plays->count() > 1000 || $plays->pluck('nflverse_game_id')->unique()->count() !== 1
            || $plays->whereNotNull('game_seconds_remaining')->isEmpty()
            || (float) $plays->min('game_seconds_remaining') !== 0.0
            || (int) $plays->min('quarter') !== 1 || (int) $plays->max('quarter') < 4
            || ! $terminal || (int) $terminal->period < 4
            || $terminal->home_score === null || $terminal->away_score === null
            || (int) $terminal->home_score !== (int) $game->home_score || (int) $terminal->away_score !== (int) $game->away_score
            || $plays->contains(fn ($p) => ! preg_match('/\A[0-9]{1,9}\z/', (string) $p->play_id)
                || (int) $p->season !== (int) $game->season
                || ($p->possession_team_id !== null && ! in_array((int) $p->possession_team_id, [(int) $game->home_team_id, (int) $game->away_team_id], true))
                || ($p->possession_team_id !== null && $this->team((string) $p->possession_team) !== $this->team((string) ((int) $p->possession_team_id === (int) $game->home_team_id ? $game->homeTeam?->abbreviation : $game->awayTeam?->abbreviation))) || ($regular && (int) $p->week !== (int) $game->week)
                || ($regular ? ! in_array($p->season_type, ['REG', 'regular', '2'], true) : ! in_array($p->season_type, ['POST', 'postseason', '3'], true))
                || $this->team((string) $p->home_team) !== $this->team((string) $game->homeTeam?->abbreviation)
                || $this->team((string) $p->away_team) !== $this->team((string) $game->awayTeam?->abbreviation)
                || (filled($game->nflverse_game_id) && $p->nflverse_game_id !== $game->nflverse_game_id))) {
            return $held;
        }
        if ($plays->pluck('play_id')->unique()->count() !== $plays->count()
            || $plays->sortBy(fn ($p) => (int) $p->play_id)->pluck('quarter')->filter()->values()->all() !== $plays->sortBy('quarter')->pluck('quarter')->filter()->values()->all()) {
            return $held;
        }
        $roles = ['version' => 1, 'provider' => 'nflverse_pbp', 'pregame_observed' => false,
            'source_game_id' => $plays->first()->nflverse_game_id,
            'source_fingerprint' => hash('sha256', json_encode($plays->sortBy('id')->values()->all(), JSON_THROW_ON_ERROR))];
        foreach (['home', 'away'] as $side) {
            $team = $this->team((string) $game->{$side.'Team'}?->abbreviation);
            $rosters = DB::table('nflverse_rosters')->where('season', $game->season)->where('position', 'QB')->get()
                ->filter(fn ($r) => $this->team((string) $r->team) === $team)->groupBy('gsis_id');
            $offense = $plays->where('possession_team_id', $game->{$side.'_team_id'})
                ->filter(fn ($p) => $p->down !== null && in_array($p->play_type, ['pass', 'run', 'qb_kneel', 'qb_spike'], true))
                ->sortBy(fn ($p) => (int) $p->play_id)->values();
            if ($offense->count() < 30 || (int) $offense->first()->quarter !== 1 || (int) $offense->last()->quarter < 4) {
                return $held;
            }
            $observations = $offense->map(function ($play) use ($rosters) {
                $id = $play->passer_player_id ?: $play->rusher_player_id;
                $matches = $rosters->get($id);
                if (! $matches || $matches->count() !== 1 || blank($matches->first()->full_name)) {
                    return null;
                }

                return ['qb_id' => $id, 'qb_id_namespace' => 'gsis', 'qb_name' => $matches->first()->full_name,
                    'play_row_id' => $play->id, 'play_id' => $play->play_id, 'quarter' => $play->quarter];
            });
            $first = $observations->filter()->first();
            $last = $observations->filter()->last();
            $opening = $observations->first();
            $closing = $observations->last();
            $listed = (string) $game->{$side.'_qb_id'};
            $prior = data_get($game->quarterback_identity_evidence, 'play_observations.'.$side.'.prior_listed_starter.qb_id');
            $listed = $prior !== null ? (string) $prior : $listed;
            $starting = $opening ?? ($first !== null && $first['qb_id'] === $listed ? $first : null);
            $review = $reviewedStarters[$side] ?? data_get($game->quarterback_identity_evidence, 'play_observations.'.$side.'.reviewed_starter');
            $level = is_array($review) ? ($review['conclusion_level'] ?? 'explicit_lineup') : null;
            $openingDrive = $offense->first()->fixed_drive;
            $openingDriveQbs = $observations->filter(fn ($qb, $index) => $qb !== null
                && $offense[$index]->fixed_drive === $openingDrive)->pluck('qb_id')->unique();
            if ($review !== null && ($level === 'corroborated_opening_drive'
                && ($openingDrive === null || $openingDriveQbs->count() !== 1 || $first === null
                    || ! $openingDriveQbs->contains($first['qb_id'])))) {
                return ['status' => 'held', 'reason' => 'ambiguous_opening_drive_starter'];
            }
            // An explicit reviewed lineup can identify the starter even when another QB
            // takes an earlier action on that same opening drive (for example, a sneak).
            $reviewedQb = $first;
            if (is_array($review) && $level === 'explicit_lineup' && ($review['qb_id'] ?? null) !== ($first['qb_id'] ?? null)) {
                $reviewedQb = $observations->first(fn ($qb, $index) => $qb !== null && $openingDrive !== null
                    && $offense[$index]->fixed_drive === $openingDrive && $qb['qb_id'] === ($review['qb_id'] ?? null));
            }
            if ($review !== null && (! is_array($review) || ! in_array($level, ['explicit_lineup', 'corroborated_opening_drive'], true)
                || ! $this->matchesReviewedStarter($game, $side, $review, $reviewedQb, $opening))) {
                return ['status' => 'held', 'reason' => 'invalid_reviewed_starter_evidence'];
            }
            if ($review !== null) {
                $starting = $reviewedQb;
            }
            $conflict = $first !== null && $listed !== '' && ($starting['qb_id'] ?? $first['qb_id']) !== $listed;
            $roles[$side] = ['starting' => $starting, 'starting_status' => $review !== null ? ($level === 'corroborated_opening_drive' ? 'reviewed_corroborated_starter' : 'reviewed_official_starter') : ($opening !== null ? 'observed_opening_qb_action' : ($starting !== null ? 'listed_corroborated_by_participation' : 'unresolved')),
                'finishing' => $closing, 'finishing_status' => $closing !== null ? 'observed_terminal_qb_action' : 'unresolved',
                'first_observed' => $first, 'last_observed' => $last, 'starter_conflict' => $conflict,
                'participants' => $observations->filter()->unique('qb_id')->values()->all(),
                ...($review === null ? [] : ['reviewed_starter' => $review])];
        }

        return $roles;
    }

    private function evidenceForComparison(array $evidence): array
    {
        foreach ($evidence as $key => $value) {
            if (is_array($value)) {
                $evidence[$key] = $this->evidenceForComparison($value);
            }
        }
        if (! array_is_list($evidence)) {
            ksort($evidence);
        }

        return $evidence;
    }

    /** Validate a maintainer-reviewed assertion's linkage, not arbitrary prose semantics. */
    private function matchesReviewedStarter(Game $game, string $side, array $review, ?array $candidate, ?array $opening): bool
    {
        if ((int) ($review['game_id'] ?? 0) !== (int) $game->id
            || (string) ($review['espn_event_id'] ?? '') !== (string) $game->espn_event_id
            || (int) ($review['season'] ?? 0) !== (int) $game->season
            || $candidate === null || ($review['qb_id'] ?? null) !== $candidate['qb_id']
            || ($opening !== null && $opening['qb_id'] !== $candidate['qb_id'])
            || ! is_string($review['review_reference'] ?? null) || trim($review['review_reference']) === ''
            || ! is_string($review['excerpt'] ?? null) || strlen($review['excerpt']) < 12 || strlen($review['excerpt']) > 700) {
            return false;
        }
        $document = DB::table('nfl_research_documents')->where('id', $review['document_id'] ?? 0)->first();
        if (! $document || ! hash_equals((string) $document->content_hash, (string) ($review['content_hash'] ?? ''))
            || $this->team((string) $document->team) !== $this->team((string) $game->{$side.'Team'}?->abbreviation)
            || ! str_contains($document->body, $review['excerpt']) || $document->published_at === null) {
            return false;
        }
        $host = parse_url($document->url, PHP_URL_HOST);
        $expectedHost = config('nfl_research.teams.'.strtoupper($document->team));
        $date = CarbonImmutable::parse($document->published_at);
        $gameDate = CarbonImmutable::parse($game->game_date)->startOfDay();

        return is_string($host) && is_string($expectedHost) && strtolower($host) === strtolower($expectedHost)
            && $date->betweenIncluded($gameDate->subDays(7), $gameDate->addDays(2)->endOfDay());
    }

    public function matchesFinalGame(Game $game, array $row): bool
    {
        if (! is_string($row['gameday'] ?? null) || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $row['gameday']) !== 1) {
            return false;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $row['gameday']);
        } catch (\Throwable) {
            return false;
        }
        if (! $date || $date->toDateString() !== $row['gameday']) {
            return false;
        }
        $sourceHomeScore = ScoreObservation::known($row['home_score'] ?? null);
        $sourceAwayScore = ScoreObservation::known($row['away_score'] ?? null);
        $regular = in_array((string) $game->season_type, ['2', 'regular', 'REG'], true);

        return $game->status === 'STATUS_FINAL' && $date && in_array($game->game_date?->toDateString(), [$date->toDateString(), $date->addDay()->toDateString()], true)
            && (int) $row['season'] === (int) $game->season
            // ESPN postseason week numbers restart; nflverse continues the season.
            && (! $regular || (int) $row['week'] === (int) $game->week)
            && ($regular ? $row['game_type'] === 'REG' : in_array($row['game_type'], ['WC', 'DIV', 'CON', 'SB'], true))
            && $this->team($row['home_team']) === $this->team((string) $game->homeTeam?->abbreviation)
            && $this->team($row['away_team']) === $this->team((string) $game->awayTeam?->abbreviation)
            && $sourceHomeScore !== null && $sourceAwayScore !== null
            && $game->home_score !== null && $game->away_score !== null
            && $sourceHomeScore === (int) $game->home_score && $sourceAwayScore === (int) $game->away_score;
    }

    private function team(string $team): string
    {
        return match (strtoupper(trim($team))) {
            'ARZ' => 'ARI', 'JAC' => 'JAX', 'LA', 'STL' => 'LAR', 'SD' => 'LAC', 'OAK' => 'LV', 'WSH' => 'WAS', default => strtoupper(trim($team))
        };
    }

    private function identity(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($value));
    }
}
