<?php

use App\Models\BillingMutationIntent;
use App\Models\BillingMutationReceipt;
use App\Models\BillingMutationState;
use App\Models\SubscriptionTier;
use App\Models\User;
use App\Services\Billing\BillingCheckoutReservations;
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
    $this->seedTerminalCanceled = function (): void {
        ($this->sendTerminalPayload)(($this->terminalPayload)('evt_terminal_created', 'created'))->assertOk();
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

it('continues applying ordinary signed active subscription updates', function () {
    ($this->sendTerminalPayload)(($this->terminalPayload)('evt_active_created', 'created'))->assertOk();
    $payload = ($this->terminalPayload)('evt_active_quantity', 'updated');
    $payload['data']['object']['items']['data'][0]['quantity'] = 2;
    ($this->sendTerminalPayload)($payload)->assertOk();
    expect(DB::table('subscriptions')->value('quantity'))->toBe(2)
        ->and($this->billingUser->fresh()->subscribed())->toBeTrue();
});

it('keeps scheduled cancellation resumable before the subscription is terminal', function () {
    $this->mock(SubscriptionPeriodEndResolver::class)->shouldReceive('resolve')->once()->andReturn(now()->addDay());
    ($this->sendTerminalPayload)(($this->terminalPayload)('evt_scheduled_created', 'created'))->assertOk();
    $scheduled = ($this->terminalPayload)('evt_scheduled_cancel', 'updated');
    $scheduled['data']['object']['cancel_at_period_end'] = true;
    ($this->sendTerminalPayload)($scheduled)->assertOk();
    expect(DB::table('subscriptions')->value('ends_at'))->not->toBeNull();
    ($this->sendTerminalPayload)(($this->terminalPayload)('evt_scheduled_resume', 'updated'))->assertOk();
    expect(DB::table('subscriptions')->value('stripe_status'))->toBe('active')
        ->and(DB::table('subscriptions')->value('ends_at'))->toBeNull();
});

it('allows a different new subscription after a previous subscription was canceled', function () {
    ($this->seedTerminalCanceled)();
    ($this->sendTerminalPayload)(($this->terminalPayload)('evt_different_created', 'created', 'active', 'sub_terminal_new'))->assertOk();
    expect(DB::table('subscriptions')->where('stripe_id', 'sub_terminal_new')->value('stripe_status'))->toBe('active')
        ->and(DB::table('subscriptions')->where('stripe_id', 'sub_terminal_fixture')->value('stripe_status'))->toBe('canceled')
        ->and(DB::table('subscriptions')->count())->toBe(2);
});

it('does not treat a paused subscription as an irreversible cancellation', function () {
    ($this->sendTerminalPayload)(($this->terminalPayload)('evt_paused_created', 'created', 'paused'))->assertOk();
    ($this->sendTerminalPayload)(($this->terminalPayload)('evt_paused_resumed', 'updated'))->assertOk();
    expect(DB::table('subscriptions')->value('stripe_status'))->toBe('active');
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
    ($this->sendTerminalPayload)($created)->assertOk();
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

it('still links acknowledged checkout to an active different new subscription after old cancellation', function () {
    ($this->seedTerminalCanceled)();
    $reservations = app(BillingCheckoutReservations::class);
    $lease = $reservations->reserve($this->billingUser, 'price_terminal_fixture', []);
    $reservations->acknowledged($lease, 'cus_terminal_fixture', 'cs_terminal_different');
    $intent = BillingMutationIntent::query()->findOrFail($lease->intentId);
    $created = ($this->terminalPayload)('evt_terminal_different_link', 'created', 'active', 'sub_terminal_different_link');
    $created['data']['object']['metadata'] = ['type' => 'default', 'picksports_operation' => $intent->operation_uuid];
    ($this->sendTerminalPayload)($created)->assertOk();
    expect(BillingMutationState::query()->findOrFail($lease->stateId)->active_intent_id)->toBeNull()
        ->and(BillingMutationState::query()->findOrFail($lease->stateId)->status)->toBe('completed')
        ->and(BillingMutationReceipt::query()->where('phase', 'legacy_subscription_linked')->count())->toBe(1)
        ->and(DB::table('subscriptions')->where('stripe_id', 'sub_terminal_different_link')->value('stripe_status'))->toBe('active')
        ->and(DB::table('subscriptions')->where('stripe_id', 'sub_terminal_fixture')->value('stripe_status'))->toBe('canceled');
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
