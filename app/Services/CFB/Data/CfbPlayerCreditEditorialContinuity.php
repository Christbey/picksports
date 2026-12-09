<?php

namespace App\Services\CFB\Data;

use App\Models\CFB\Game;
use App\Models\CFB\SourceAssessmentRevision;
use App\Models\ProviderSourceFile;
use App\Services\CFB\Data\PlayerCredit\Inspection;
use App\Services\Predictions\CanonicalPayloadHasher;
use Carbon\CarbonInterface;
use RuntimeException;

/** Read-only, explicitly versioned continuity; never reattaches an execution approval. */
final class CfbPlayerCreditEditorialContinuity
{
    public function __construct(private readonly Inspection $inspection, private readonly CanonicalPayloadHasher $hasher) {}

    public function inspect(Game $game, int $anchorCheckId, int $anchorReceiptId, ?CarbonInterface $asOf = null): array
    {
        $pdo = $game->getConnection()->getPdo();
        $this->need($game->getConnection()->getReadPdo() === $pdo, 'Continuity owner required.');
        $policy = config('cfb_player_credit_continuity');
        $this->need(is_array($policy) && $policy === ['enabled' => true, 'version' => 'editorial-continuity-v2',
            'review_reference' => 'cfb7045-editorial-continuity-review-20261209-v2', 'game_id' => 7045, 'event_id' => '401874049',
            'excluded_top_level_keys' => ['news', 'article'], 'comparison' => 'strict_typed_json_unordered_object_keys_except_exact_editorial_keys']
            && (int) $game->id === 7045 && $game->espn_event_id === '401874049', 'Editorial continuity policy unavailable.');
        $head = $this->inspection->rawHead($game);
        $this->need($head !== null && $head->raw_validator_version === CfbGameDataValidator::VERSION && $head->id !== $anchorReceiptId, 'Supported changed global raw head required.');
        $proposal = ['raw_check_id' => $anchorCheckId, 'operations' => []];
        $repair = app(CfbOfficialPlayerCreditRepair::class);
        $before = $repair->evidenceSnapshot($game, $proposal, $head->game_data_check_id, null, null);
        $anchor = $this->inspection->check($game, $anchorCheckId);
        $current = $this->inspection->check($game, $head->game_data_check_id);
        $context = $this->hasher->hash(app(CfbSourceAssessmentRecorder::class)->context($game));
        $this->need($anchor['receipt_id'] === $anchorReceiptId && $current['receipt_id'] === $head->id
            && $anchor['context_sha256'] === $context && $current['context_sha256'] === $context, 'Continuity receipt/context differs.');
        foreach ([$anchor['receipt_id'], $current['receipt_id']] as $id) {
            $r = SourceAssessmentRevision::on($game->getConnectionName())->findOrFail($id);
            $this->need($asOf === null || $r->recorded_at->lte($asOf), 'Continuity observation is after cutoff.');
        }
        foreach ($before['checks'] as $check) {
            $this->need($check['state'] === 'complete' && $check['validator_version'] === CfbGameDataValidator::VERSION, 'Complete unchanged raw validation required.');
        }
        // Decode authenticated bytes again without associative conversion: {} and [] must remain distinct.
        $left = serialize($this->typedFacts($anchor, $before));
        $right = serialize($this->typedFacts($current, $before));
        $this->need($left === $right, 'Non-editorial source facts differ.');
        $proof = ['schema' => 'cfb-player-credit-editorial-continuity-v2', 'policy_sha256' => $this->hasher->hash($policy),
            'review_reference' => $policy['review_reference'], 'anchor' => array_diff_key($anchor, ['payload' => true]),
            'current' => array_diff_key($current, ['payload' => true]), 'typed_fact_sha256' => hash('sha256', $left), 'typed_fact_encoding' => 'php_serialize_decoded_json_object_keys_sorted_v1',
            'excluded_top_level_keys' => ['news', 'article'], 'authority' => 'read_continuity_only_not_new_raw_acceptance_or_execution_approval'];
        $result = ['owner' => $pdo, 'proof' => $proof, 'snapshot' => $before, 'proposal' => $proposal, 'current_check_id' => $head->game_data_check_id];
        $this->seal($game, $result);

        return $result;
    }

    public function seal(Game $game, array $continuity): void
    {
        $this->sealMetadata($game, $continuity);
        app(CfbOfficialPlayerCreditRepair::class)->sealEvidence($game, $continuity['proposal'], $continuity['current_check_id'], null, null, $continuity['snapshot']);
        $this->sealMetadata($game, $continuity);
    }

    /** Final callback-free metadata/owner barrier after every source body has been read. */
    public function sealMetadata(Game $game, array $continuity): void
    {
        $proof = $continuity['proof'];
        $connection = $game->getConnection();
        $pdo = $continuity['owner'];
        $this->need($connection->getRawPdo() === $pdo && ($connection->getRawReadPdo() === null || $connection->getRawReadPdo() === $pdo)
            && $connection->getReadPdo() === $pdo, 'Continuity PDO differs.');
        $this->need($this->hasher->hash(config('cfb_player_credit_continuity')) === $proof['policy_sha256'], 'Continuity policy changed while reading.');
        $this->need(app(CfbOfficialPlayerCreditRepair::class)->evidenceSnapshot($game, $continuity['proposal'], $continuity['current_check_id'], null, null) === $continuity['snapshot'], 'Continuity metadata drift.');
        $q = $pdo->prepare("SELECT r.id,c.id check_id,c.validator_version FROM cfb_source_assessment_revisions r JOIN cfb_game_data_checks c ON c.id=r.game_data_check_id WHERE c.game_id=? AND c.component='boxscore' AND r.evidence_kind='observed_assessment' ORDER BY r.id DESC LIMIT 1");
        $q->execute([$game->id]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);
        $this->need($row !== false && (int) $row['id'] === $proof['current']['receipt_id'] && (int) $row['check_id'] === $proof['current']['check_id']
            && $row['validator_version'] === CfbGameDataValidator::VERSION, 'Continuity global head drift.');
    }

    private function typedFacts(array $raw, array $snapshot): \stdClass
    {
        $files = array_values(array_filter($snapshot['files'], fn ($file) => $file['provider'] === 'espn'
            && $file['dataset'] === 'cfb_boxscore' && $file['sha256'] === $raw['source_sha256']));
        $this->need(count($files) === 1, 'Unique retained typed source required.');
        $file = (new ProviderSourceFile)->setRawAttributes($files[0], true);
        $payload = json_decode($this->inspection->body($file), false, 128, JSON_THROW_ON_ERROR);
        $this->need($payload instanceof \stdClass, 'Typed whole object payload required.');
        unset($payload->news, $payload->article);

        $nodes = 0;
        $sortObjects = function ($value, int $depth = 0) use (&$sortObjects, &$nodes) {
            $this->need(++$nodes <= 200000 && $depth <= 128, 'Typed JSON normalization budget exceeded.');
            if ($value instanceof \stdClass) {
                $properties = get_object_vars($value);
                ksort($properties, SORT_STRING);
                $object = new \stdClass;
                foreach ($properties as $key => $item) {
                    $object->{$key} = $sortObjects($item, $depth + 1);
                }

                return $object;
            }
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    $value[$key] = $sortObjects($item, $depth + 1);
                }
            }

            return $value; // List order, scalar types and floating-point values/bits are never normalized.
        };

        return $sortObjects($payload);
    }

    private function need(bool $ok, string $reason): void
    {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    }
}
