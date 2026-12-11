<?php

use App\AI\Agents\NflGameContextResearchAgent;
use App\Services\NFL\OpenAiNflGameContextResearchClient;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\ObjectSchema;

function provenanceSchema(NflGameContextResearchAgent $agent): array
{
    return (new ObjectSchema($agent->schema(new JsonSchemaTypeFactory)))->toArray();
}

it('isolates supplied grounding enums per request without mutating the shared agent', function () {
    $base = app(NflGameContextResearchAgent::class);
    $first = $base->withGroundingChoices(['document_ids' => [7], 'references' => ['synced_weather.wind_speed_mph']]);
    $second = $base->withGroundingChoices(['document_ids' => [9], 'references' => []]);
    foreach (['facts', 'supporting', 'opposing', 'unresolved', 'prop_angles'] as $section) {
        $properties = fn ($agent) => $section === 'facts'
            ? provenanceSchema($agent)['properties']['facts']['items']['properties']
            : provenanceSchema($agent)['properties']['decision_research']['properties'][$section]['items']['properties'];
        expect($properties($first)['document_id']['enum'])->toBe([null, 7])
            ->and($properties($first)['evidence_reference']['enum'])->toBe([null, 'synced_weather.wind_speed_mph'])
            ->and($properties($second)['document_id']['enum'])->toBe([null, 9])
            ->and($properties($second)['evidence_reference']['enum'])->toBe([null])
            ->and($properties($base)['document_id'])->not->toHaveKey('enum')
            ->and($properties($base)['evidence_reference'])->not->toHaveKey('enum')
            ->and($properties($first)['evidence_reference']['description'])->toContain('exact non-null scalar path', 'sample window', 'one scalar fact per claim')
            ->and($properties($first)['evidence_excerpt']['description'])->toContain('official_documents[].text', 'structured rows', 'one contiguous passage');
    }
    expect(provenanceSchema($first)['properties']['decision_research']['properties']['unresolved']['items']['properties']['concern_type']['description'])
        ->toContain('same projected and reported starter', 'separately sourced injury', 'preseason participation remains separate');
    expect($first->withGroundingChoices(null))->not->toBe($first)
        ->and(provenanceSchema($base))->toBe(provenanceSchema($first->withGroundingChoices(null)));
});

it('transmits exact supplied-source choices on each real Responses transport request', function () {
    Http::preventStrayRequests();
    config(['ai.providers.openai.key' => 'synthetic', 'ai.providers.openai.url' => 'https://api.openai.com/v1', 'nfl_research.web_search_enabled' => false]);
    Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed', 'output_text' => '{"status":"partial"}'])]);
    $client = app(OpenAiNflGameContextResearchClient::class);
    $choices = [
        ['document_ids' => [7], 'references' => ['synced_weather.wind_speed_mph']],
        ['document_ids' => [], 'references' => []],
        null,
    ];
    foreach ($choices as $choice) {
        expect($client->research('Synthetic supplied packet', 'synthetic-model', $choice)['structured'])->toBe(['status' => 'partial']);
    }
    foreach (Http::recorded() as $index => [$request]) {
        $data = $request->data();
        $fields = $data['text']['format']['schema']['properties']['facts']['items']['properties'];
        expect($data)->not->toHaveKey('tools');
        if ($choices[$index] === null) {
            expect($fields['document_id'])->not->toHaveKey('enum');
        } else {
            expect($fields['document_id']['enum'])->toBe([null, ...$choices[$index]['document_ids']])
                ->and($fields['evidence_reference']['enum'])->toBe([null, ...$choices[$index]['references']]);
        }
    }
    Http::assertSentCount(3);
});

it('rejects malformed grounding choices before transport IO', function (array $choices) {
    Http::preventStrayRequests();
    config(['ai.providers.openai.key' => 'synthetic']);
    expect(fn () => app(OpenAiNflGameContextResearchClient::class)->research('packet', 'model', $choices))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([
    [['document_ids' => ['7'], 'references' => []]],
    [['document_ids' => [7], 'references' => [null]]],
    [['document_ids' => [], 'references' => [], 'foreign' => []]],
]);
