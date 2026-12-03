<?php

namespace App\Console\Commands\NFL;

use App\Exceptions\Predictions\PredictionLifecycleException;
use App\Models\CalculationRelease;
use App\Services\NFL\Predictions\NflBaselineRecoveryRegistrar;
use App\Services\NFL\Predictions\NflTabularReleaseReadiness;
use App\Services\NFL\Predictions\NflTabularReleaseRegistrar;
use App\Services\NFL\Predictions\NflTabularReleaseTransitions;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Explicit operator actions only; never scheduled and never promotes an artifact or generates picks. */
final class TabularReleaseCommand extends Command
{
    protected $signature = 'nfl:tabular-release
        {operation=assess : inspect-draft, register-draft, inspect-source, assess, inspect-recovery-draft, register-recovery-draft, review-activation, activate, review-recovery, recover, receipt}
        {--artifact= : Exact NFL artifact UUID for draft registration}
        {--baseline= : Exact baseline calculation-release public ULID}
        {--candidate= : Exact candidate calculation-release public ULID}
        {--recovery= : Exact recovery calculation-release public ULID}
        {--market=* : Explicit selected market: win_probability or spread; repeat for both}
        {--release-version= : Explicit draft patch version; defaults to 1.4.0 or 1.5.0 for its family}
        {--plan-sha256= : Exact SHA-256 returned by the corresponding fresh inspection}
        {--actor= : Named operator for a lifecycle transition}
        {--reason= : Reason for a lifecycle transition}
        {--approval-reference= : Reference to explicit user approval of this concrete transition}';

    protected $description = 'Inspect/register bound NFL drafts or apply an explicitly reviewed activation/recovery transition';

    private const OPTIONS = [
        'inspect-draft' => ['artifact', 'baseline', 'market', 'release-version'],
        'register-draft' => ['artifact', 'baseline', 'market', 'release-version', 'plan-sha256'],
        'inspect-source' => ['candidate'], 'assess' => ['candidate'],
        'inspect-recovery-draft' => ['candidate', 'release-version'],
        'register-recovery-draft' => ['candidate', 'release-version', 'plan-sha256'],
        'review-activation' => ['candidate', 'recovery'],
        'activate' => ['candidate', 'recovery', 'plan-sha256', 'actor', 'reason', 'approval-reference'],
        'review-recovery' => [],
        'recover' => ['plan-sha256', 'actor', 'reason', 'approval-reference'], 'receipt' => [],
    ];

    public function handle(): int
    {
        $operation = (string) $this->argument('operation');
        try {
            $this->validateOptions($operation);
            $result = match ($operation) {
                'inspect-draft' => app(NflTabularReleaseRegistrar::class)->inspect($this->uuid(), $this->ulid('baseline'), $this->markets(), $this->version('1.4.0')),
                'register-draft' => app(NflTabularReleaseRegistrar::class)->register($this->uuid(), $this->ulid('baseline'), $this->markets(), $this->planHash(), $this->version('1.4.0')),
                'inspect-source' => app(NflTabularReleaseRegistrar::class)->inspectRegistered($this->releaseId('candidate')),
                'assess' => app(NflTabularReleaseReadiness::class)->assess($this->releaseId('candidate')),
                'inspect-recovery-draft' => app(NflBaselineRecoveryRegistrar::class)->inspect($this->releaseId('candidate'), $this->version('1.5.0')),
                'register-recovery-draft' => app(NflBaselineRecoveryRegistrar::class)->register($this->releaseId('candidate'), $this->planHash(), $this->version('1.5.0')),
                'review-activation' => app(NflTabularReleaseTransitions::class)->inspectActivation($this->releaseId('candidate'), $this->releaseId('recovery')),
                'activate' => app(NflTabularReleaseTransitions::class)->activate($this->releaseId('candidate'), $this->releaseId('recovery'), $this->planHash(), $this->text('actor'), $this->text('reason'), $this->text('approval-reference')),
                'review-recovery' => app(NflTabularReleaseTransitions::class)->inspectRecovery(),
                'recover' => app(NflTabularReleaseTransitions::class)->recover($this->planHash(), $this->text('actor'), $this->text('reason'), $this->text('approval-reference')),
                'receipt' => app(NflTabularReleaseTransitions::class)->currentReceipt(),
            };
            $this->line(json_encode(['operation' => $operation, 'result' => $result], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $error) {
            // Never dump SQL, bindings, storage URLs, configuration or a stack trace into an operator receipt.
            $known = $error instanceof InvalidArgumentException || $error instanceof PredictionLifecycleException
                || ($error::class === RuntimeException::class && preg_match('/\A(?:NFL|Canonical NFL) [A-Za-z0-9 ,;()._\/-]{1,500}\z/D', $error->getMessage()) === 1);
            $message = $known ? $error->getMessage() : 'Operation failed; inspect authoritative state and server logs before retrying.';
            $this->line(json_encode(['operation' => array_key_exists($operation, self::OPTIONS) ? $operation : 'unsupported', 'status' => 'operation_failed', 'error' => $message], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::FAILURE;
        }
    }

    private function validateOptions(string $operation): void
    {
        if (! array_key_exists($operation, self::OPTIONS)) {
            throw new InvalidArgumentException('Unknown NFL release operation; use --help.');
        }
        foreach (array_unique(array_merge(...array_values(self::OPTIONS))) as $name) {
            $value = $this->option($name);
            if ($value !== null && $value !== [] && ! in_array($name, self::OPTIONS[$operation], true)) {
                throw new InvalidArgumentException('This operation does not accept --'.$name.'.');
            }
            if (is_string($value) && (strlen($value) > 1024 || ! mb_check_encoding($value, 'UTF-8'))) {
                throw new InvalidArgumentException('Operator options must be bounded UTF-8 text.');
            }
        }
        if (in_array($operation, ['activate', 'recover'], true)) {
            $this->planHash();
            foreach (['actor', 'reason', 'approval-reference'] as $name) {
                $this->text($name);
            }
        }
        if (in_array($operation, ['register-draft', 'register-recovery-draft'], true)) {
            $this->planHash();
        }
    }

    private function text(string $name): string
    {
        $value = $this->option($name);
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('An explicit --'.$name.' is required.');
        }

        return $value;
    }

    private function uuid(): string
    {
        $value = $this->text('artifact');
        if (! Str::isUuid($value)) {
            throw new InvalidArgumentException('--artifact must identify one exact UUID.');
        }

        return $value;
    }

    private function ulid(string $name): string
    {
        $value = $this->text($name);
        if (! Str::isUlid($value)) {
            throw new InvalidArgumentException('--'.$name.' must identify one exact release public ULID.');
        }

        return $value;
    }

    private function releaseId(string $name): int
    {
        return (int) CalculationRelease::query()->useWritePdo()->where('sport', 'nfl')->where('phase', 'pregame')
            ->where('public_id', $this->ulid($name))->soleValue('id');
    }

    private function markets(): array
    {
        $markets = $this->option('market');
        if (! is_array($markets) || $markets === [] || count($markets) > 2 || count(array_unique($markets)) !== count($markets)
            || array_diff($markets, ['win_probability', 'spread']) !== []) {
            throw new InvalidArgumentException('Select explicit unique --market=win_probability and/or --market=spread.');
        }

        return array_values($markets);
    }

    private function version(string $default): string
    {
        return $this->option('release-version') === null ? $default : $this->text('release-version');
    }

    private function planHash(): string
    {
        $value = $this->text('plan-sha256');
        if (preg_match('/\A[a-f0-9]{64}\z/D', $value) !== 1) {
            throw new InvalidArgumentException('--plan-sha256 must be the exact inspected SHA-256.');
        }

        return $value;
    }
}
