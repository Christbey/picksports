<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use RuntimeException;

/** Exact retained observation only; geometry correspondence never assigns an aggregate credit. */
final class CfbPlayerCreditCorrespondence
{
    private const OBSERVATIONS = [
        '401858315' => ['bytes' => 990441, 'passer' => '5164313', 'receiver' => '5075390', 'start' => 45, 'end' => 44,
            'text_sha256' => 'd4d871a7e7755f8d99ed115489ada84cf5184266a28351ba8329cab21a1c2b29'],
        '401874049' => ['bytes' => 1023503, 'passer' => '5146726', 'receiver' => '5219572', 'start' => 34, 'end' => 31,
            'text_sha256' => 'abdac8d116a5a6660e136c895bf6b6c6cf45d17b3a7ef96e57f1ac3a1dd5b754'],
    ];

    public function inspect(Game $game, ?array $candidate = null): array
    {
        $policy = config('cfb_player_credit_source_admission.cases.'.$game->espn_event_id.'.correspondence');
        $pin = self::OBSERVATIONS[$game->espn_event_id] ?? null;
        $this->need(is_array($pin) && is_array($policy), 'Unknown correspondence owner.');
        if ($candidate === null) {
            $file = ProviderSourceFile::on($game->getConnectionName())->where('provider', 'espn')->where('dataset', 'cfb_plays')
                ->where('sha256', $policy['provider_play_archive_sha256'])->firstOrFail();
            $this->need((int) data_get($file->metadata, 'game_id') === (int) $game->id && $file->content_type === 'application/json', 'Correspondence registration owner differs.');
            $bytes = app(Inspection::class)->body($file);
            $registration = ['state' => 'verified_existing', 'source_file_id' => $file->id];
        } else {
            $this->need(array_keys($candidate) === ['bytes', 'url'] && is_string($candidate['bytes'])
                && $candidate['url'] === 'https://sports.core.api.espn.com/v2/sports/football/leagues/college-football/events/'.$game->espn_event_id.'/competitions/'.$game->espn_event_id.'/plays?limit=300', 'Correspondence candidate URL differs.');
            $bytes = $candidate['bytes'];
            $registration = ['state' => 'none', 'source_file_id' => null];
        }
        $this->need(strlen($bytes) === $pin['bytes'] && hash('sha256', $bytes) === $policy['provider_play_archive_sha256'], 'Correspondence exact body differs.');
        $payload = json_decode($bytes, true, 128, JSON_THROW_ON_ERROR);
        $items = $payload['items'] ?? null;
        $this->need(is_array($items) && count($items) > 0 && count($items) <= 500, 'Bounded raw correspondence collection required.');
        $matches = collect($items)->where('id', $policy['play_id']);
        $this->need($matches->count() === 1, 'Unique reviewed raw play required.');
        $play = $matches->first();
        $this->need(str_contains((string) ($play['$ref'] ?? ''), '/events/'.$game->espn_event_id.'/competitions/'.$game->espn_event_id.'/plays/'.$policy['play_id'])
            && data_get($play, 'period.number') === $policy['period'] && data_get($play, 'clock.displayValue') === $policy['provider_clock']
            && data_get($play, 'start.down') === $policy['down'] && data_get($play, 'start.distance') === $policy['distance']
            && data_get($play, 'start.yardsToEndzone') === $pin['start'] && data_get($play, 'end.yardsToEndzone') === $pin['end']
            && ($play['statYardage'] ?? null) === $policy['yards'] && ($play['isPenalty'] ?? null) === false && ($play['scoringPlay'] ?? null) === false
            && hash('sha256', $play['text'] ?? '') === $pin['text_sha256'], 'Reviewed provider geometry/clock/prose/flags differ.');
        foreach (['passer', 'receiver'] as $role) {
            $participants = collect($play['participants'] ?? [])->where('type', $role);
            $ref = data_get($participants->first(), 'athlete.$ref');
            $this->need($participants->count() === 1 && is_string($ref)
                && preg_match('~/seasons/2026/athletes/([0-9]+)(?:\\?|$)~', $ref, $id) === 1 && $id[1] === $pin[$role], 'Reviewed raw participant conflict differs.');
        }
        if (isset($policy['home_score'])) {
            $this->need($play['homeScore'] === $policy['home_score'] && $play['awayScore'] === $policy['away_score'], 'Correspondence raw score differs.');
        }

        return ['document' => ['source_sha256' => $policy['provider_play_archive_sha256'], 'bytes' => $pin['bytes'], 'event_id' => (string) $game->espn_event_id,
            'play_id' => $policy['play_id'], 'prose_sha256' => $pin['text_sha256'], 'provider_clock' => $policy['provider_clock'],
            'raw_participants' => ['passer' => $pin['passer'], 'receiver' => $pin['receiver']], 'authority' => 'bounded_geometry_not_aggregate_causality_not_raw_credit_correction'],
            'registration' => $registration];
    }

    private function need(bool $value, string $reason): void
    {
        if (! $value) {
            throw new RuntimeException($reason);
        }
    }
}
