<?php

namespace App\Support;

use Illuminate\Support\Env;

/** Platform metadata can be injected after the build configuration cache is produced. */
final class CloudCodeRevision
{
    /** @return array{present:bool,revision:?string} */
    public static function fromEnvironment(): array
    {
        // Read raw platform metadata so literal "null" is invalid, not an absent variable.
        $value = Env::getRepository()->get('LARAVEL_CLOUD_COMMIT_SHA');

        return ['present' => $value !== null,
            'revision' => is_string($value) && preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/iD', trim($value)) === 1
                ? strtolower(trim($value)) : null];
    }
}
