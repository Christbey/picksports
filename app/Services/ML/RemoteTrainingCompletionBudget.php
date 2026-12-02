<?php

namespace App\Services\ML;

use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;

/** Local caches/staging share the host filesystem, so serialize their peak copies per host. */
class RemoteTrainingCompletionBudget
{
    public function run(Closure $complete): mixed
    {
        $root = rtrim((string) config('ml.remote.staging_directory'), '/');
        if ($root === '' || is_link($root)) {
            throw new RuntimeException('Remote completion requires an owned local staging directory.');
        }
        File::ensureDirectoryExists($root, 0700, true);
        if (! function_exists('posix_geteuid') || fileowner($root) !== posix_geteuid() || (fileperms($root) & 0077) !== 0) {
            throw new RuntimeException('Remote completion staging must be owned and private.');
        }
        $path = $root.'/.completion.lock';
        if (is_link($path)) {
            throw new RuntimeException('Remote completion lock must not be a symlink.');
        }
        $handle = fopen($path, 'c');
        if (! is_resource($handle)) {
            throw new RuntimeException('Unable to open remote completion admission.');
        }
        try {
            chmod($path, 0600);
            // No expiring lease: the OS releases this lock only when its owner closes/exits.
            // A blocked completion keeps admission closed instead of admitting overlapping copies.
            abort_unless(flock($handle, LOCK_EX | LOCK_NB), 429, 'Remote completion is busy.');
            $cacheDisk = (string) config('ml.storage.cache_disk');
            if (! Storage::disk($cacheDisk)->getAdapter() instanceof LocalFilesystemAdapter) {
                throw new RuntimeException('Remote completion requires a local materialization cache.');
            }
            $cacheRoot = Storage::disk($cacheDisk)->path('');
            File::ensureDirectoryExists($cacheRoot, 0700, true);
            $required = $this->requiredBytes();
            foreach ([$root, $cacheRoot] as $directory) {
                $available = $this->freeBytes($directory);
                abort_unless($available !== false && $available >= $required, 507, 'Remote completion disk budget is unavailable.');
            }

            return $complete();
        } finally {
            // fclose also releases flock on exceptions. It cannot release another request's lock.
            fclose($handle);
        }
    }

    protected function freeBytes(string $directory): float|false
    {
        return disk_free_space($directory);
    }

    public function requiredBytes(): int
    {
        $values = [
            config('ml.remote.maximum_total_bytes'), config('ml.remote.maximum_input_bytes'),
            config('ml.remote.maximum_staging_bytes'), config('ml.remote.minimum_free_disk_bytes'),
        ];
        foreach ($values as $value) {
            if (! is_int($value) || $value < 1 || $value > 8_589_934_592) {
                throw new RuntimeException('Remote completion has an invalid disk budget.');
            }
        }
        [$artifacts, $input, $uploads, $floor] = $values;

        // Retained materialization, temporary copy, registration/cache copies, input copies,
        // and all simultaneous upload reservations; existing cache/orphans already reduce free space.
        return 4 * $artifacts + 3 * $input + $uploads + $floor;
    }
}
