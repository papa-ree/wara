<?php

use Bale\Wara\Jobs\SyncContactsJob;
use Bale\Wara\Models\WaraClient;
use Bale\Wara\Models\WaraRoute;
use Bale\Wara\Models\WaraSession;
use Bale\Wara\WaraManager;
use Bale\Wara\WaraServiceProvider;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshTestDatabaseSafely;

uses(RefreshTestDatabaseSafely::class);

beforeEach(function () {
    $this->app->register(WaraServiceProvider::class);
});

function syncContactsSession(string $deviceId, bool $loggedIn = true): WaraSession
{
    return WaraSession::query()->create([
        'device_id' => $deviceId,
        'jid' => $deviceId.'@s.whatsapp.net',
        'display_name' => $deviceId,
        'is_present' => true,
        'is_connected' => true,
        'is_logged_in' => $loggedIn,
        'last_seen_at' => now(),
    ]);
}

function syncContactsRoute(string $deviceId, string $purpose): WaraRoute
{
    $client = WaraClient::query()->create([
        'type' => WaraClient::TYPE_SERVICE,
        'name' => 'Client '.$deviceId.' '.$purpose,
        'is_active' => true,
    ]);

    $route = new WaraRoute;

    $route->forceFill([
        'client_id' => $client->getKey(),
        'purpose' => $purpose,
        'device_id' => $deviceId,
    ])->save();

    return $route;
}

it('menyinkronkan satu device saat deviceId diberikan', function () {
    $wara = Mockery::mock(WaraManager::class);
    $wara->shouldReceive('syncContacts')->once()->with('dev-a');

    (new SyncContactsJob('dev-a'))->handle($wara);
});

it('hanya menyinkronkan device samvada yang login tanpa deviceId', function () {
    syncContactsSession('dev-login');
    syncContactsSession('dev-logout', false);
    syncContactsSession('dev-otp');

    syncContactsRoute('dev-login', 'samvada');
    syncContactsRoute('dev-logout', 'samvada');
    syncContactsRoute('dev-otp', 'otp');
    syncContactsRoute('dev-login', 'notifikasi');

    $wara = Mockery::mock(WaraManager::class);
    $wara->shouldReceive('syncContacts')->once()->with('dev-login');

    (new SyncContactsJob)->handle($wara);
});

it('melewati device yang gagal dan melanjutkan sisanya', function () {
    syncContactsSession('dev-a');
    syncContactsSession('dev-b');

    syncContactsRoute('dev-a', 'samvada');
    syncContactsRoute('dev-b', 'samvada');

    $wara = Mockery::mock(WaraManager::class);
    $wara->shouldReceive('syncContacts')->once()->with('dev-a')->andThrow(new RuntimeException('gateway mati'));
    $wara->shouldReceive('syncContacts')->once()->with('dev-b');

    (new SyncContactsJob)->handle($wara);
});

it('mengantrekan job lewat command', function () {
    Queue::fake();

    $this->artisan('wara:sync-contacts', ['--device' => 'dev-a'])->assertSuccessful();

    Queue::assertPushed(SyncContactsJob::class, fn (SyncContactsJob $job) => $job->deviceId === 'dev-a');
});
