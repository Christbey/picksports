<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware(['web', 'verified'])->get('/__test/verified', fn () => response('Allowed'));
});

test('local authenticated users can proceed without changing verification status', function () {
    app()->instance('env', 'local');
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get('/__test/verified')->assertOk()->assertSee('Allowed');

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('nonlocal environments still require email verification', function (string $environment) {
    app()->instance('env', $environment);
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get('/__test/verified')->assertRedirect(route('verification.notice'));
})->with(['production', 'staging', 'testing']);

test('local anonymous visitors cannot bypass the verified middleware', function () {
    app()->instance('env', 'local');

    $this->get('/__test/verified')->assertRedirect(route('verification.notice'));
});
