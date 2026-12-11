<?php

use App\AI\Agents\NflGameContextResearchAgent;
use App\Models\NFL\Game;
use App\Models\NFL\Team;
use App\Models\NFL\TeamStat;
use App\Models\SportsGameContextReport;
use App\Services\NFL\NflWebContextResearchService;
use App\Services\NFL\OpenAiNflGameContextResearchClient;
use App\Services\NFL\Research\EvidencePacket;
use App\Services\NFL\Research\ResearchAnalysisContext;
use App\Services\NFL\Research\ResearchClaimGrounding;
use App\Services\NFL\Research\ResearchRefreshPolicy;
use App\Services\NFL\Research\ResearchUncertaintyPolicy;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\ObjectSchema;

uses()->group('nfl', 'ai');

it('supplies only completed current regular season results before the target and observation cutoff', function () {
    $this->travelTo(now()->setDate(2026, 10, 24)->startOfDay());
    $home = Team::factory()->create();
    $away = Team::factory()->create();
    $base = ['home_team_id' => $home->id, 'away_team_id' => $away->id, 'season' => 2026, 'season_type' => 2,
        'status' => 'STATUS_FINAL', 'game_date' => '2026-10-20', 'game_time' => '17:00:00', 'home_score' => 30, 'away_score' => 20, 'neutral_site' => false];
    $prior = Game::factory()->create($base);
    TeamStat::factory()->create(['game_id' => $prior->id, 'team_id' => $home->id, 'total_yards' => 400, 'rushing_yards' => null]);
    foreach ([['season' => 2025], ['season_type' => 1], ['status' => 'STATUS_SCHEDULED'], ['game_date' => '2026-10-25'], ['home_score' => null]] as $excluded) {
        Game::factory()->create([...$base, ...$excluded]);
    }
    $target = Game::factory()->create([...$base, 'game_date' => '2026-10-25', 'status' => 'STATUS_SCHEDULED']);
    $context = app(ResearchAnalysisContext::class)->forGame($target, ['predicted_spread' => 4.5]);
    $team = $context['season_evidence']['teams']['home'];
    expect($team['games'])->toBe(1)->and($team['game_ids'])->toBe([$prior->id])
        ->and($team['scoring_margin'])->toBe(10.0)->and($team['total_yards']['per_game'])->toBe(400.0)
        ->and($team['rushing_yards']['per_game'])->toBeNull()->and($team['rushing_yards']['sample_size'])->toBe(0)
        ->and($context['season_evidence']['teams']['away']['stat_coverage_games'])->toBe(0);
    expect($team['last_five']['game_ids'])->toBe([$prior->id])
        ->and($team['last_five']['first_game_date'])->toBe('2026-10-20')
        ->and($team['same_venue_role']['wins'])->toBe(1);
    // A historical target must also exclude completed results after its kickoff.
    $target->game_date = '2026-10-19';
    expect(app(ResearchAnalysisContext::class)->forGame($target, [])['season_evidence']['teams']['home']['games'])->toBe(0);
});

function groundedResearchInput(): array
{
    return ['season_type' => 2, 'official_documents' => [['id' => 7, 'url' => 'https://team.example/news', 'text' => 'The coach confirmed Jordan Love will start Sunday.']],
        'analysis_context' => ['quarterbacks' => ['away' => ['projected_player' => 'Jordan Love']],
            'final_forecast' => ['predicted_spread' => 4.5], 'season_evidence' => ['teams' => ['home' => ['games' => 6]]]]];
}

function groundedResearchClaim(): array
{
    return ['claim' => 'Jordan Love will start.', 'source_url' => 'https://team.example/news', 'evidence_kind' => 'document',
        'document_id' => 7, 'evidence_excerpt' => 'Jordan Love will start Sunday.', 'evidence_reference' => null];
}

it('rejects unrelated citations and fabricated passages while preserving unresolved questions', function () {
    $valid = groundedResearchClaim();
    $invalid = [...$valid, 'evidence_excerpt' => 'Jordan Love is ruled out for Sunday.'];
    $result = app(ResearchClaimGrounding::class)->apply(['facts' => [], 'decision_research' => [
        'supporting' => [$valid, $invalid, [...$valid, 'document_id' => 8]],
        'unresolved' => [[...$invalid, 'blocking' => true, 'scope' => 'game', 'reason_code' => 'material_availability']],
    ]], groundedResearchInput());
    expect($result['decision_research']['supporting'])->toHaveCount(1)
        ->and($result['analysis_quality']['rejected_claims'])->toBe(2)
        ->and($result['decision_research']['unresolved'][0]['blocking'])->toBeTrue()
        ->and($result['decision_research']['unresolved'][0]['evidence_status'])->toBe('unverified_question');
});

it('separates a model projection from independent completed-game evidence', function () {
    $base = ['claim' => 'Internal evidence', 'evidence_kind' => 'application', 'source_url' => '', 'document_id' => null, 'evidence_excerpt' => null];
    $result = app(ResearchClaimGrounding::class)->apply(['decision_research' => ['supporting' => [
        [...$base, 'evidence_reference' => 'analysis_context.final_forecast.predicted_spread'],
        [...$base, 'source_url' => 'https://team.example/news', 'evidence_reference' => 'analysis_context.season_evidence.teams.home.games'],
        [...$base, 'evidence_reference' => 'invented.record'],
    ]]], groundedResearchInput());
    expect($result['decision_research']['supporting'])->toHaveCount(1)
        ->and($result['decision_research']['supporting'][0]['source_url'])->toBe('')
        ->and($result['decision_research']['model_context'])->toHaveCount(1)
        ->and($result['analysis_quality']['rejected_claims'])->toBe(1);
});

it('distinguishes confirming the same starter from injury or a different starter', function (string $concern, ?string $reported, bool $blocking, string $reason = 'model_input_conflict') {
    $row = [...groundedResearchClaim(), 'reason_code' => $reason, 'scope' => 'game', 'blocking' => true,
        'concern_type' => $concern, 'projected_player' => 'Jordan Love', 'reported_player' => $reported];
    $result = app(ResearchClaimGrounding::class)->apply(['decision_research' => ['unresolved' => [$row]]], groundedResearchInput());
    $item = app(ResearchUncertaintyPolicy::class)->normalize($result['decision_research']['unresolved'][0]);
    expect($item['blocking'])->toBe($blocking);
})->with([
    'same starter confirmed' => ['routine_confirmation', 'Jordan Love', false],
    'routine announcement absent' => ['routine_confirmation', null, false],
    'routine announcement misclassified as source gap' => ['routine_confirmation', null, false, 'source_gap'],
    'different starter' => ['starter_change', 'Other Quarterback', true],
    'specific injury' => ['injury', 'Jordan Love', true],
    'conflicting report despite routine label' => ['routine_confirmation', 'Other Quarterback', true],
]);

it('preserves document-backed injury and different-starter guards without clearing a mislabeled question by name alone', function (string $concern, ?string $reported, string $text, string $excerpt, bool $blocking) {
    $input = groundedResearchInput();
    $input['official_documents'][0]['text'] = $text;
    $input['analysis_context']['quarterbacks']['away'] = ['player_id' => 42, 'projected_player' => 'Jordan Love',
        'identity_status' => 'projected_not_confirmed_starter', 'designation' => null, 'unavailable' => false];
    $input['synced_injuries'] = $input['verified_availability'] = [];
    $row = [...groundedResearchClaim(), 'evidence_excerpt' => $excerpt, 'reason_code' => 'model_input_conflict',
        'scope' => 'game', 'blocking' => true, 'concern_type' => $concern,
        'projected_player' => 'Jordan Love', 'reported_player' => $reported];

    $result = app(ResearchClaimGrounding::class)->apply(['decision_research' => ['unresolved' => [$row]]], $input);
    $item = app(ResearchUncertaintyPolicy::class)->normalize($result['decision_research']['unresolved'][0]);

    expect($item['blocking'])->toBe($blocking)
        ->and($item['reason_code'])->toBe($blocking ? 'model_input_conflict' : 'routine_starter_confirmation');
})->with([
    'sourced same starter correctly classified' => ['routine_confirmation', 'Jordan Love', 'Jordan Love will start Sunday.', 'Jordan Love will start Sunday.', false],
    'same names alone do not clear a claimed change' => ['starter_change', 'Jordan Love', 'Jordan Love will start Sunday.', 'Jordan Love will start Sunday.', true],
    'same player with a sourced injury' => ['injury', 'Jordan Love', 'Jordan Love is questionable with a knee injury.', 'Jordan Love is questionable with a knee injury.', true],
    'injury passage despite same-player change label' => ['starter_change', 'Jordan Love', 'Jordan Love is questionable with a knee injury.', 'Jordan Love is questionable with a knee injury.', true],
    'different sourced starter' => ['starter_change', 'Other Quarterback', 'Other Quarterback will start Sunday.', 'Other Quarterback will start Sunday.', true],
    'unmatched confirmation passage' => ['routine_confirmation', 'Jordan Love', 'The official game designation has not been published.', 'Jordan Love will start Sunday.', true],
]);

it('does not turn a bare unconfirmed starter reference into a personnel conflict', function (string $reference, string $case) {
    $input = groundedResearchInput();
    $input['analysis_context']['quarterbacks']['away'] = ['player_id' => 42, 'projected_player' => 'Jordan Love',
        'identity_status' => 'projected_not_confirmed_starter', 'designation' => null, 'unavailable' => false];
    $input['synced_injuries'] = $input['verified_availability'] = [];
    $row = ['claim' => 'The projected starter has not been officially confirmed.', 'evidence_kind' => 'application',
        'evidence_reference' => $reference, 'document_id' => null, 'evidence_excerpt' => null, 'source_url' => '',
        'reason_code' => 'model_input_conflict', 'scope' => 'game', 'blocking' => false,
        'concern_type' => 'starter_change', 'projected_player' => 'Jordan Love', 'reported_player' => null];

    match ($case) {
        'different starter' => $row['reported_player'] = 'Other Quarterback',
        'injury concern' => $row['concern_type'] = 'injury',
        'preseason' => $input['season_type'] = 1,
        'active injury' => $input['synced_injuries'] = [['player_id' => 42, 'status' => 'Questionable']],
        'verified injury' => $input['verified_availability'] = [['player_id' => 42, 'status' => 'Questionable']],
        'named injury' => $input['synced_injuries'] = [['player_id' => null, 'player_name' => 'Jordan Love', 'status' => 'Questionable']],
        'named verified injury' => $input['verified_availability'] = [['player_id' => null, 'player_name' => 'Jordan Love', 'status' => 'Questionable']],
        'unavailable' => $input['analysis_context']['quarterbacks']['away']['unavailable'] = true,
        'designation' => $input['analysis_context']['quarterbacks']['away']['designation'] = 'questionable',
        'unknown player' => $input['analysis_context']['quarterbacks']['away']['player_id'] = null,
        'wrong player' => $row['projected_player'] = 'Other Quarterback',
        'wrong side' => $input['analysis_context']['quarterbacks']['home'] = ['projected_player' => 'Other Quarterback'],
        default => null,
    };
    if ($case === 'missing availability') {
        unset($input['verified_availability']);
    }
    $result = app(ResearchClaimGrounding::class)->apply(['decision_research' => ['unresolved' => [$row]]], $input);
    $item = app(ResearchUncertaintyPolicy::class)->normalize($result['decision_research']['unresolved'][0]);

    expect($item['reason_code'])->toBe($case === 'clear' ? 'routine_starter_confirmation' : 'model_input_conflict')
        ->and($item['blocking'])->toBe($case !== 'clear');
})->with([
    'unconfirmed identity' => ['analysis_context.quarterbacks.away.identity_status', 'clear'],
    'projected player' => ['analysis_context.quarterbacks.away.projected_player', 'clear'],
    ...collect(['different starter', 'injury concern', 'preseason', 'active injury', 'verified injury', 'named injury', 'named verified injury', 'unavailable', 'designation', 'unknown player', 'wrong player', 'missing availability'])
        ->mapWithKeys(fn ($case) => [$case => ['analysis_context.quarterbacks.away.identity_status', $case]])->all(),
    'other reference' => ['analysis_context.final_forecast.predicted_spread', 'other reference'],
    'wrong side' => ['analysis_context.quarterbacks.home.projected_player', 'wrong side'],
]);

it('does not reinterpret an ungrounded quarterback conflict or preseason participation', function () {
    foreach ([[2, 'fabricated passage'], [1, 'Jordan Love will start Sunday.']] as [$seasonType, $excerpt]) {
        $row = [...groundedResearchClaim(), 'evidence_excerpt' => $excerpt, 'reason_code' => 'model_input_conflict', 'scope' => 'game', 'blocking' => true,
            'concern_type' => 'routine_confirmation', 'projected_player' => 'Jordan Love', 'reported_player' => 'Jordan Love'];
        $result = app(ResearchClaimGrounding::class)->apply(['decision_research' => ['unresolved' => [$row]]], [...groundedResearchInput(), 'season_type' => $seasonType]);
        expect($result['decision_research']['unresolved'][0]['reason_code'])->toBe('model_input_conflict');
    }
});

it('retains a quarterback hold when synced evidence contains an active injury despite a routine label', function () {
    $input = groundedResearchInput();
    $input['analysis_context']['quarterbacks']['away']['player_id'] = 42;
    $input['synced_injuries'] = [['player_id' => 42, 'status' => 'Questionable']];
    $row = [...groundedResearchClaim(), 'reason_code' => 'material_availability', 'scope' => 'game', 'blocking' => true,
        'concern_type' => 'routine_confirmation', 'projected_player' => 'Jordan Love', 'reported_player' => 'Jordan Love'];
    $result = app(ResearchClaimGrounding::class)->apply(['decision_research' => ['unresolved' => [$row]]], $input);
    expect($result['decision_research']['unresolved'][0]['reason_code'])->toBe('material_availability');
});

it('reports grounding quality separately from prediction performance without treating legacy reports as audited', function () {
    $this->travelTo(now()->setDate(2026, 10, 24));
    foreach ([[1, 2], [2, 5]] as [$game, $rejected]) {
        SportsGameContextReport::create(['sport' => 'nfl', 'game_id' => $game, 'status' => 'partial',
            'prompt_version' => 'v3', 'input_hash' => hash('sha256', (string) $game), 'researched_at' => now(),
            'raw_payload' => ['analysis_quality' => ['version' => 1, 'verified_claims' => 3, 'rejected_claims' => $rejected, 'unverified_questions' => 1]]]);
    }
    expect(Artisan::call('nfl:research-evaluation'))->toBe(0);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($output['research_quality']['audited_reports'])->toBe(2)
        ->and($output['research_quality']['rejected_claims'])->toBe(7);
});

it('reuses grounded unchanged conditional research without clearing its readiness hold', function () {
    $game = new Game(['game_date' => now()->addDay()->toDateString(), 'game_time' => '20:00:00']);
    $game->id = 42;
    $report = new SportsGameContextReport(['sport' => 'nfl', 'game_id' => $game->id, 'status' => 'partial', 'researched_at' => now(), 'expires_at' => now()->addHour(),
        'raw_payload' => ['research_fingerprint' => 'evidence', 'candidate_hash' => 'forecast',
            'analysis_quality' => ['version' => 1, 'rejected_claims' => 0, 'unverified_questions' => 0],
            'decision_research' => ['supporting' => [['claim' => 'Support']], 'opposing' => [['claim' => 'Oppose']],
                'unresolved' => [['blocking' => true, 'evidence_status' => 'reference_verified']]]]]);
    $policy = app(ResearchRefreshPolicy::class);
    expect($policy->reusable($report, $game, 'evidence', 'forecast'))->toBeTrue()
        ->and($policy->current($report, $game, 'evidence', 'forecast'))->toBeFalse()
        ->and($policy->reusable($report, $game, 'new_evidence', 'forecast'))->toBeFalse()
        ->and($policy->reusable($report, $game, 'evidence', 'new_forecast'))->toBeFalse();
    $payload = $report->raw_payload;
    $payload['analysis_quality']['unverified_questions'] = 1;
    $report->raw_payload = $payload;
    expect($policy->reusable($report, $game, 'evidence', 'forecast'))->toBeFalse();
});

it('runs grounding through report persistence and holds a response containing a fabricated passage', function (bool $web) {
    Http::preventStrayRequests();
    config(['nfl_research.web_search_enabled' => $web,
        'ai.features.nfl_game_context_research.enabled' => true,
        'ai.features.nfl_game_context_research.require_provider_citations' => false]);
    $game = Game::factory()->create(['home_team_id' => Team::factory(), 'away_team_id' => Team::factory(),
        'season' => 2026, 'season_type' => 2, 'game_date' => now()->addDay()->toDateString(), 'status' => 'STATUS_SCHEDULED']);
    $input = groundedResearchInput();
    $packet = ['documents' => [[...$input['official_documents'][0], 'team' => $game->homeTeam->abbreviation, 'title' => 'Starter report', 'content_hash' => 'test']],
        'availability' => [], 'holds' => [], 'source_coverage' => []];
    $packet['documents'][] = [...$packet['documents'][0], 'id' => 8, 'team' => $game->awayTeam->abbreviation];
    $this->partialMock(EvidencePacket::class, fn ($mock) => $mock->shouldReceive('forGame')->andReturn($packet));
    $claim = groundedResearchClaim();
    NflGameContextResearchAgent::fake([[
        'analysis_contract_version' => 1, 'status' => 'ready', 'confidence' => 70, 'summary' => 'Conditional analysis.',
        'decision_review' => ['strongest_counterargument' => 'Small sample.', 'reversal_conditions' => ['Different starter announced.'], 'already_priced_into_model' => []],
        'sources' => [['url' => $claim['source_url'], 'title' => 'Starter report', 'source_type' => 'official']],
        'facts' => [[...$claim, 'source_urls' => [$claim['source_url']], 'category' => 'quarterback', 'team_side' => 'both', 'certainty' => 'confirmed']],
        'decision_research' => ['supporting' => [$claim, [...$claim, 'evidence_excerpt' => 'Fabricated injury statement.']],
            'opposing' => [$claim], 'unresolved' => [], 'prop_angles' => []],
    ]])->preventStrayPrompts();
    $result = app(NflWebContextResearchService::class)->research($game);
    NflGameContextResearchAgent::assertPrompted(function ($prompt) use ($web) {
        $schema = (new ObjectSchema($prompt->agent->schema(new JsonSchemaTypeFactory)))->toArray();
        $provenance = $schema['properties']['facts']['items']['properties'];
        expect(isset($provenance['document_id']['enum']))->toBe(! $web);
        if (! $web) {
            expect($provenance['document_id']['enum'])->toBe([null, 7, 8])
                ->and($provenance['evidence_reference']['enum'])->toContain(null, 'analysis_context.season_evidence.season_type');
        }

        return true;
    });
    $report = $result['report']->fresh();
    expect($report->status)->toBe('partial')
        ->and($report->raw_payload['analysis_quality']['rejected_claims'])->toBe(1)
        ->and($report->raw_payload['decision_research']['supporting'])->toHaveCount(1)
        ->and($report->raw_payload['decision_review']['reversal_conditions'])->toBe(['Different starter announced.'])
        ->and($report->raw_payload['analysis_context']['season_evidence']['season_type'])->toBe(2)
        ->and($report->risk_flags)->toContain('claim_grounding_failed');
})->with([false, true]);

it('retains stable private structural rejection reasons before invalid claims are dropped', function (mixed $row, string $reason) {
    $result = app(ResearchClaimGrounding::class)->apply(['decision_research' => ['supporting' => [$row]]], groundedResearchInput());
    $diagnostics = $result['analysis_quality']['grounding_diagnostics'];
    expect($result['analysis_quality']['rejected_claims'])->toBe(1)
        ->and($result['decision_research']['supporting'])->toBe([])
        ->and($diagnostics['entries'][0]['section'])->toBe('supporting')
        ->and($diagnostics['entries'][0]['index'])->toBe(0)
        ->and($diagnostics['entries'][0]['reason'])->toBe($reason)
        ->and(json_encode($diagnostics))->not->toContain('PRIVATE_CLAIM', 'PRIVATE_EXCERPT', 'PRIVATE_URL', 'PRIVATE_REFERENCE');
})->with([
    'unsupported reference' => [['claim' => 'PRIVATE_CLAIM', 'evidence_kind' => 'application', 'evidence_reference' => 'PRIVATE_REFERENCE'], 'unsupported_application_reference'],
    'missing value' => [['claim' => 'PRIVATE_CLAIM', 'evidence_kind' => 'application', 'evidence_reference' => 'analysis_context.final_forecast.missing'], 'application_reference_missing_or_null'],
    'malformed reference' => [['claim' => 'PRIVATE_CLAIM', 'evidence_kind' => 'application', 'evidence_reference' => []], 'malformed_application_reference'],
    'application reference is not document identity' => [['claim' => 'PRIVATE_CLAIM', 'evidence_kind' => 'document', 'evidence_reference' => 'analysis_context.season_evidence.teams.home.games'], 'document_identity_missing'],
    'document identity is not an application reference' => [['claim' => 'PRIVATE_CLAIM', 'evidence_kind' => 'application', 'document_id' => 7, 'evidence_reference' => 'PRIVATE_REFERENCE'], 'unsupported_application_reference'],
    'missing identity' => [['claim' => 'PRIVATE_CLAIM', 'evidence_kind' => 'document'], 'document_identity_missing'],
    'unknown document' => [['claim' => 'PRIVATE_CLAIM', 'evidence_kind' => 'document', 'document_id' => 999], 'document_not_in_packet'],
    'wrong URL' => [['claim' => 'PRIVATE_CLAIM', 'document_id' => 7, 'source_url' => 'PRIVATE_URL', 'evidence_excerpt' => 'PRIVATE_EXCERPT'], 'document_url_mismatch'],
    'short excerpt' => [['claim' => 'PRIVATE_CLAIM', 'document_id' => 7, 'source_url' => 'https://team.example/news', 'evidence_excerpt' => 'short'], 'document_excerpt_missing_or_short'],
    'fabricated excerpt' => [['claim' => 'PRIVATE_CLAIM', 'document_id' => 7, 'source_url' => 'https://team.example/news', 'evidence_excerpt' => 'PRIVATE_EXCERPT'], 'document_excerpt_not_found'],
    'malformed provenance' => [['claim' => 'PRIVATE_CLAIM', 'document_id' => 7, 'source_urls' => 'PRIVATE_URL', 'evidence_excerpt' => 'PRIVATE_EXCERPT'], 'malformed_document_provenance'],
    'malformed row' => ['PRIVATE_CLAIM', 'malformed_claim'],
]);

it('bounds grounding diagnostics and drops oversized unresolved provenance without clearing the failure', function () {
    $bad = [...groundedResearchClaim(), 'evidence_excerpt' => 'PRIVATE_EXCERPT'];
    $rows = array_fill(0, 1200, $bad);
    $rows['PRIVATE_KEY'] = $bad;
    $input = ['decision_research' => ['supporting' => $rows, 'unresolved' => [[...$bad, 'evidence_excerpt' => str_repeat('PRIVATE_EXCERPT', 10000), 'blocking' => true]]]];
    $grounder = app(ResearchClaimGrounding::class);
    $first = $grounder->apply($input, groundedResearchInput());
    $diagnostics = $first['analysis_quality']['grounding_diagnostics'];
    expect($first['analysis_quality']['rejected_claims'])->toBe(1202)
        ->and($first['decision_research']['supporting'])->toBe([])
        ->and($first['decision_research']['unresolved'])->toBe([])
        ->and(count($diagnostics['entries']))->toBe(ResearchClaimGrounding::MAX_DIAGNOSTIC_ENTRIES)
        ->and($diagnostics['omitted_entries'])->toBeGreaterThan(0)
        ->and(strlen(json_encode($diagnostics)))->toBeLessThanOrEqual(ResearchClaimGrounding::MAX_DIAGNOSTIC_BYTES)
        ->and(json_encode($diagnostics))->not->toContain('PRIVATE_EXCERPT', 'PRIVATE_KEY', 'Jordan Love', 'https://')
        ->and($grounder->apply($input, groundedResearchInput())['analysis_quality']['grounding_diagnostics'])->toBe($diagnostics);
});

it('records malformed sections as rejected rather than acknowledging clean research', function () {
    $result = app(ResearchClaimGrounding::class)->apply(['facts' => 'PRIVATE_FACTS', 'decision_research' => 'PRIVATE_DECISIONS'], []);
    expect($result['analysis_quality']['rejected_claims'])->toBe(2)
        ->and(array_column($result['analysis_quality']['grounding_diagnostics']['entries'], 'reason'))->toBe(['malformed_section', 'malformed_section'])
        ->and($result['facts'])->toBe([])->and($result['decision_research']['unresolved'])->toBe([]);
});

it('catalogs only bounded existing non-null application references accepted by the unchanged verifier', function () {
    $input = groundedResearchInput();
    $input['analysis_context']['market_blended'] = true;
    $input['analysis_context']['final_forecast']['missing'] = null;
    $input['synced_weather'] = ['wind_speed_mph' => 5, 'notes' => 'PRIVATE_VALUE'];
    $grounder = app(ResearchClaimGrounding::class);
    $catalog = $grounder->referenceCatalog($input);
    expect($catalog['references'])->toContain('analysis_context.final_forecast.predicted_spread', 'analysis_context.season_evidence.teams.home.games', 'synced_weather.wind_speed_mph')
        ->not->toContain('analysis_context.market_blended', 'analysis_context.final_forecast.missing')
        ->and(json_encode($catalog))->not->toContain('PRIVATE_VALUE', 'Jordan Love', 'https://');
    foreach ($catalog['references'] as $reference) {
        $result = $grounder->apply(['facts' => [['claim' => 'Internal context', 'evidence_kind' => 'application', 'evidence_reference' => $reference]]], $input);
        expect($result['analysis_quality']['verified_claims'])->toBe(1)->and($result['analysis_quality']['rejected_claims'])->toBe(0);
    }
    $input['analysis_context']['season_evidence'] = array_combine(array_map(fn ($i) => 'metric_'.$i, range(1, 2000)), range(1, 2000));
    $bounded = $grounder->referenceCatalog($input);
    expect($bounded['truncated'])->toBeTrue()->and(count($bounded['references']))->toBeLessThanOrEqual(ResearchClaimGrounding::MAX_REFERENCE_PATHS)
        ->and(strlen(json_encode($bounded)))->toBeLessThanOrEqual(ResearchClaimGrounding::MAX_CATALOG_BYTES)
        ->and($bounded['references'])->toContain('synced_weather.wind_speed_mph');
});

it('does not admit a provider web citation as a supplied document in either supported research mode', function (bool $web) {
    config(['nfl_research.web_search_enabled' => $web]);
    $agent = app(NflGameContextResearchAgent::class);
    expect($agent->instructions())->toContain('grounding_reference_catalog.references');
    if ($web) {
        expect($agent->instructions())->toContain('web-search citation without an admitted document body');
    } else {
        expect(iterator_to_array((function () use ($agent) {
            yield from $agent->tools();
        })()))->toBe([]);
    }
    $row = [...groundedResearchClaim(), 'document_id' => 999, 'source_url' => 'https://provider.example/cited'];
    $result = app(ResearchClaimGrounding::class)->apply(['facts' => [$row]], groundedResearchInput());
    expect($result['facts'])->toBe([])->and($result['analysis_quality']['grounding_diagnostics']['entries'][0]['reason'])->toBe('document_not_in_packet');
})->with([false, true]);

it('persists bounded rejection diagnostics and supplies the matching catalog without rewriting historical reports', function (bool $web) {
    Http::preventStrayRequests();
    config(['nfl_research.web_search_enabled' => $web, 'ai.features.nfl_game_context_research.enabled' => true, 'ai.features.nfl_game_context_research.provider' => 'openai', 'ai.features.nfl_game_context_research.model' => 'gpt-5.6-luna']);
    $this->travelTo('2026-12-06 12:00:00');
    $game = Game::factory()->create(['home_team_id' => Team::factory(), 'away_team_id' => Team::factory(),
        'season' => 2026, 'season_type' => 2, 'game_date' => '2026-12-08', 'game_time' => '01:15:00', 'status' => 'STATUS_SCHEDULED']);
    $old = SportsGameContextReport::create(['sport' => 'nfl', 'game_id' => $game->id, 'status' => 'partial',
        'prompt_version' => 'historical', 'input_hash' => str_repeat('a', 64), 'researched_at' => now()->subHour(),
        'raw_payload' => ['analysis_quality' => ['version' => 1, 'rejected_claims' => 3], 'retained' => 'historical record']]);
    $before = $old->fresh()->getAttributes();
    $documents = [];
    foreach (['home', 'away'] as $index => $side) {
        $documents[] = ['id' => 7 + $index, 'team' => $game->{$side.'Team'}->abbreviation,
            'url' => 'https://team.example/'.$side, 'text' => 'The official source confirms the submitted status.', 'title' => 'Official status', 'content_hash' => $side];
    }
    $this->partialMock(EvidencePacket::class, fn ($mock) => $mock->shouldReceive('forGame')->andReturn(['documents' => $documents, 'availability' => [], 'holds' => [], 'source_coverage' => []]));
    $claim = fn ($index) => ['claim' => 'Submitted status is confirmed.', 'source_url' => $documents[$index]['url'],
        'source_urls' => [$documents[$index]['url']], 'evidence_kind' => 'document', 'document_id' => $documents[$index]['id'],
        'evidence_excerpt' => 'official source confirms the submitted status.', 'evidence_reference' => null,
        'category' => 'injury', 'team_side' => $index === 0 ? 'home' : 'away', 'certainty' => 'confirmed'];
    $decoded = ['analysis_contract_version' => 1, 'status' => 'ready', 'confidence' => 70, 'summary' => 'Synthetic research.',
        'facts' => [$claim(0), $claim(1)], 'sources' => array_map(fn ($d) => ['url' => $d['url'], 'source_type' => 'official'], $documents),
        'decision_research' => ['supporting' => [$claim(0), [...$claim(0), 'claim' => 'PRIVATE_REJECTED_CLAIM', 'evidence_excerpt' => 'PRIVATE_EXCERPT']],
            'opposing' => [$claim(1)], 'unresolved' => [], 'prop_angles' => []]];
    $this->mock(OpenAiNflGameContextResearchClient::class)->shouldReceive('research')->once()
        ->withArgs(function (string $prompt, string $model, ?array $choices) use ($web, $documents): bool {
            $input = json_decode(explode("Game packet:\n", $prompt, 2)[1], true, flags: JSON_THROW_ON_ERROR);
            expect($prompt)->toContain('grounding_reference_catalog.references', 'web-search citation alone is not an admitted document',
                'source naming the same projected player confirms that identity', 'preserve a different reported starter',
                'State one scalar application fact per claim', 'full-season field cannot cite a last_five or same_venue_role value')
                ->and($input['grounding_reference_catalog'])->toBe(app(ResearchClaimGrounding::class)->referenceCatalog($input))
                ->and($input['grounding_reference_catalog']['references'])->toContain('analysis_context.season_evidence.season_type');

            expect($choices)->toBe($web ? null : [
                'document_ids' => array_column($documents, 'id'),
                'references' => $input['grounding_reference_catalog']['references'],
            ]);

            return $model === 'gpt-5.6-luna';
        })->andReturn(['structured' => $decoded, 'citation_urls' => array_column($documents, 'url'), 'provider' => 'openai', 'model' => 'gpt-5.6-luna',
            'response_id' => 'synthetic-response', 'usage' => ['input' => 100, 'output' => 50, 'cached_input' => 0, 'reasoning' => 0],
            'web_search_calls' => 0, 'usage_available' => true]);
    $report = app(NflWebContextResearchService::class)->research($game)['report']->fresh();
    $diagnostics = $report->raw_payload['analysis_quality']['grounding_diagnostics'];
    expect($report->status)->toBe('partial')->and($report->risk_flags)->toContain('claim_grounding_failed')
        ->and($diagnostics['entries'][0]['reason'])->toBe('document_excerpt_not_found')
        ->and(json_encode($diagnostics))->not->toContain('PRIVATE_REJECTED_CLAIM', 'PRIVATE_EXCERPT', 'https://')
        ->and($report->raw_payload['decision_research']['supporting'])->toHaveCount(1)
        ->and($old->fresh()->getAttributes())->toBe($before);
    Http::assertNothingSent();
})->with([false, true]);

it('keeps structured evidence available while identifying the only quotable document text', function () {
    Http::preventStrayRequests();
    $input = groundedResearchInput();
    $input['official_documents'][0]['title'] = 'Roster and practice context';
    $input['official_documents'][0]['structured'] = [['player_name' => 'Jordan Love', 'status' => 'Questionable']];
    $before = $input;
    $prompt = (new ReflectionMethod(NflWebContextResearchService::class, 'prompt'))
        ->invoke(app(NflWebContextResearchService::class), $input);
    $packet = json_decode(explode("Game packet:\n", $prompt, 2)[1], true, flags: JSON_THROW_ON_ERROR);

    expect($prompt)->toContain('official_documents[].text', 'one contiguous passage', 'Structured rows, titles and metadata')
        ->and($packet)->toBe($before)->and($input)->toBe($before);

    $grounded = groundedResearchClaim();
    $structuredOnly = [...$grounded, 'evidence_excerpt' => 'Jordan Love Questionable'];
    $result = app(ResearchClaimGrounding::class)->apply(['facts' => [$grounded, $structuredOnly]], $input);
    expect($result['facts'])->toHaveCount(1)
        ->and($result['analysis_quality']['verified_claims'])->toBe(1)
        ->and($result['analysis_quality']['rejected_claims'])->toBe(1)
        ->and($result['analysis_quality']['grounding_diagnostics']['entries'][0]['reason'])->toBe('document_excerpt_not_found');
    Http::assertNothingSent();
});

it('keeps both teams season and split metrics citable without spending the catalog on game IDs', function () {
    $sample = ['games' => 5, 'wins' => 3, 'losses' => 2, 'ties' => 0,
        'points_per_game' => 24.2, 'points_allowed_per_game' => 20.4, 'scoring_margin' => 3.8,
        'first_game_date' => '2026-11-01', 'last_game_date' => '2026-12-01', 'game_ids' => range(1, 5)];
    $team = [...$sample, 'team' => 'HOME', 'team_id' => 1, 'games' => 12, 'game_ids' => range(1, 12),
        'stat_coverage_games' => 11, 'last_five' => $sample, 'same_venue_role' => $sample];
    foreach (['total_yards', 'passing_yards', 'rushing_yards', 'sacks_allowed', 'interceptions', 'fumbles_lost'] as $metric) {
        $team[$metric] = ['per_game' => 2.4, 'sample_size' => 11];
    }
    $input = groundedResearchInput();
    $input['analysis_context']['season_evidence'] = ['season' => 2026, 'season_type' => 2, 'cutoff_utc' => '2026-12-10T12:00:00Z',
        'teams' => ['home' => $team, 'away' => [...$team, 'team' => 'AWAY', 'team_id' => 2]],
        'limitations' => ['Descriptive results.', 'Missing observations remain unknown.', 'Personnel may differ.']];
    $input['analysis_context']['quarterbacks'] = ['home' => ['player_id' => 1, 'projected_player' => 'Home QB',
        'identity_status' => 'projected_not_confirmed_starter', 'unavailable' => false],
        'away' => ['player_id' => 2, 'projected_player' => 'Away QB', 'identity_status' => 'projected_not_confirmed_starter', 'unavailable' => false]];
    $input['synced_market'] = ['fresh' => true, 'spread_quotes' => [
        ['bookmaker' => 'A', 'line' => -3.5, 'price' => -110, 'opponent_price' => -110, 'observed_at' => '2026-12-10T11:00:00Z'],
        ['bookmaker' => 'B', 'line' => -3.5, 'price' => -105, 'opponent_price' => -115, 'observed_at' => '2026-12-10T11:05:00Z']]];
    $input['synced_weather'] = ['wind_speed_mph' => 5, 'wind_gust_mph' => 10, 'temperature_f' => 45,
        'fresh' => true, 'is_indoor' => false, 'roof_status' => 'outdoor'];
    $before = $input;
    $catalog = app(ResearchClaimGrounding::class)->referenceCatalog($input);

    foreach (['home', 'away'] as $side) {
        foreach (['first_game_date', 'last_game_date', 'scoring_margin', 'last_five.first_game_date', 'last_five.last_game_date',
            'last_five.scoring_margin', 'same_venue_role.games', 'same_venue_role.first_game_date', 'same_venue_role.last_game_date',
            'same_venue_role.scoring_margin', 'same_venue_role.points_per_game', 'rushing_yards.per_game', 'rushing_yards.sample_size'] as $field) {
            expect($catalog['references'])->toContain('analysis_context.season_evidence.teams.'.$side.'.'.$field);
        }
    }
    expect($catalog['references'])->toContain('synced_weather.wind_speed_mph', 'synced_market.spread_quotes.0.price',
        'analysis_context.quarterbacks.home.projected_player', 'analysis_context.quarterbacks.away.identity_status')
        ->and(array_filter($catalog['references'], fn ($ref) => str_contains($ref, '.game_ids.')))->toBe([])
        ->and(count($catalog['references']))->toBeLessThanOrEqual(ResearchClaimGrounding::MAX_REFERENCE_PATHS)
        ->and(strlen(json_encode($catalog)))->toBeLessThanOrEqual(ResearchClaimGrounding::MAX_CATALOG_BYTES)
        ->and($input)->toBe($before);
});
