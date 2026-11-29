<?php

namespace App\Http\Controllers;

use App\Http\Middleware\VerifyStripeWebhookSignature;
use App\Models\SubscriptionTier;
use App\Models\User;
use App\Services\Billing\BillingJobHandoff;
use App\Services\Billing\BillingLegacyCheckoutCompletion;
use App\Services\Billing\BillingProviderFailure;
use App\Services\Billing\BillingWebhookAdmission;
use App\Services\SubscriptionPeriodEndResolver;
use App\Support\SubscriptionTierCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Http\Controllers\WebhookController as CashierController;
use Laravel\Cashier\Subscription;
use LogicException;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WebhookController extends CashierController
{
    private ?User $lockedBillingUser = null;

    public function __construct(private readonly SubscriptionPeriodEndResolver $periodEndResolver)
    {
        $this->middleware(VerifyStripeWebhookSignature::class);
    }

    public function handleCustomerSubscriptionUpdated(array $payload): void
    {
        $this->applySubscriptionEvent($payload, 'updated');
    }

    public function handleCustomerSubscriptionCreated(array $payload): void
    {
        $this->applySubscriptionEvent($payload, 'created');
    }

    public function handleCustomerSubscriptionDeleted(array $payload): void
    {
        $this->applySubscriptionEvent($payload, 'deleted');
    }

    private function applySubscriptionEvent(array $payload, string $operation): void
    {
        if (config('billing.durable.enabled', false)) {
            $receipt = app(BillingWebhookAdmission::class)->admit($payload, 'customer.subscription.'.$operation);
            app(BillingJobHandoff::class)->receipt($receipt);

            return;
        }
        if ((new User)->getConnection()->transactionLevel() !== 0) {
            throw new LogicException('Billing webhook requires a standalone database transaction');
        }
        $customerId = $payload['data']['object']['customer'] ?? null;
        if (! is_string($customerId) || $customerId === '') {
            throw new LogicException('Invalid billing customer identity');
        }
        if (Cashier::$customerModel !== User::class) {
            throw new LogicException('Unsupported billing customer model');
        }

        $users = User::query()->where('stripe_id', $customerId)->limit(2)->get();
        if ($users->count() > 1) {
            throw new LogicException('Ambiguous billing customer identity');
        }
        $user = $users->first();
        if (! $user) {
            return; // Preserve Cashier's existing unknown-customer acknowledgement.
        }
        if ($user->stripe_id !== $customerId) {
            throw new LogicException('Billing customer identity does not match exactly.');
        }
        $this->assertSameConnections($user);
        $this->assertLegacyProjection($user);
        $retainsTerminalCancellation = in_array($operation, ['created', 'updated'], true);
        $terminalBeforeLookup = $retainsTerminalCancellation && $this->hasTerminalCancellation($user, $payload);
        if ($retainsTerminalCancellation && ! $terminalBeforeLookup) {
            // Event bodies are snapshots, not ordered current provider truth.
            // Retry only after coordinated durable admission is available; never grant from arrival order.
            throw new HttpException(503, 'Subscription synchronization requires durable billing admission.');
        }
        [$normalized, $expectedSnapshot] = $terminalBeforeLookup
            ? [$payload, null]
            : $this->prepareLocalPayload($user, $payload, $operation);

        $user->getConnection()->transaction(function () use ($user, $customerId, $payload, $normalized, $expectedSnapshot, $operation, $retainsTerminalCancellation, $terminalBeforeLookup): void {
            $users = $user->newQuery()->where('stripe_id', $customerId)->orderBy('id')->limit(2)->lockForUpdate()->get();
            if ($users->count() !== 1 || ! $users->first()->is($user) || $users->first()->stripe_id !== $customerId) {
                throw new LogicException('Ambiguous billing customer identity');
            }
            $locked = $users->first();
            $this->assertSameConnections($locked);
            $this->assertLegacyProjection($locked, true);
            if ($retainsTerminalCancellation && $this->hasTerminalCancellation($locked, $payload, current: true)) {
                return;
            }
            if ($terminalBeforeLookup) {
                throw new RuntimeException('Billing terminal subscription changed before locking; retry required');
            }
            if ($expectedSnapshot !== null && $expectedSnapshot !== $this->subscriptionSnapshot($locked, $payload, current: true)) {
                throw new RuntimeException('Billing subscription changed during period lookup; retry required');
            }
            $this->lockedBillingUser = $locked;
            try {
                match ($operation) {
                    'created' => parent::handleCustomerSubscriptionCreated($normalized),
                    'updated' => parent::handleCustomerSubscriptionUpdated($normalized),
                    'deleted' => $this->cancelLegacySubscriptions($locked, $normalized['data']['object']['id']),
                };
                $this->syncUserRole($payload);
                app(BillingLegacyCheckoutCompletion::class)->linked($locked, $payload);
            } finally {
                $this->lockedBillingUser = null;
            }
        });
    }

    public function handleCustomerDeleted(array $payload)
    {
        if (config('billing.durable.enabled', false)) {
            $receipt = app(BillingWebhookAdmission::class)->admit($payload, 'customer.deleted');
            app(BillingJobHandoff::class)->receipt($receipt);

            return $this->successMethod();
        }

        $customer = $payload['data']['object']['id'] ?? null;
        if (! is_string($customer) || $customer === '' || (new User)->getConnection()->transactionLevel() !== 0) {
            throw new LogicException('Customer deletion requires a standalone billing lifecycle.');
        }

        return (new User)->getConnection()->transaction(function () use ($payload, $customer) {
            $users = User::query()->where('stripe_id', $customer)->orderBy('id')->limit(2)->lockForUpdate()->get();
            if ($users->count() > 1 || ($users->isNotEmpty() && $users->first()->stripe_id !== $customer)) {
                throw new LogicException('Customer deletion identity is ambiguous.');
            }
            if ($users->isEmpty()) {
                return $this->successMethod();
            }
            $user = $users->first();
            $this->assertSameConnections($user);
            $this->assertLegacyProjection($user, true);
            $this->lockedBillingUser = $user;
            try {
                $this->cancelLegacySubscriptions($user);
                $this->saveLegacyTerminalChecked($user, ['stripe_id' => null, 'trial_ends_at' => null,
                    'pm_type' => null, 'pm_last_four' => null]);
                $this->syncUserRole($payload);

                return $this->successMethod();
            } finally {
                $this->lockedBillingUser = null;
            }
        });
    }

    private function cancelLegacySubscriptions(User $user, ?string $subscriptionId = null): void
    {
        $query = $user->subscriptions()->without('items');
        if ($subscriptionId !== null) {
            if ($subscriptionId === '') {
                throw new BillingProviderFailure('legacy_terminal_identity_invalid');
            }
            $query->where('stripe_id', $subscriptionId);
        }
        $subscriptions = $query->orderBy('id')->limit($subscriptionId === null ? 101 : 2)->lockForUpdate()->get();
        if ($subscriptions->count() > ($subscriptionId === null ? 100 : 1)) {
            throw new BillingProviderFailure('legacy_terminal_inventory_refused');
        }
        foreach ($subscriptions as $subscription) {
            if ($subscription->getConnection() !== $user->getConnection()
                || (int) $subscription->user_id !== (int) $user->id
                || ($subscriptionId !== null && $subscription->stripe_id !== $subscriptionId)) {
                throw new BillingProviderFailure('legacy_terminal_identity_mismatch');
            }
            $this->saveLegacyTerminalChecked($subscription, ['trial_ends_at' => null,
                'stripe_status' => 'canceled', 'ends_at' => now()]);
        }
    }

    private function saveLegacyTerminalChecked(Model $row, array $attributes): void
    {
        $row->forceFill($attributes);
        $connection = $row->getConnection();
        $pdo = $connection->getPdo();
        $table = $row->getTable();
        $keyName = $row->getKeyName();
        $key = $row->getKey();
        $planned = clone $row;
        $fields = array_keys($attributes);
        foreach ([$keyName, 'user_id', 'stripe_id', 'subscription_id'] as $field) {
            if (array_key_exists($field, $planned->getAttributes())) {
                $fields[] = $field;
            }
        }
        $expected = array_intersect_key($planned->getAttributes(), array_flip($fields));
        if ($row->save() !== true) {
            throw new BillingProviderFailure('projection_persistence_refused');
        }
        if ($row->getConnection() !== $connection || $connection->getPdo() !== $pdo || $row->getTable() !== $table
            || $row->getKeyName() !== $keyName || $row->getKey() === null || ($key !== null && $row->getKey() !== $key)) {
            throw new BillingProviderFailure('projection_persistence_mismatch');
        }
        $stored = $connection->table($table)->useWritePdo()->where($keyName, $row->getKey())
            ->lockForUpdate()->first(array_keys($expected));
        if ($stored === null || $connection->getPdo() !== $pdo) {
            throw new BillingProviderFailure('projection_persistence_mismatch');
        }
        $actual = array_intersect_key((array) $stored, $expected);
        if (array_diff_key($expected, $actual) !== []) {
            throw new BillingProviderFailure('projection_persistence_mismatch');
        }
        // Compare using this model's storage casts/date equivalence, against values frozen before callbacks.
        $comparison = clone $planned;
        $comparison->setRawAttributes($expected, true);
        $comparison->setRawAttributes($actual);
        if ($comparison->isDirty(array_keys($expected))) {
            throw new BillingProviderFailure('projection_persistence_mismatch');
        }
    }

    private function assertLegacyProjection(User $user, bool $current = false): void
    {
        $query = $user->subscriptions()->without('items')->whereNotNull('billing_projection_attempt_id');
        if ($current) {
            $query->lockForUpdate();
        }
        if ($query->first(['id']) !== null) {
            throw new LogicException('Canonical billing requires the durable event admission path even when issuance is disabled.');
        }
    }

    private function assertSameConnections(User $user): void
    {
        $subscription = $user->subscriptions()->getRelated();
        $models = [
            $subscription, $subscription->items()->getRelated(), new SubscriptionTier,
            new Role, new Permission,
            $user->roles()->getRelated(), $user->permissions()->getRelated(),
        ];
        foreach ($models as $model) {
            if ($model->getConnection()->getName() !== $user->getConnection()->getName()) {
                throw new LogicException('Billing models must use the same database connection');
            }
        }
    }

    private function hasTerminalCancellation(User $user, array $payload, bool $current = false): bool
    {
        $query = $user->subscriptions()->where('stripe_id', $payload['data']['object']['id']);
        if ($query->getRelated()->getConnection() !== $user->getConnection()) {
            throw new LogicException('Billing subscription must use the current user database connection');
        }
        if ($current) {
            $query->lockForUpdate();
        }

        return $query->value('stripe_status') === 'canceled';
    }

    private function prepareLocalPayload(User $user, array $payload, string $operation): array
    {
        $data = $payload['data']['object'];
        if ($operation !== 'updated' || ! ($data['cancel_at_period_end'] ?? false) || ($data['status'] ?? null) === 'incomplete_expired') {
            return [$payload, null];
        }
        $snapshot = $this->subscriptionSnapshot($user, $payload);
        $subscription = $user->subscriptions()->where('stripe_id', $data['id'])->first();
        $trial = $subscription ? clone $subscription : new Subscription;
        if (isset($data['trial_end'])) {
            $trial->trial_ends_at = Carbon::createFromTimestamp($data['trial_end']);
        }
        $end = $trial->onTrial()
            ? $trial->trial_ends_at
            : ($subscription ? $this->periodEndResolver->resolve($subscription) : null);

        // Only the internal vendor copy changes. Signature verification uses original bytes.
        $payload['data']['object']['cancel_at_period_end'] = false;
        unset($payload['data']['object']['cancel_at'], $payload['data']['object']['canceled_at']);
        if ($end !== null) {
            // Preserve Cashier's raw SQL wall-clock date shape, including cast trial dates.
            // Normalize trial copies too: expiry while locking must never trigger remote I/O.
            $payload['data']['object']['cancel_at'] = Carbon::createFromFormat(
                'Y-m-d H:i:s', $end->format('Y-m-d H:i:s'), 'UTC'
            )->getTimestamp();
        }

        return [$payload, $snapshot];
    }

    private function subscriptionSnapshot(User $user, array $payload, bool $current = false): string
    {
        $query = $user->subscriptions()->where('stripe_id', $payload['data']['object']['id']);
        $subscription = ($current ? $query->lockForUpdate() : $query)->first();
        $attributes = static function (Model $model): array {
            $values = $model->getRawOriginal();
            ksort($values);

            return $values;
        };

        $items = $subscription?->items()->orderBy('id');
        if ($current && $items !== null) {
            $items->lockForUpdate();
        }

        return hash('sha256', serialize($subscription ? [
            $attributes($subscription),
            $items->get()->map($attributes)->all(),
        ] : null));
    }

    protected function getUserByStripeId($stripeId)
    {
        if ($this->lockedBillingUser !== null) {
            if ($this->lockedBillingUser->stripe_id !== $stripeId) {
                throw new LogicException('Billing customer identity changed');
            }

            return $this->lockedBillingUser;
        }

        return parent::getUserByStripeId($stripeId);
    }

    protected function syncUserRole(array $payload): void
    {
        $user = $this->lockedBillingUser;
        if ($user === null) {
            return;
        }
        // Match the existing legacy default selection without Cashier's eager item collection.
        $rows = $user->subscriptions()->without('items')
            ->limit(101)->lockForUpdate()->get();
        if ($rows->count() > 100) {
            throw new BillingProviderFailure('legacy_terminal_inventory_refused');
        }
        $subscription = $rows->first(fn ($row) => $row->type === 'default');
        $cache = app(SubscriptionTierCache::class);
        $tier = $subscription !== null && $subscription->valid()
            ? $cache->tierByStripePrice($subscription->stripe_price)
            : null;
        $tier ??= $cache->defaultTier();
        if ($tier === null) {
            throw new BillingProviderFailure('legacy_terminal_default_tier_missing');
        }
        $user->syncRoleFromTier($tier);
    }
}
