<?php

namespace App\Services\CFB\Data;

use Illuminate\Database\Connection;
use PDO;

/** One retained provider observation, not permission to replace or accept plays. */
final readonly class CfbPlayObservation
{
    public function __construct(
        public Connection $connection,
        public PDO $pdo,
        public int $gameId,
        public array $identity,
        public string $contextHash,
        public array $payload,
        public array $validation,
        public int $checkId,
        public string $sourceHash,
        public string $checkProjectionHash,
        public int $observedReceiptId,
        public string $observedReceiptHash,
        public string $observedReceiptContentHash,
        public bool $complete,
    ) {}
}
