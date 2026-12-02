<?php

use App\Http\Controllers\WebhookController;
use App\Models\BillingMutationIntent;
use App\Models\BillingMutationReceipt;
use App\Models\BillingMutationState;
use App\Models\SubscriptionTier;
use App\Models\User;
use App\Services\Billing\BillingCheckoutReservations;
use App\Services\Billing\BillingProviderFailure;
use App\Services\SubscriptionPeriodEndResolver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    expect(DB::connection()->getDriverName())->toBe('sqlite');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    Http::preventStrayRequests();
    Queue::fake();
    Mail::fake();
    Notification::fake();
    $this->priorStripeClient = ApiRequestor::httpClient();
    $this->denyStripeClient = new class implements ClientInterface
    {
        public int $calls = 0;

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->calls++;
            throw new RuntimeException('Synthetic webhook fixture forbids Stripe transport.');
        }
    };
    ApiRequestor::setHttpClient($this->denyStripeClient);
    $this->freezeTime();
    config(['app.timezone' => 'UTC', 'billing.durable.enabled' => false,
        'billing.entitlements.enabled' => false, 'founding_users.enabled' => false,
        'cashier.webhook.secret' => 'whsec_public_synthetic_terminal_fixture']);
    SubscriptionTier::factory()->create(['name' => 'Free', 'slug' => 'free', 'is_default' => true, 'permissions' => [], 'features' => []]);
    SubscriptionTier::factory()->create(['name' => 'Terminal fixture', 'slug' => 'terminal_fixture',
        'stripe_price_id_monthly' => 'price_terminal_fixture', 'permissions' => [], 'features' => []]);
    $this->billingUser = User::factory()->create(['stripe_id' => 'cus_terminal_fixture']);
    $this->terminalPayload = function (string $id, string $type, string $status = 'active', string $subscription = 'sub_terminal_fixture'): array {
        return ['id' => $id, 'type' => 'customer.subscription.'.$type, 'created' => 100,
            'data' => ['object' => ['id' => $subscription, 'customer' => 'cus_terminal_fixture',
                'status' => $status, 'cancel_at_period_end' => false,
                'items' => ['data' => [['id' => 'si_'.$subscription, 'price' => ['id' => 'price_terminal_fixture', 'product' => 'prod_terminal_fixture'], 'quantity' => 1]]]]]];
    };
    $this->sendTerminalPayload = function (array $payload) {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $time = time();
        $signature = hash_hmac('sha256', $time.'.'.$body, 'whsec_public_synthetic_terminal_fixture');

        return $this->call('POST', '/stripe/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1='.$signature], $body);
    };
    $this->terminalRows = fn (): array => ['user' => (array) DB::table('users')->where('id', $this->billingUser->id)->first(), 'subscriptions' => DB::table('subscriptions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        'items' => DB::table('subscription_items')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        'roles' => $this->billingUser->fresh()->getRoleNames()->sort()->values()->all()];
    $this->traceTerminalRows = function (string $case, array $before, array $after): void {
        $path = getenv('REVIEW_BILLING_TERMINAL_TRACE');
        if (! is_string($path) || $path === '') {
            return;
        }
        $row = json_encode(['case' => $case, 'before' => $before, 'after' => $after], JSON_THROW_ON_ERROR)."\n";
        if (strlen($row) > 65536 || (is_file($path) && filesize($path) + strlen($row) > 4194304)
            || file_put_contents($path, $row, FILE_APPEND | LOCK_EX) !== strlen($row)) {
            throw new RuntimeException('Owned terminal billing trace refused.');
        }
    };
    // Establish an existing legacy projection; not evidence of a new provider event or payment.
    $this->seedLegacySubscription = function (string $id = 'sub_terminal_fixture', string $status = 'active'): void {
        $subscription = $this->billingUser->subscriptions()->create(['type' => 'default', 'stripe_id' => $id,
            'stripe_status' => $status, 'stripe_price' => 'price_terminal_fixture', 'quantity' => 1,
            'trial_ends_at' => null, 'ends_at' => null]);
        $subscription->items()->create(['stripe_id' => 'si_'.$id, 'stripe_product' => 'prod_terminal_fixture',
            'stripe_price' => 'price_terminal_fixture', 'quantity' => 1]);
        $this->billingUser->fresh()->syncRoleFromTier();
    };
    $this->seedTerminalCanceled = function (): void {
        ($this->seedLegacySubscription)();
        ($this->sendTerminalPayload)(($this->terminalPayload)('evt_terminal_deleted', 'deleted', 'canceled'))->assertOk();
        expect($this->billingUser->fresh()->subscribed())->toBeFalse();
    };
});

afterEach(function () {
    if (isset($this->priorStripeClient)) {
        ApiRequestor::setHttpClient($this->priorStripeClient);
    }
    if (isset($this->denyStripeClient)) {
        expect($this->denyStripeClient->calls)->toBe(0);
    }
});

it('retains terminal cancellation after a delayed signed active update for the same subscription', function () {
    ($this->seedTerminalCanceled)();
    $before = ($this->terminalRows)();
    ($this->sendTerminalPayload)(($this->terminalPayload)('evt_terminal_late_active', 'updated'))->assertOk();
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('delayed-active', $before, $after);
    expect($after)->toBe($before)->and($this->billingUser->fresh()->subscribed())->toBeFalse()
        ->and($this->billingUser->fresh()->hasRole('terminal_fixture'))->toBeFalse();
});

it('does not rewrite a terminal canceled subscription from a repeated signed canceled update', function () {
    ($this->seedTerminalCanceled)();
    $before = ($this->terminalRows)();
    ($this->sendTerminalPayload)(($this->terminalPayload)('evt_terminal_late_canceled', 'updated', 'canceled'))->assertOk();
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('repeated-canceled', $before, $after);
    expect($after)->toBe($before)->and($this->billingUser->fresh()->subscribed())->toBeFalse();
});

it('refuses legacy active subscription updates without durable admission', function () {
    ($this->seedLegacySubscription)();
    $before = ($this->terminalRows)();
    $payload = ($this->terminalPayload)('evt_active_quantity', 'updated');
    $payload['data']['object']['items']['data'][0]['quantity'] = 2;
    $response = ($this->sendTerminalPayload)($payload);
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('retired-active-update', $before, $after);
    $response->assertStatus(503);
    expect($after)->toBe($before);
});

it('refuses legacy scheduled cancellation before remote lookup without durable admission', function () {
    $this->mock(SubscriptionPeriodEndResolver::class)->shouldReceive('resolve')->never();
    ($this->seedLegacySubscription)();
    $before = ($this->terminalRows)();
    $scheduled = ($this->terminalPayload)('evt_scheduled_cancel', 'updated');
    $scheduled['data']['object']['cancel_at_period_end'] = true;
    $response = ($this->sendTerminalPayload)($scheduled);
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('retired-scheduled-before-provider', $before, $after);
    $response->assertStatus(503);
    expect($after)->toBe($before);
});

it('refuses new legacy subscription creation after old cancellation without durable admission', function () {
    ($this->seedTerminalCanceled)();
    $before = ($this->terminalRows)();
    $response = ($this->sendTerminalPayload)(($this->terminalPayload)('evt_different_created', 'created', 'active', 'sub_terminal_new'));
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('retired-new-subscription', $before, $after);
    $response->assertStatus(503);
    expect($after)->toBe($before)->and(DB::table('subscriptions')->where('stripe_id', 'sub_terminal_new')->exists())->toBeFalse();
});

it('refuses a legacy paused subscription update rather than treating it as terminal acknowledgement', function () {
    ($this->seedLegacySubscription)('sub_terminal_fixture', 'paused');
    $before = ($this->terminalRows)();
    $response = ($this->sendTerminalPayload)(($this->terminalPayload)('evt_paused_resumed', 'updated'));
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('retired-paused-update', $before, $after);
    $response->assertStatus(503);
    expect($after)->toBe($before);
});

it('still rejects unsigned terminal update requests without changing persisted rows', function () {
    ($this->seedTerminalCanceled)();
    $before = ($this->terminalRows)();
    $this->postJson('/stripe/webhook', ($this->terminalPayload)('evt_unsigned', 'updated'))->assertForbidden();
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('unsigned', $before, $after);
    expect($after)->toBe($before);
});

it('retains acknowledgement of a signed unknown customer without inventing a subscription', function () {
    $payload = ($this->terminalPayload)('evt_unknown', 'updated');
    $payload['data']['object']['customer'] = 'cus_unknown_terminal_fixture';
    ($this->sendTerminalPayload)($payload)->assertOk();
    expect(DB::table('subscriptions')->count())->toBe(0);
});

it('does not release acknowledged checkout from a duplicate created event for an already canceled subscription', function () {
    $reservations = app(BillingCheckoutReservations::class);
    $lease = $reservations->reserve($this->billingUser, 'price_terminal_fixture', []);
    $intent = BillingMutationIntent::query()->findOrFail($lease->intentId);
    $created = ($this->terminalPayload)('evt_terminal_original_created', 'created');
    $created['data']['object']['metadata'] = ['type' => 'default', 'picksports_operation' => $intent->operation_uuid];
    ($this->seedLegacySubscription)();
    ($this->sendTerminalPayload)($created)->assertStatus(503);
    expect(BillingMutationState::query()->findOrFail($lease->stateId)->status)->toBe('possible_send');
    ($this->sendTerminalPayload)(($this->terminalPayload)('evt_terminal_canceled_before_ack', 'deleted', 'canceled'))->assertOk();
    $reservations->acknowledged($lease, 'cus_terminal_fixture', 'cs_terminal_fixture');
    expect(BillingMutationState::query()->findOrFail($lease->stateId)->status)->toBe('session_open');
    $rows = fn (): array => [...($this->terminalRows)(),
        'checkout_state' => (array) DB::table('billing_mutation_states')->where('id', $lease->stateId)->first(),
        'checkout_intents' => DB::table('billing_mutation_intents')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        'checkout_receipts' => DB::table('billing_mutation_receipts')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()];
    $before = $rows();
    ($this->sendTerminalPayload)($created)->assertOk();
    $after = $rows();
    ($this->traceTerminalRows)('duplicate-created-canceled-checkout', $before, $after);
    expect($after)->toBe($before)
        ->and(BillingMutationState::query()->findOrFail($lease->stateId)->active_intent_id)->toBe($intent->id)
        ->and(BillingMutationReceipt::query()->where('phase', 'legacy_subscription_linked')->count())->toBe(0)
        ->and($this->billingUser->fresh()->subscribed())->toBeFalse();
});

it('keeps acknowledged checkout pending when legacy subscription creation requires durable admission', function () {
    ($this->seedTerminalCanceled)();
    $reservations = app(BillingCheckoutReservations::class);
    $lease = $reservations->reserve($this->billingUser, 'price_terminal_fixture', []);
    $reservations->acknowledged($lease, 'cus_terminal_fixture', 'cs_terminal_different');
    $intent = BillingMutationIntent::query()->findOrFail($lease->intentId);
    $created = ($this->terminalPayload)('evt_terminal_different_link', 'created', 'active', 'sub_terminal_different_link');
    $created['data']['object']['metadata'] = ['type' => 'default', 'picksports_operation' => $intent->operation_uuid];
    $before = [...($this->terminalRows)(), 'checkout_state' => (array) DB::table('billing_mutation_states')->where('id', $lease->stateId)->first()];
    $response = ($this->sendTerminalPayload)($created);
    $after = [...($this->terminalRows)(), 'checkout_state' => (array) DB::table('billing_mutation_states')->where('id', $lease->stateId)->first()];
    ($this->traceTerminalRows)('retired-created-checkout-stays-pending', $before, $after);
    $response->assertStatus(503);
    expect($after)->toBe($before)
        ->and(BillingMutationState::query()->findOrFail($lease->stateId)->active_intent_id)->toBe($intent->id)
        ->and(BillingMutationReceipt::query()->where('phase', 'legacy_subscription_linked')->count())->toBe(0)
        ->and(DB::table('subscriptions')->where('stripe_id', 'sub_terminal_different_link')->exists())->toBeFalse();
});

it('acknowledges a terminal scheduled-cancel update without resolving remote period end', function () {
    $this->mock(SubscriptionPeriodEndResolver::class)->shouldReceive('resolve')->never();
    ($this->seedTerminalCanceled)();
    $before = ($this->terminalRows)();
    $payload = ($this->terminalPayload)('evt_terminal_scheduled_late', 'updated');
    $payload['data']['object']['cancel_at_period_end'] = true;
    $response = ($this->sendTerminalPayload)($payload);
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('terminal-scheduled-no-lookup', $before, $after);
    $response->assertOk();
    expect($after)->toBe($before);
});

it('refuses a terminal precheck that becomes nonterminal before the current locked read', function () {
    $this->mock(SubscriptionPeriodEndResolver::class)->shouldReceive('resolve')->never();
    ($this->seedTerminalCanceled)();
    $before = ($this->terminalRows)();
    $interleaved = false;
    $mutated = null;
    // A deterministic reader-boundary seam, not a claim of a concurrent SQLite writer.
    $connection = DB::connection();
    $originalDispatcher = $connection->getEventDispatcher();
    expect($originalDispatcher)->not->toBeNull();
    $ownedDispatcher = clone $originalDispatcher;
    $caught = null;
    $connection->setEventDispatcher($ownedDispatcher);
    try {
        $ownedDispatcher->listen(QueryExecuted::class, function ($event) use ($connection, &$interleaved, &$mutated) {
            if ($interleaved || $event->connection !== $connection || $connection->transactionLevel() !== 0
                || ! str_starts_with($event->sql, 'select "stripe_status" from "subscriptions"')) {
                return;
            }
            $interleaved = true;
            $connection->table('subscriptions')->where('stripe_id', 'sub_terminal_fixture')
                ->update(['stripe_status' => 'active']);
            $mutated = ($this->terminalRows)();
        });
        $this->withoutExceptionHandling();
        try {
            ($this->sendTerminalPayload)(($this->terminalPayload)('evt_terminal_precheck_drift', 'updated'));
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }
    } finally {
        $connection->setEventDispatcher($originalDispatcher);
    }
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('terminal-precheck-drift-refusal', $before, $after);
    expect($interleaved)->toBeTrue()->and($mutated)->not->toBeNull()
        ->and($caught)->toBeInstanceOf(RuntimeException::class)
        ->and($caught?->getMessage())->toBe('Billing terminal subscription changed before locking; retry required')
        ->and($after)->toBe($mutated)
        ->and($this->billingUser->fresh()->hasRole('terminal_fixture'))->toBeFalse();
});

afterEach(function () {
    // Standalone migrate:fresh fixtures must not leak cached state into RefreshDatabase suites.
    RefreshDatabaseState::$migrated = false;
    RefreshDatabaseState::$inMemoryConnections = [];
    DB::disconnect();
});

it('does not roll a current legacy quantity back when an earlier signed update is delivered late', function () {
    ($this->seedLegacySubscription)();
    $older = ($this->terminalPayload)('evt_order_quantity_old', 'updated');
    $older['created'] = 100;
    $current = ($this->terminalPayload)('evt_order_quantity_current', 'updated');
    $current['created'] = 200;
    $current['data']['object']['items']['data'][0]['quantity'] = 2;
    ($this->sendTerminalPayload)($current)->assertStatus(503);
    $before = ($this->terminalRows)();
    $response = ($this->sendTerminalPayload)($older);
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('late-active-quantity', $before, $after);
    $response->assertStatus(503);
    expect($after)->toBe($before)->and(DB::table('subscriptions')->value('quantity'))->toBe(1);
});

it('does not reapply an exact signed update retry after a later update has changed quantity', function () {
    ($this->seedLegacySubscription)();
    $prior = ($this->terminalPayload)('evt_order_retry_prior', 'updated');
    $prior['data']['object']['items']['data'][0]['quantity'] = 2;
    ($this->sendTerminalPayload)($prior)->assertStatus(503);
    $later = ($this->terminalPayload)('evt_order_retry_later', 'updated');
    // Same-second distinct events: no created-timestamp ordering assumption.
    $later['data']['object']['items']['data'][0]['quantity'] = 3;
    ($this->sendTerminalPayload)($later)->assertStatus(503);
    $before = ($this->terminalRows)();
    $response = ($this->sendTerminalPayload)($prior);
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('duplicate-active-update', $before, $after);
    $response->assertStatus(503);
    expect($after)->toBe($before)->and(DB::table('subscriptions')->value('quantity'))->toBe(1);
});

it('does not replace a current legacy price and role from an earlier signed active update', function () {
    SubscriptionTier::factory()->create(['name' => 'Current ordered fixture', 'slug' => 'current_ordered_fixture',
        'stripe_price_id_monthly' => 'price_current_ordered_fixture', 'permissions' => [], 'features' => []]);
    ($this->seedLegacySubscription)();
    $older = ($this->terminalPayload)('evt_order_price_old', 'updated');
    $older['created'] = 100;
    $current = ($this->terminalPayload)('evt_order_price_current', 'updated');
    $current['created'] = 200;
    $current['data']['object']['items']['data'][0]['price']['id'] = 'price_current_ordered_fixture';
    ($this->sendTerminalPayload)($current)->assertStatus(503);
    expect($this->billingUser->fresh()->hasRole('terminal_fixture'))->toBeTrue();
    $before = ($this->terminalRows)();
    $response = ($this->sendTerminalPayload)($older);
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('late-active-price-role', $before, $after);
    $response->assertStatus(503);
    expect($after)->toBe($before)
        ->and(DB::table('subscriptions')->value('stripe_price'))->toBe('price_terminal_fixture')
        ->and($this->billingUser->fresh()->hasRole('terminal_fixture'))->toBeTrue();
});

it('refuses distinct same-second legacy mutations without treating their timestamp as admission', function () {
    ($this->seedLegacySubscription)();
    $before = ($this->terminalRows)();
    foreach ([2, 3] as $quantity) {
        $payload = ($this->terminalPayload)('evt_order_positive_'.$quantity, 'updated');
        $payload['data']['object']['items']['data'][0]['quantity'] = $quantity;
        ($this->sendTerminalPayload)($payload)->assertStatus(503);
    }
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('retired-same-second-no-order-heuristic', $before, $after);
    expect($after)->toBe($before);
});

it('refuses retained legacy terminal callback vetoes without acknowledging or changing business rows', function (string $fault) {
    ($this->seedLegacySubscription)();
    if ($fault === 'customer user cleanup') {
        DB::table('users')->where('id', $this->billingUser->id)->update(['pm_type' => 'card', 'pm_last_four' => '4242']);
    }
    $subscription = $this->billingUser->subscriptions()->without('items')->sole();
    $subject = $fault === 'customer user cleanup' ? $this->billingUser : $subscription;
    $model = $subject::class;
    $dispatcher = $model::getEventDispatcher();
    expect($dispatcher)->not->toBeNull();
    $model::setEventDispatcher(clone $dispatcher);
    $hits = 0;
    $model::saving(function ($candidate) use ($subject, &$hits) {
        if ($candidate->getKey() === $subject->getKey()) {
            $hits++;

            return false;
        }

        return null;
    });
    $before = ($this->terminalRows)();
    $failure = null;
    try {
        if ($fault === 'subscription cancellation') {
            app(WebhookController::class)->handleCustomerSubscriptionDeleted(
                ($this->terminalPayload)('evt_terminal_save_veto', 'deleted', 'canceled')
            );
        } else {
            app(WebhookController::class)->handleCustomerDeleted([
                'id' => 'evt_terminal_customer_veto', 'type' => 'customer.deleted', 'created' => 100,
                'data' => ['object' => ['id' => 'cus_terminal_fixture', 'object' => 'customer']],
            ]);
        }
    } catch (BillingProviderFailure $error) {
        $failure = $error;
    } finally {
        $model::setEventDispatcher($dispatcher);
    }
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('terminal-veto-'.$fault, ['rows' => $before], ['rows' => $after, 'callback_hits' => $hits]);
    expect($hits)->toBeGreaterThan(0)->and($failure)->toBeInstanceOf(BillingProviderFailure::class)
        ->and($after)->toBe($before);
})->with(['subscription cancellation', 'customer subscription cancellation', 'customer user cleanup']);

it('handles retained legacy terminal events without hydrating any local item bodies', function (int $count) {
    ($this->seedLegacySubscription)();
    $subscription = $this->billingUser->subscriptions()->without('items')->sole();
    $items = [];
    for ($i = 1; $i < $count; $i++) {
        $items[] = ['subscription_id' => $subscription->id, 'stripe_id' => 'si_terminal_inventory_'.$i,
            'stripe_product' => 'prod_terminal_fixture', 'stripe_price' => 'price_terminal_fixture', 'quantity' => 1];
    }
    if ($items !== []) {
        DB::table('subscription_items')->insert($items);
    }
    $connection = DB::connection();
    $dispatcher = $connection->getEventDispatcher();
    expect($dispatcher)->not->toBeNull();
    $owned = clone $dispatcher;
    $queries = [];
    $owned->listen(QueryExecuted::class, function ($event) use ($connection, &$queries) {
        if ($event->connection === $connection && preg_match('/\bselect\b.*\bfrom\b\s+["`]?subscription_items/i', $event->sql)) {
            if (count($queries) >= 100 || strlen($event->sql) > 4096) {
                throw new RuntimeException('Owned terminal query trace refused.');
            }
            $queries[] = $event->sql;
        }
    });
    $before = ($this->terminalRows)();
    $connection->setEventDispatcher($owned);
    try {
        $response = app(WebhookController::class)->handleCustomerDeleted([
            'id' => 'evt_terminal_inventory_'.$count, 'type' => 'customer.deleted', 'created' => 100,
            'data' => ['object' => ['id' => 'cus_terminal_fixture', 'object' => 'customer']],
        ]);
    } finally {
        $connection->setEventDispatcher($dispatcher);
    }
    $after = ($this->terminalRows)();
    ($this->traceTerminalRows)('terminal-item-inventory-'.$count, ['rows' => $before], ['rows' => $after, 'item_selects' => $queries]);
    foreach ($queries as $query) {
        expect(preg_match('/\bcount\s*\(/i', $query) === 1 || preg_match('/\blimit\s+[0-9]+\b/i', $query) === 1)
            ->toBeTrue('Retained terminal events must not hydrate unbounded local item bodies.');
    }
    expect($response->getStatusCode())->toBe(200)->and($after['items'])->toBe($before['items'])
        ->and($after['user']['stripe_id'])->toBeNull()->and($after['subscriptions'][0]['stripe_status'])->toBe('canceled');
})->with([1, 101]);
