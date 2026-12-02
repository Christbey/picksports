<?php

namespace App\Services\Infrastructure;

use Illuminate\Console\Events\CommandStarting;

class ProductionMlMigrationGuard
{
    public function __construct(private MlRuntimePreflight $preflight) {}

    public function handle(CommandStarting $event): void
    {
        if (app()->environment('production') && in_array($event->command, ['migrate', 'migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'migrate:install'], true)) {
            $this->preflight->verify();
        }
    }
}
