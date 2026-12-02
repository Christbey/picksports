<?php

use App\Http\Controllers\WebhookController;
use App\Models\SubscriptionTier;
use App\Models\User;
use App\Services\Admin\TierPermissionSyncService;
use App\Services\SubscriptionPeriodEndResolver;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Cashier\Cashier;
use Laravel\Cashier\Subscription;
use Laravel\Cashier\SubscriptionItem;
use Spatie\Permission\Models\Role;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

function billingIntegrityPayload(string $eventId, int $created, string $status = 'active'): array
{
    return [
        'id' => $eventId,
        'created' => $created,
        'type' => 'customer.subscription.updated',
        'data' => ['object' => [
            'id' => 'sub_integrity_synthetic',
            'customer' => 'cus_integrity_synthetic',
            'status' => $status,
            'cancel_at_period_end' => false,
            'items' => ['data' => [[
                'id' => 'si_integrity_synthetic',
                'price' => ['id' => 'price_integrity_synthetic', 'product' => 'prod_integrity_synthetic'],
                'quantity' => 1,
            ]]],
        ]],
    ];
}

function billingIntegrityExistingProjection(User $user): void
{
    $row = $user->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_integrity_synthetic',
        'stripe_status' => 'active', 'stripe_price' => 'price_integrity_synthetic', 'quantity' => 1]);
    $row->items()->create(['stripe_id' => 'si_integrity_synthetic', 'stripe_product' => 'prod_integrity_synthetic',
        'stripe_price' => 'price_integrity_synthetic', 'quantity' => 1]);
    $user->fresh()->syncRoleFromTier();
}

function billingIntegrityRetired(User $user, callable $action): void
{
    $snapshot = fn (): array => ['user' => (array) DB::table('users')->where('id', $user->id)->first(),
        'subscriptions' => DB::table('subscriptions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'items' => DB::table('subscription_items')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'roles' => $user->fresh()->getRoleNames()->sort()->values()->all()];
    $before = $snapshot();
    $caught = null;
    try {
        $action();
    } catch (HttpException $error) {
        $caught = $error;
    }
    $after = $snapshot();
    $path = getenv('REVIEW_BILLING_TERMINAL_TRACE');
    if (is_string($path) && $path !== '') {
        $record = json_encode(['case' => 'retired-owning-integrity', 'before' => $before, 'after' => $after], JSON_THROW_ON_ERROR)."\n";
        if (strlen($record) > 65536 || (is_file($path) && filesize($path) + strlen($record) > 4194304)
            || file_put_contents($path, $record, FILE_APPEND | LOCK_EX) !== strlen($record)) {
            throw new RuntimeException('Owned billing integrity trace refused.');
        }
    }
    expect($caught?->getStatusCode())->toBe(503)->and($after)->toBe($before);
}

beforeEach(function () {
    expect(DB::connection()->getDriverName())->toBe('sqlite');
    $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    config(['founding_users.enabled' => false, 'billing.durable.enabled' => false, 'billing.entitlements.enabled' => false]);
    Http::preventStrayRequests();
    Mail::fake();
    Notification::fake();
    Queue::fake();
    $this->priorBillingIntegrityHttp = ApiRequestor::httpClient();
    $this->denyBillingIntegrityHttp = new class implements ClientInterface
    {
        public int $calls = 0;

        public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
        {
            $this->calls++;
            throw new RuntimeException('Legacy retirement fixture forbids Stripe transport.');
        }
    };
    ApiRequestor::setHttpClient($this->denyBillingIntegrityHttp);
    SubscriptionTier::factory()->create(['name' => 'Free', 'slug' => 'free', 'is_default' => true, 'permissions' => [], 'features' => []]);
    SubscriptionTier::factory()->create([
        'name' => 'Integrity synthetic', 'slug' => 'integrity_synthetic',
        'stripe_price_id_monthly' => 'price_integrity_synthetic',
        'permissions' => [], 'features' => [],
    ]);
});

// Terminal cancellation regression replaces the historical BILL-04 reactivation characterization.
it('retains terminal cancellation when an older active update arrives', function () {
    $user = User::factory()->create(['stripe_id' => 'cus_integrity_synthetic']);
    $controller = app(WebhookController::class);
    $older = billingIntegrityPayload('evt_integrity_older', 100);
    billingIntegrityExistingProjection($user);
    $newer = billingIntegrityPayload('evt_integrity_newer', 200, 'canceled');
    $controller->handleCustomerSubscriptionDeleted($newer);
    expect($user->fresh()->subscribed())->toBeFalse();

    $controller->handleCustomerSubscriptionUpdated($older);

    expect($user->fresh()->subscription()->stripe_status)->toBe('canceled')
        ->and($user->fresh()->subscribed())->toBeFalse()
        ->and($user->fresh()->hasRole('integrity_synthetic'))->toBeFalse();
});

it('refuses retired legacy mutation before vendor subscription and role writes', function () {
    $user = User::factory()->create(['stripe_id' => 'cus_integrity_synthetic']);
    $this->mock(TierPermissionSyncService::class)->shouldReceive('syncTierRolePermissions')->never();
    billingIntegrityRetired($user, fn () => app(WebhookController::class)->handleCustomerSubscriptionUpdated(
        billingIntegrityPayload('evt_integrity_partial', 300)
    ));
    expect($user->fresh()->subscriptions()->count())->toBe(0)
        ->and(SubscriptionItem::query()->count())->toBe(0)
        ->and(Role::query()->where('name', 'integrity_synthetic')->exists())->toBeFalse();
});

it('rejects ambiguous local customer identity before subscription writes', function () {
    User::factory()->count(2)->create(['stripe_id' => 'cus_integrity_synthetic']);

    expect(fn () => app(WebhookController::class)->handleCustomerSubscriptionUpdated(
        billingIntegrityPayload('evt_integrity_ambiguous', 300)
    ))->toThrow(LogicException::class, 'Ambiguous billing customer identity');

    expect(Subscription::query()->count())->toBe(0);
});

it('preserves existing rows when mutable legacy events retire or terminal role synchronization fails', function (string $operation) {
    $user = User::factory()->create(['stripe_id' => 'cus_integrity_synthetic']);
    billingIntegrityExistingProjection($user);
    $before = $user->fresh()->subscription()->getAttributes();
    $items = $user->fresh()->subscription()->items()->get()->map->getAttributes()->all();
    $role = $this->mock(TierPermissionSyncService::class)->shouldReceive('syncTierRolePermissions');
    $operation === 'deleted'
        ? $role->once()->andThrow(new RuntimeException('synthetic role synchronization failure'))
        : $role->never();
    $payload = billingIntegrityPayload('evt_failure', 200);
    $payload['data']['object']['items']['data'][0]['quantity'] = 2;
    $method = 'handleCustomerSubscription'.ucfirst($operation);
    if ($operation === 'deleted') {
        expect(fn () => app(WebhookController::class)->{$method}($payload))
            ->toThrow(RuntimeException::class, 'synthetic role synchronization failure');
    } else {
        billingIntegrityRetired($user, fn () => app(WebhookController::class)->{$method}($payload));
    }
    expect($user->fresh()->subscription()->getAttributes())->toBe($before)
        ->and($user->fresh()->subscription()->items()->get()->map->getAttributes()->all())->toBe($items)
        ->and($user->fresh()->hasRole('integrity_synthetic'))->toBeTrue();
})->with(['created', 'updated', 'deleted']);

it('refuses legacy cancellation variants before period lookup without durable admission', function (?int $trialEnd, ?int $resolvedEnd) {
    $user = User::factory()->create(['stripe_id' => 'cus_integrity_synthetic']);
    billingIntegrityExistingProjection($user);
    $this->mock(SubscriptionPeriodEndResolver::class)->shouldReceive('resolve')->never();
    $payload = billingIntegrityPayload('evt_cancel', 200);
    $payload['data']['object']['cancel_at_period_end'] = true;
    if ($trialEnd !== null) {
        $payload['data']['object']['trial_end'] = $trialEnd;
    }
    billingIntegrityRetired($user, fn () => app(WebhookController::class)->handleCustomerSubscriptionUpdated($payload));
    expect($user->fresh()->subscription()->ends_at)->toBeNull();
})->with([
    'normal period' => [null, 2100000000],
    'missing period' => [null, null],
    'future trial' => [2200000000, null],
    'expired trial uses current period' => [100, 2100000000],
]);

it('does not invoke period lookup or permit its local drift callback for retired legacy updates', function () {
    $user = User::factory()->create(['stripe_id' => 'cus_integrity_synthetic']);
    billingIntegrityExistingProjection($user);
    $this->mock(SubscriptionPeriodEndResolver::class)->shouldReceive('resolve')->never();
    $payload = billingIntegrityPayload('evt_drift', 200);
    $payload['data']['object']['cancel_at_period_end'] = true;
    billingIntegrityRetired($user, fn () => app(WebhookController::class)->handleCustomerSubscriptionUpdated($payload));
    expect($user->fresh()->subscription()->quantity)->toBe(1)->and($user->fresh()->subscription()->ends_at)->toBeNull();
});

class BillingBoundaryOtherRole extends Role
{
    protected $connection = 'billing_boundary_other';
}

it('refuses permission model connection mismatch before writes', function () {
    $user = User::factory()->create(['stripe_id' => 'cus_integrity_synthetic']);
    config()->set('database.connections.billing_boundary_other', config('database.connections.sqlite'));
    config()->set('permission.models.role', BillingBoundaryOtherRole::class);
    expect(fn () => app(WebhookController::class)->handleCustomerSubscriptionUpdated(billingIntegrityPayload('evt_other', 200)))
        ->toThrow(LogicException::class, 'Billing models must use the same database connection');
    expect($user->subscriptions()->count())->toBe(0);
});

class BillingNoRemoteSubscription extends Subscription
{
    protected $table = 'subscriptions';

    public function getForeignKey()
    {
        return 'subscription_id';
    }

    public function currentPeriodEnd(DateTimeZone|string|int|null $timezone = null): ?CarbonInterface
    {
        throw new RuntimeException('Vendor remote period path must not be invoked under a transaction');
    }
}

it('refuses non UTC legacy trial updates before opening a transaction or invoking vendor period lookup', function () {
    $originalModel = Cashier::$subscriptionModel;
    Cashier::useSubscriptionModel(BillingNoRemoteSubscription::class);
    $user = User::factory()->create(['stripe_id' => 'cus_integrity_synthetic']);
    $payload = billingIntegrityPayload('evt_expiring_trial', 200);
    $payload['data']['object']['trial_end'] = time() + 60;
    $payload['data']['object']['cancel_at_period_end'] = true;
    $this->mock(SubscriptionPeriodEndResolver::class)->shouldReceive('resolve')->never();
    $connection = $user->getConnection();
    $dispatcher = $connection->getEventDispatcher();
    $owned = clone $dispatcher;
    $started = 0;
    $owned->listen(TransactionBeginning::class, function () use (&$started) {
        $started++;
    });
    $connection->setEventDispatcher($owned);
    try {
        expect(config('app.timezone'))->not->toBe('UTC');
        billingIntegrityRetired($user, fn () => app(WebhookController::class)->handleCustomerSubscriptionUpdated($payload));
        expect($started)->toBe(0)->and($user->fresh()->subscriptions()->count())->toBe(0);
    } finally {
        $connection->setEventDispatcher($dispatcher);
        Cashier::useSubscriptionModel($originalModel);
    }
});

it('refuses an inherited transaction before preparing or writing a webhook', function () {
    $user = User::factory()->create(['stripe_id' => 'cus_integrity_synthetic']);
    $this->mock(SubscriptionPeriodEndResolver::class)->shouldNotReceive('resolve');
    $user->getConnection()->beginTransaction();
    try {
        expect(fn () => app(WebhookController::class)->handleCustomerSubscriptionUpdated(billingIntegrityPayload('evt_outer', 400)))
            ->toThrow(LogicException::class, 'Billing webhook requires a standalone database transaction');
        expect($user->subscriptions()->count())->toBe(0);
    } finally {
        $user->getConnection()->rollBack();
    }
});

afterEach(function () {
    // Standalone test fixtures cannot leak into a later RefreshDatabase suite.
    if (isset($this->priorBillingIntegrityHttp)) {
        ApiRequestor::setHttpClient($this->priorBillingIntegrityHttp);
        expect($this->denyBillingIntegrityHttp->calls)->toBe(0);
    }
    DB::disconnect();
    RefreshDatabaseState::$migrated = false;
    RefreshDatabaseState::$inMemoryConnections = [];
});
