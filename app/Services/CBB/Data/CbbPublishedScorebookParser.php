<?php

namespace App\Services\CBB\Data;

use App\Services\Predictions\CanonicalPayloadHasher;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

/** Direct published table observations; no ESPN identifiers or inferred tracking fields. */
class CbbPublishedScorebookParser
{
    public const ACTIONS = ['GOOD FT', 'GOOD 3PTR', 'GOOD LAYUP', 'GOOD JUMPER', 'GOOD DUNK', 'GOOD TIPIN', 'MISS FT', 'MISS 3PTR', 'MISS JUMPER', 'MISS LAYUP', 'REBOUND OFF', 'REBOUND DEF', 'REBOUND DEADB', 'ASSIST', 'TURNOVER', 'BLOCK', 'STEAL', 'FOUL', 'SUB OUT', 'SUB IN', 'TIMEOUT MEDIA', 'TIMEOUT 30SEC'];

    public function __construct(private readonly CanonicalPayloadHasher $hasher) {}

    public function parse(string $html, array $spec, array $totals): array
    {
        $this->require(strlen($html) === $spec['bytes'] && strlen($html) <= 4194304 && hash_equals($spec['sha256'], hash('sha256', $html)), 'Exact reviewed school scorebook HTML required.');
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $this->require($dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING), 'Scorebook HTML unreadable.');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($dom);
        $text = $this->text($dom->documentElement);
        $this->require(str_contains($text, $spec['venue']) && str_contains($text, $spec['local_time'])
            && str_contains($text, $spec['date']) && str_contains($text, $spec['season']) && str_contains($text, (string) $spec['attendance']), 'Scorebook date/time/venue/attendance differs.');
        $scoreboards = $xpath->query('//table[caption[normalize-space(.)="Team Score By Half"]]');
        $this->require($scoreboards->length === 1, 'One printed score-by-half table required.');
        $scoreRows = $this->tableRows($xpath, $scoreboards->item(0));
        $this->require(count($scoreRows) === 3 && str_contains($scoreRows[1][0] ?? '', $spec['away_name']) && str_contains($scoreRows[2][0] ?? '', $spec['home_name'])
            && array_slice($scoreRows[1], 1, 3) === ['35', '49', '84'] && array_slice($scoreRows[2], 1, 3) === ['30', '31', '61'], 'Printed sides/periods/finals differ.');
        $tables = $xpath->query('//table[contains(concat(" ", normalize-space(@class), " "), " play-by-play ")]');
        $this->require($tables->length === 2, 'Exactly two published play tables required.');
        $rows = [];
        $counts = ['home' => [], 'away' => []];
        $snapshots = [];
        $missingClocks = 0;
        $previousScore = null;
        foreach ($tables as $index => $table) {
            $period = $index + 1;
            $this->require($this->text($xpath->query('./caption', $table)->item(0)) === 'Play By Play - '.($period === 1 ? '1st' : '2nd').' Half', 'Printed period ownership differs.');
            $sourceRows = $this->tableRows($xpath, $table);
            $this->require(array_shift($sourceRows) === ['Time Remaining', 'Linden', 'Away Team Score', 'Play Team Indicator', 'Home Team Score', 'MOST', 'Game Score', 'Team Indicator', 'Play']
                && count($sourceRows) === $spec['period_rows'][$index], 'Published table header/count differs.');
            $lastClock = 1200;
            foreach ($sourceRows as $ordinal => $cells) {
                $this->require(count($cells) === 9 && (($cells[1] !== '') !== ($cells[5] !== '')) && $cells[3] === '' && $cells[7] === '', 'Ambiguous published action side/shape.');
                $side = $cells[1] !== '' ? 'away' : 'home';
                $action = $cells[1] !== '' ? $cells[1] : $cells[5];
                $this->require($action === $cells[8], 'Accessible duplicate differs from the printed action.');
                $class = $this->action($action);
                $clock = $cells[0] === '--' ? null : $cells[0];
                if ($clock === null) {
                    $missingClocks++;
                } else {
                    $this->require(preg_match('/\A([0-9]{2}):([0-9]{2})\z/', $clock, $parts) === 1 && (int) $parts[2] < 60, 'Malformed published clock.');
                    $seconds = 60 * (int) $parts[1] + (int) $parts[2];
                    $this->require($seconds <= $lastClock && $seconds <= 1200, 'Published clock order differs.');
                    $lastClock = $seconds;
                }
                $homeScore = null;
                $awayScore = null;
                if ($cells[2] !== '' || $cells[4] !== '') {
                    $awayScore = $this->score($cells[2]);
                    $homeScore = $this->score($cells[4]);
                    if ($previousScore !== null) {
                        $this->require($awayScore >= $previousScore['away'] && $homeScore >= $previousScore['home'], 'Published score regresses.');
                        $delta = [$awayScore - $previousScore['away'], $homeScore - $previousScore['home']];
                        $points = str_starts_with($class, 'GOOD ') ? ($class === 'GOOD FT' ? 1 : ($class === 'GOOD 3PTR' ? 3 : 2)) : null;
                        $this->require($points !== null && $delta === ($side === 'away' ? [$points, 0] : [0, $points]), 'Explicit score/action observations conflict.');
                    }
                    $previousScore = ['home' => $homeScore, 'away' => $awayScore];
                    $snapshots[] = [$period, $homeScore, $awayScore];
                } else {
                    $this->require(! str_starts_with($class, 'GOOD '), 'Made-shot score observation missing.');
                }
                $this->countAction($counts[$side], $class);
                $cellHash = $this->hasher->hash($cells);
                $rows[] = ['source_key' => $this->hasher->hash([$spec['sha256'], $period, $ordinal + 1, $cellHash]), 'period_ordinal' => $ordinal + 1, 'cell_sha256' => $cellHash,
                    'actor_side' => $side, 'attributes' => ['espn_play_id' => null, 'sequence_number' => count($rows) + 1, 'period' => $period, 'clock' => $clock,
                        'play_type' => 'school_'.strtolower(str_replace(' ', '_', $class)), 'play_text' => $action, 'score_value' => null,
                        'shooting_play' => str_starts_with($class, 'GOOD ') || str_starts_with($class, 'MISS '), 'made_shot' => str_starts_with($class, 'GOOD '),
                        'assist' => $class === 'ASSIST', 'is_turnover' => $class === 'TURNOVER', 'is_foul' => $class === 'FOUL', 'home_score' => $homeScore, 'away_score' => $awayScore,
                        'possession_team_id' => null, 'is_epa_eligible' => false, 'expected_points_before' => null, 'expected_points_after' => null, 'true_epa' => null, 'epa_calculated_at' => null]];
            }
            $this->require($previousScore === ($period === 1 ? ['home' => 30, 'away' => 35] : ['home' => 61, 'away' => 84]), 'Published period/final reconciliation differs.');
        }
        foreach (['home', 'away'] as $side) {
            foreach (['field_goals_made', 'field_goals_attempted', 'three_point_made', 'three_point_attempted', 'free_throws_made', 'free_throws_attempted', 'offensive_rebounds', 'defensive_rebounds', 'assists', 'turnovers', 'blocks', 'steals', 'fouls'] as $field) {
                $this->require(($counts[$side][$field] ?? 0) === $totals[$side]['totals'][$field], 'Published events disagree with printed core totals.');
            }
        }
        $this->require($missingClocks === $spec['missing_clocks'] && count($snapshots) === $spec['score_snapshots'], 'Published missing-field/score coverage differs.');

        return ['rows' => $rows, 'missing_clocks' => $missingClocks, 'score_snapshots' => count($snapshots), 'event_reconciliation' => $counts,
            'capabilities' => ['published_ledger' => true, 'tracking' => false, 'possession' => false, 'epa' => false], 'terminal' => 'final_enclosing_scorebook_no_synthetic_terminal_event'];
    }

    private function tableRows(DOMXPath $xpath, DOMElement $table): array
    {
        $rows = [];
        foreach ($xpath->query('./thead/tr|./tbody/tr|./tr', $table) as $row) {
            $cells = [];
            foreach ($xpath->query('./th|./td', $row) as $cell) {
                $cells[] = $this->text($cell);
            }
            $rows[] = $cells;
            $this->require(count($rows) <= 1000, 'Published table row bound exceeded.');
        }

        return $rows;
    }

    private function action(string $text): string
    {
        foreach (self::ACTIONS as $action) {
            if (preg_match('/\A'.preg_quote($action, '/').' by .+\z/u', $text) === 1) {
                return $action;
            }
        }
        throw new RuntimeException('Unsupported published action; refusing whole batch.');
    }

    private function countAction(array &$counts, string $class): void
    {
        $increment = function (string $field) use (&$counts): void {
            $counts[$field] = ($counts[$field] ?? 0) + 1;
        };
        if (str_starts_with($class, 'GOOD ') || str_starts_with($class, 'MISS ')) {
            $made = str_starts_with($class, 'GOOD ');
            if (str_ends_with($class, ' FT')) {
                $increment('free_throws_attempted');
                if ($made) {
                    $increment('free_throws_made');
                }
            } else {
                $increment('field_goals_attempted');
                if ($made) {
                    $increment('field_goals_made');
                }
                if (str_ends_with($class, ' 3PTR')) {
                    $increment('three_point_attempted');
                    if ($made) {
                        $increment('three_point_made');
                    }
                }
            }
        }
        foreach (['REBOUND OFF' => 'offensive_rebounds', 'REBOUND DEF' => 'defensive_rebounds', 'ASSIST' => 'assists', 'TURNOVER' => 'turnovers', 'BLOCK' => 'blocks', 'STEAL' => 'steals', 'FOUL' => 'fouls'] as $action => $field) {
            if ($class === $action) {
                $increment($field);
            }
        }
    }

    private function score(string $text): int
    {
        $this->require(preg_match('/\A([0-9]{1,3})(?: \([+-][0-9]{1,3}\))?\z/', $text, $parts) === 1, 'Malformed printed score.');

        return (int) $parts[1];
    }

    private function text(?\DOMNode $node): string
    {
        return trim(preg_replace('/\s+/u', ' ', $node?->textContent ?? ''));
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}
