<?php

function legacyEloTrace(string $case, array $state): void
{
    $path = getenv('REVIEW_LEGACY_ELO_TRACE');
    if ($path === false || $path === '') {
        return;
    }
    if (! str_starts_with($path, '/private/tmp/') || is_link($path) || ! is_dir(dirname($path))) {
        throw new RuntimeException('Invalid owned legacy Elo trace target.');
    }
    $line = json_encode(['case' => $case, 'state' => $state], JSON_THROW_ON_ERROR)."\n";
    $handle = fopen($path, 'c+b');
    if (! is_resource($handle)) {
        throw new RuntimeException('Unable to open owned legacy Elo trace.');
    }
    try {
        if (! flock($handle, LOCK_EX)) {
            throw new RuntimeException('Unable to lock owned legacy Elo trace.');
        }
        $stat = fstat($handle);
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['size'] + strlen($line) > 4194304) {
            throw new RuntimeException('Owned legacy Elo trace exceeds its regular-file budget.');
        }
        chmod($path, 0600);
        fseek($handle, 0, SEEK_END);
        if (fwrite($handle, $line) !== strlen($line) || ! fflush($handle) || ! fsync($handle)) {
            throw new RuntimeException('Unable to persist complete owned legacy Elo trace.');
        }
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
