<?php

use Illuminate\Support\Facades\Schedule;

// Optional latency recovery only; SQL customer generations/leases remain the safety boundary.
$billingRecoveryCommand = 'billing:scan-reconciliation --limit=10 --apply';
$billingRecoveryName = 'Billing: Recover Durable Reconciliation';
$billingRecoveryEvent = Schedule::command($billingRecoveryCommand)->everyMinute()
    ->when(fn (): bool => (bool) config('billing.durable.enabled', false))
    ->onOneServer()->withoutOverlapping(5)->runInBackground()->name($billingRecoveryName);
$attachCommandHeartbeat($billingRecoveryEvent, $billingRecoveryCommand, $billingRecoveryName);

// Epoch-marked credentials use a separate bounded cleanup from Sanctum's naive-date pruning.
$apiTokenPruneCommand = 'auth:prune-policy-tokens --hours=24 --limit=1000 --apply';
$apiTokenPruneName = 'Auth: Prune Finite API Credentials';
$apiTokenPruneEvent = Schedule::command($apiTokenPruneCommand)->hourly()
    ->when(fn (): bool => config('api_tokens.finite_issuance_enabled', false) === true)
    ->onOneServer()->withoutOverlapping(10)->runInBackground()->name($apiTokenPruneName);
$attachCommandHeartbeat($apiTokenPruneEvent, $apiTokenPruneCommand, $apiTokenPruneName);

$billingMutationCommand = 'billing:scan-mutations --limit=10 --apply';
$billingMutationName = 'Billing: Recover Durable Mutations';
$billingMutationEvent = Schedule::command($billingMutationCommand)->everyMinute()
    ->when(fn (): bool => (bool) config('billing.durable.enabled', false))
    ->onOneServer()->withoutOverlapping(5)->runInBackground()->name($billingMutationName);
$attachCommandHeartbeat($billingMutationEvent, $billingMutationCommand, $billingMutationName);
