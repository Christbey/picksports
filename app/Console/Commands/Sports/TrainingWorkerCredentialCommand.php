<?php

namespace App\Console\Commands\Sports;

use App\Models\ModelTrainingWorker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TrainingWorkerCredentialCommand extends Command
{
    protected $signature = 'ml:worker-credential {action : issue, enroll, rotate, or revoke}
        {--worker= : Existing worker UUID for rotate or revoke}
        {--name= : Worker display name when issuing or enrolling}
        {--sport=* : Allowed sports when issuing or enrolling (nfl or mlb)}
        {--token-sha256= : Enroll a worker-generated token hash; plaintext stays on the worker}
        {--report : Add reporting permission when rotating an existing worker credential}
        {--days=30 : Credential lifetime, 1 through 365 days}
        {--output= : New private token file; must not already exist}';

    protected $description = 'Manage scoped remote-training credentials without granting application user access';

    public function handle(): int
    {
        $handle = null;
        $written = false;
        try {
            $action = (string) $this->argument('action');
            if (! in_array($action, ['issue', 'enroll', 'rotate', 'revoke'], true)) {
                throw new RuntimeException('Choose issue, enroll, rotate, or revoke.');
            }
            $id = $this->option('worker');
            if (in_array($action, ['rotate', 'revoke'], true) && (! is_string($id) || ! Str::isUuid($id))) {
                throw new RuntimeException('A worker UUID is required.');
            }
            if ($action === 'revoke') {
                ModelTrainingWorker::query()->findOrFail($id)->update(['revoked_at' => now()]);
                $this->info('Worker credential revoked.');

                return self::SUCCESS;
            }
            $days = filter_var($this->option('days'), FILTER_VALIDATE_INT);
            if ($days === false || $days < 1 || $days > 365) {
                throw new RuntimeException('Credential lifetime must be 1 through 365 days.');
            }
            $sports = array_values(array_unique((array) $this->option('sport')));
            $name = (string) $this->option('name');
            if (in_array($action, ['issue', 'enroll'], true) && ($sports === [] || array_diff($sports, ['nfl', 'mlb']) !== [] || trim($name) === '' || strlen($name) > 100)) {
                throw new RuntimeException('Issue requires a name and explicit nfl/mlb sports.');
            }
            if ($action === 'enroll') {
                $hash = $this->option('token-sha256');
                if (! is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1 || $id || $this->option('output')) {
                    throw new RuntimeException('Enrollment requires only a token SHA-256 and explicit worker scope.');
                }
                sort($sports, SORT_STRING);
                $abilities = ['training:read', 'training:claim', 'training:upload', 'training:complete', 'training:report'];
                $worker = DB::transaction(function () use ($hash, $name, $sports, $abilities, $days): ModelTrainingWorker {
                    $existing = ModelTrainingWorker::query()->where('token_hash', $hash)->lockForUpdate()->first();
                    if ($existing !== null) {
                        $existingSports = $existing->sports;
                        sort($existingSports, SORT_STRING);
                        if ($existing->name !== $name || $existingSports !== $sports || $existing->abilities !== $abilities
                            || $existing->revoked_at !== null || ! $existing->expires_at->isFuture()) {
                            throw new RuntimeException('Enrollment conflicts with the existing credential.');
                        }

                        return $existing; // Ambiguous replies do not extend lifetime or change scope.
                    }

                    return ModelTrainingWorker::query()->create([
                        'id' => (string) Str::uuid(), 'name' => $name, 'sports' => $sports, 'abilities' => $abilities,
                        'token_hash' => $hash, 'expires_at' => now()->addDays($days), 'revoked_at' => null,
                    ]);
                });
                $this->info('Worker: '.$worker->id);
                $this->line('Credential enrolled by hash. Plaintext remains on the worker.');

                return self::SUCCESS;
            }
            $path = $this->option('output');
            if (! is_string($path) || ! str_starts_with($path, '/')) {
                throw new RuntimeException('An absolute output path for a new private token file is required.');
            }
            $oldMask = umask(0077);
            try {
                $handle = @fopen($path, 'x');
            } finally {
                umask($oldMask);
            }
            if (! is_resource($handle)) {
                throw new RuntimeException('Token file could not be created; use a new path.');
            }
            $written = true;
            $token = bin2hex(random_bytes(48));
            $worker = DB::transaction(function () use ($action, $id, $days, $sports, $name, $token, $handle): ModelTrainingWorker {
                $attributes = ['token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays($days), 'revoked_at' => null];
                if ($action === 'issue') {
                    $worker = ModelTrainingWorker::query()->create([
                        ...$attributes, 'id' => (string) Str::uuid(), 'name' => $name, 'sports' => $sports,
                        'abilities' => ['training:read', 'training:claim', 'training:upload', 'training:complete', 'training:report'],
                    ]);
                } else {
                    $worker = ModelTrainingWorker::query()->lockForUpdate()->findOrFail($id);
                    if ($this->option('report')) {
                        $attributes['abilities'] = array_values(array_unique([...$worker->abilities, 'training:report']));
                    }
                    $worker->update($attributes);
                }
                if (fwrite($handle, $token."\n") !== strlen($token) + 1 || ! fflush($handle)) {
                    throw new RuntimeException('Unable to write private token file.');
                }

                return $worker;
            });
            $this->info('Worker: '.$worker->id);
            $this->line('Credential saved to the private output file. Plaintext was not logged.');

            return self::SUCCESS;
        } catch (Throwable) {
            if ($written) {
                @unlink((string) $this->option('output'));
            }
            $this->error('Credential operation failed; check action, worker, scope, lifetime, and new output path.');

            return self::FAILURE;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }
}
