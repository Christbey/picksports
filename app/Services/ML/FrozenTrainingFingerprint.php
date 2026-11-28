<?php

namespace App\Services\ML;

use App\Support\BoundedTrainingSourceInventory;

final class FrozenTrainingFingerprint
{
    public static function capture(string $datasetHash, array $specification): string
    {
        return hash('sha256', json_encode([
            'dataset_hash' => $datasetHash,
            'schema_hash' => BoundedTrainingSourceInventory::hashFile((string) $specification['schema_path']),
            'package_source_hash' => BoundedTrainingSourceInventory::capture((string) $specification['package_directory'],
                static fn (string $relative): bool => in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), ['py', 'yaml', 'yml', 'toml', 'txt'], true))->jsonMapHash(),
            'python_command' => $specification['python_command'],
            'tune' => $specification['tune'],
            'explain' => $specification['explain'],
        ], JSON_THROW_ON_ERROR));
    }
}
