<?php

namespace App\Services\NFL\Research;

use Illuminate\Support\Arr;

class ResearchClaimGrounding
{
    public const APPLICATION_PREFIXES = [
        'analysis_context.final_forecast.', 'analysis_context.season_evidence.',
        'analysis_context.quarterbacks.', 'synced_market.', 'synced_weather.',
    ];

    public const MAX_DIAGNOSTIC_ENTRIES = 32;

    public const MAX_DIAGNOSTIC_BYTES = 8192;

    public const MAX_REFERENCE_PATHS = 160;

    public const MAX_CATALOG_BYTES = 16384;

    /** The prompt receives existing non-null scalar paths, never another copy of their values. */
    public function referenceCatalog(array $input): array
    {
        $references = [];
        $truncated = false;
        foreach (self::APPLICATION_PREFIXES as $prefix) {
            $root = substr($prefix, 0, -1);
            $value = data_get($input, $root);
            $queue = [[$root, $value, 0]];
            $budget = $root === 'analysis_context.season_evidence' ? 96 : 24;
            $selected = 0;
            $visited = 0;
            while ($queue !== [] && $visited++ < 512) {
                [$path, $value, $depth] = array_shift($queue);
                if ($depth > 12 || strlen($path) > 192) {
                    $truncated = true;

                    continue;
                }
                if (is_array($value)) {
                    if (count($value) > 512) {
                        $value = array_slice($value, 0, 512, true);
                        $truncated = true;
                    }
                    ksort($value);
                    foreach ($value as $key => $child) {
                        // Trace IDs stay in the packet; reserve citations for actual result/split values.
                        if ($root === 'analysis_context.season_evidence' && $key === 'game_ids') {
                            continue;
                        }
                        if ((is_string($key) || is_int($key)) && preg_match('/\A[A-Za-z0-9_]+\z/D', (string) $key)) {
                            if (count($queue) >= 512) {
                                $truncated = true;
                                break;
                            }
                            $queue[] = [$path.'.'.$key, $child, $depth + 1];
                        }
                    }

                    continue;
                }
                if ($path === $root || $value === null || ! is_scalar($value)) {
                    continue;
                }
                if ($selected >= $budget || count($references) >= self::MAX_REFERENCE_PATHS
                    || strlen(json_encode([...$references, $path], JSON_THROW_ON_ERROR)) > self::MAX_CATALOG_BYTES - 1024) {
                    $truncated = true;

                    continue;
                }
                $references[] = $path;
                $selected++;
            }
            $truncated = $truncated || $queue !== [];
        }

        return ['version' => 2, 'allowed_prefixes' => self::APPLICATION_PREFIXES, 'references' => $references, 'truncated' => $truncated];
    }

    public function apply(array $decoded, array $input): array
    {
        $quality = ['version' => 1, 'verified_claims' => 0, 'rejected_claims' => 0, 'unverified_questions' => 0];
        $diagnostics = ['version' => 1, 'entries' => [], 'omitted_entries' => 0];
        if (isset($decoded['decision_research']) && ! is_array($decoded['decision_research'])) {
            $this->diagnose($diagnostics, 'decision_research', 0, 'malformed_section', null);
            $quality['rejected_claims']++;
            $decoded['decision_research'] = [];
        }
        foreach (['facts', 'supporting', 'opposing', 'prop_angles', 'unresolved'] as $section) {
            $rows = $section === 'facts' ? ($decoded['facts'] ?? []) : ($decoded['decision_research'][$section] ?? []);
            if (! is_array($rows)) {
                $this->diagnose($diagnostics, $section, 0, 'malformed_section', null);
                $quality['rejected_claims']++;
                $rows = [];
            }
            $kept = [];
            $position = 0;
            foreach ($rows as $row) {
                if ($position >= 128) {
                    $quality['rejected_claims'] += count($rows) - $position;
                    $this->diagnose($diagnostics, $section, $position, 'section_limit_exceeded', null);
                    break;
                }
                $reason = is_array($row) ? $this->rejectionReason($row, $input) : 'malformed_claim';
                $valid = $reason === null;
                if (! $valid) {
                    $this->diagnose($diagnostics, $section, $position, $reason, is_array($row) ? $row : null);
                    $position++;
                    if ($section !== 'unresolved' || ! is_array($row) || $reason === 'oversized_provenance') {
                        $quality['rejected_claims']++;

                        continue;
                    }
                    $quality['unverified_questions']++;
                    $row['evidence_status'] = 'unverified_question';
                } else {
                    $position++;
                    $quality['verified_claims']++;
                    $row['evidence_status'] = 'reference_verified';
                    if (($row['evidence_kind'] ?? null) === 'application') {
                        if ($section === 'facts') {
                            $row['source_urls'] = [];
                        } else {
                            $row['source_url'] = '';
                        }
                    }
                }
                // A numerical model forecast is context, never its own corroboration.
                if (in_array($section, ['supporting', 'opposing'], true)
                    && ($row['evidence_kind'] ?? null) === 'application'
                    && ! str_starts_with($row['evidence_reference'] ?? '', 'analysis_context.season_evidence.')) {
                    $decoded['decision_research']['model_context'][] = $row;

                    continue;
                }
                if ($section === 'unresolved' && $valid) {
                    $row = $this->quarterbackQuestion($row, $input);
                }
                $kept[] = $row;
            }
            if ($section === 'facts') {
                $decoded['facts'] = $kept;
            } else {
                $decoded['decision_research'][$section] = $kept;
            }
        }
        while (strlen(json_encode($diagnostics, JSON_THROW_ON_ERROR)) > self::MAX_DIAGNOSTIC_BYTES && $diagnostics['entries'] !== []) {
            array_pop($diagnostics['entries']);
            $diagnostics['omitted_entries']++;
        }
        $quality['grounding_diagnostics'] = $diagnostics;
        $decoded['analysis_quality'] = $quality;

        return $decoded;
    }

    /** Stable structural reasons only: no claim, excerpt, URL, or arbitrary provider text is retained. */
    private function diagnose(array &$diagnostics, string $section, int $position, string $reason, ?array $row): void
    {
        if (count($diagnostics['entries']) >= self::MAX_DIAGNOSTIC_ENTRIES) {
            $diagnostics['omitted_entries']++;

            return;
        }
        $reference = $row['evidence_reference'] ?? null;
        $document = $row['document_id'] ?? null;
        $diagnostics['entries'][] = [
            'section' => $section, 'index' => $position, 'reason' => $reason,
            'document_id' => is_int($document) && $document > 0 ? $document : null,
            'reference_sha256' => is_string($reference) && strlen($reference) <= 256 ? hash('sha256', $reference) : null,
        ];
    }

    private function rejectionReason(array $row, array $input): ?string
    {
        foreach (['evidence_reference' => 256, 'evidence_excerpt' => 65536, 'source_url' => 8192, 'document_id' => 64] as $field => $maximum) {
            if (is_string($row[$field] ?? null) && strlen($row[$field]) > $maximum) {
                return 'oversized_provenance';
            }
        }
        if (is_array($row['source_urls'] ?? null) && (count($row['source_urls']) > 8
            || array_any($row['source_urls'], fn ($url) => is_string($url) && strlen($url) > 8192))) {
            return 'oversized_provenance';
        }
        if (($row['evidence_kind'] ?? null) === 'application') {
            $ref = $row['evidence_reference'] ?? '';
            if (! is_string($ref)) {
                return 'malformed_application_reference';
            }
            if (strlen($ref) > 256) {
                return 'oversized_provenance';
            }
            $allowed = array_any(self::APPLICATION_PREFIXES, fn ($prefix) => str_starts_with($ref, $prefix));
            if (! $allowed) {
                return 'unsupported_application_reference';
            }

            return Arr::has($input, $ref) && data_get($input, $ref) !== null ? null : 'application_reference_missing_or_null';
        }
        $id = $row['document_id'] ?? null;
        if ((! is_int($id) && ! is_string($id)) || (string) $id === '') {
            return 'document_identity_missing';
        }
        if (strlen((string) $id) > 64) {
            return 'oversized_provenance';
        }
        $document = collect($input['official_documents'] ?? [])->first(fn ($doc) => is_array($doc) && (string) ($doc['id'] ?? '') === (string) $id);
        if (! $document) {
            return 'document_not_in_packet';
        }
        $excerpt = $row['evidence_excerpt'] ?? '';
        $urls = $row['source_urls'] ?? [$row['source_url'] ?? null];
        if (! is_string($excerpt) || ! is_array($urls)) {
            return 'malformed_document_provenance';
        }
        if (strlen($excerpt) > 65536 || count($urls) > 8
            || array_any($urls, fn ($url) => is_string($url) && strlen($url) > 8192)) {
            return 'oversized_provenance';
        }
        if (! in_array($document['url'] ?? null, $urls, true)) {
            return 'document_url_mismatch';
        }
        $excerpt = $this->text($excerpt);
        if (mb_strlen($excerpt) < 12) {
            return 'document_excerpt_missing_or_short';
        }

        return str_contains($this->text($document['text'] ?? ''), $excerpt) ? null : 'document_excerpt_not_found';
    }

    private function quarterbackQuestion(array $row, array $input): array
    {
        if (! in_array((string) ($input['season_type'] ?? ''), ['2', '3'], true)
            || ! in_array($row['reason_code'] ?? null, ['model_input_conflict', 'material_availability', 'source_gap'], true)) {
            return $row;
        }
        $projected = $row['projected_player'] ?? null;
        $reported = $row['reported_player'] ?? null;
        $quarterbacks = collect(data_get($input, 'analysis_context.quarterbacks', []));
        $side = $quarterbacks->search(fn ($qb) => $projected && $this->text($qb['projected_player'] ?? '') === $this->text($projected));
        $qb = $side === false ? null : $quarterbacks->get($side);
        $injured = collect($input['synced_injuries'] ?? [])->contains(fn ($injury) => ! empty($qb['player_id'])
            && (string) ($injury['player_id'] ?? '') === (string) $qb['player_id']);
        $unavailable = collect($input['verified_availability'] ?? [])->contains(fn ($fact) => ! empty($qb['player_id'])
            && (string) ($fact['player_id'] ?? '') === (string) $qb['player_id'] && ($fact['status'] ?? null) === 'Out');
        // A projected name or unconfirmed-identity flag alone cannot establish a personnel change.
        // Require explicit availability inputs; historical or incomplete packets retain their holds.
        $identityOnly = ($row['reason_code'] ?? null) === 'model_input_conflict'
            && ($row['evidence_kind'] ?? null) === 'application'
            && in_array($row['concern_type'] ?? null, ['starter_change', 'other'], true)
            && in_array($side, ['home', 'away'], true)
            && in_array($row['evidence_reference'] ?? null, [
                "analysis_context.quarterbacks.{$side}.identity_status",
                "analysis_context.quarterbacks.{$side}.projected_player",
            ], true)
            && ! empty($qb['player_id'])
            && ($qb['identity_status'] ?? null) === 'projected_not_confirmed_starter'
            && ($qb['unavailable'] ?? null) === false
            && array_key_exists('designation', $qb) && $qb['designation'] === null
            && is_array($input['synced_injuries'] ?? null) && is_array($input['verified_availability'] ?? null)
            && ! collect($input['synced_injuries'])->contains(fn ($injury) => $this->text((string) ($injury['player_name'] ?? '')) === $this->text($projected))
            && ! collect($input['verified_availability'])->contains(fn ($fact) => ((string) ($fact['player_id'] ?? '') === (string) $qb['player_id']
                || $this->text((string) ($fact['player_name'] ?? '')) === $this->text($projected))
                && $this->text((string) ($fact['status'] ?? '')) !== 'available');
        if (! $injured && ! $unavailable && $qb !== null && (($row['concern_type'] ?? null) === 'routine_confirmation' || $identityOnly)
            && (! $reported || $this->text($projected) === $this->text($reported))) {
            $row['reason_code'] = 'routine_starter_confirmation';
        }

        return $row;
    }

    private function text(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));
    }
}
