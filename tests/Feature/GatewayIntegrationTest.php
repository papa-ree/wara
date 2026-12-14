<?php

use Bale\Wara\Contracts\WaraGateway;
use Bale\Wara\Data\DeviceState;
use Bale\Wara\Exceptions\DeviceNotFoundException;
use Bale\Wara\Exceptions\GatewayException;
use Bale\Wara\Exceptions\WaraException;
use Bale\Wara\Models\WaraClient;
use Bale\Wara\Models\WaraLog;
use Bale\Wara\Models\WaraRoute;
use Bale\Wara\Models\WaraSession;
use Bale\Wara\WaraManager;
use Bale\Wara\WaraServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshTestDatabaseSafely;

uses(RefreshTestDatabaseSafely::class);

beforeEach(function () {
    // Provider di-boot lebih dulu supaya config tervalidasi, baru diubah.
    $this->app->register(WaraServiceProvider::class);

    config()->set('wara.endpoint', 'http://gateway.test');
    config()->set('wara.api_key', 'user:pass');

    $this->manager = app(WaraManager::class);
});

function makeSessionGatewayIntegrationTest(array $overrides = []): WaraSession
{
    static $counter = 0;
    $counter++;

    $session = WaraSession::query()->create(array_merge([
        'device_id' => 'org_auto_'.$counter,
        'jid' => '62851260611'.$counter.'@s.whatsapp.net',
        'display_name' => 'wago prod '.$counter,
        'is_present' => true,
        'is_connected' => true,
        'is_logged_in' => true,
        'last_seen_at' => now(),
    ], $overrides));

    // Jaring pengaman selalu diarahkan ke device yang dibuat test ini, supaya
    // baris §6.5.1 punya tujuan yang valid.
    config()->set('wara.default_device_id', $session->jid);

    return $session;
}

function makeClientGatewayIntegrationTest(): WaraClient
{
    return WaraClient::query()->create([
        'type' => WaraClient::TYPE_SERVICE,
        'name' => 'Client gateway',
        'is_active' => true,
    ]);
}

function makeRouteGatewayIntegrationTest(WaraClient $client, string $deviceId): WaraRoute
{
    $route = new WaraRoute;

    $route->forceFill([
        'client_id' => $client->getKey(),
        'purpose' => 'otp',
        'device_id' => $deviceId,
    ])->save();

    return $route;
}
describe('GowaGateway — header eksplisit (PRD §6.3)', function () {
    it('mengirim X-Device-Id pada setiap call kirim', function () {
        Http::fake(['gateway.test/*' => Http::response(['message_id' => 'msg-1'], 200)]);
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        $this->manager->sendMessage('628999888777', 'halo', 'otp', 'org_2');

        Http::assertSent(fn ($request) => $request->hasHeader('X-Device-Id', 'org_2'));
    });

    it('mengirim nomor tujuan dengan sufiks JID', function () {
        Http::fake(['gateway.test/*' => Http::response(['message_id' => 'msg-1'], 200)]);
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        $this->manager->sendMessage('081999888777', 'halo', 'otp', 'org_2');

        Http::assertSent(fn ($request) => $request['phone'] === '6281999888777@s.whatsapp.net');
    });

    it('tidak menambah sufiks pada JID grup', function () {
        Http::fake(['gateway.test/*' => Http::response(['message_id' => 'msg-1'], 200)]);
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        $this->manager->sendMessage('120363025982934543@g.us', 'halo', 'otp', 'org_2');

        Http::assertSent(fn ($request) => $request['phone'] === '120363025982934543@g.us');
    });

    it('memakai basic auth dari WARA_API_KEY', function () {
        Http::fake(['gateway.test/*' => Http::response(['message_id' => 'msg-1'], 200)]);
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        $this->manager->sendMessage('628999888777', 'halo', 'otp', 'org_2');

        Http::assertSent(fn ($request) => str_contains($request->header('Authorization')[0] ?? '', 'Basic '));
    });
});

describe('GowaGateway — info grup', function () {
    it('mengambil nama grup dari group/info', function () {
        Http::fake([
            'gateway.test/group/info*' => Http::response([
                'results' => ['data' => ['GroupName' => ['Name' => 'Forum Bale']]],
            ], 200),
        ]);

        $nama = app(WaraGateway::class)->groupInfo('dev-1', '120363025982934543@g.us');

        expect($nama)->toBe('Forum Bale');
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_contains($request->url(), 'group_id=120363025982934543%40g.us')
            && $request->hasHeader('X-Device-Id', 'dev-1'));
    });

    it('memakai field Name bila GroupName tidak ada', function () {
        Http::fake([
            'gateway.test/group/info*' => Http::response([
                'results' => ['data' => ['Name' => 'Grup Waras']],
            ], 200),
        ]);

        expect(app(WaraGateway::class)->groupInfo('dev-1', '120363025982934543@g.us'))
            ->toBe('Grup Waras');
    });
});

describe('GowaGateway — device tidak ditemukan (PRD §6.5.3)', function () {
    it('DEVICE_NOT_FOUND diterjemahkan jadi DeviceNotFoundException', function () {
        Http::fake(['gateway.test/*' => Http::response(['code' => 'DEVICE_NOT_FOUND'], 404)]);
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        expect(fn () => $this->manager->sendMessage('628999888777', 'halo', 'otp', 'org_2'))
            ->toThrow(DeviceNotFoundException::class);
    });

    it('DEVICE_ID_REQUIRED dianggap bug sisi Bale, bukan kondisi device', function () {
        Http::fake(['gateway.test/*' => Http::response(['code' => 'DEVICE_ID_REQUIRED'], 400)]);
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        expect(fn () => $this->manager->sendMessage('628999888777', 'halo', 'otp', 'org_2'))
            ->toThrow(GatewayException::class, 'sudah mengirimnya');
    });

    it('HTTP error lain menjadi GatewayException dengan status', function () {
        Http::fake(['gateway.test/*' => Http::response('boom', 500)]);
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        expect(fn () => $this->manager->sendMessage('628999888777', 'halo', 'otp', 'org_2'))
            ->toThrow(GatewayException::class, 'HTTP 500');
    });

    it('body non-JSON ditolak dengan pesan jelas', function () {
        Http::fake(['gateway.test/*' => Http::response('<html>bukan json</html>', 200)]);
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        expect(fn () => $this->manager->sendMessage('628999888777', 'halo', 'otp', 'org_2'))
            ->toThrow(GatewayException::class, 'bukan JSON');
    });
});

describe('pencatatan pesan keluar (PRD §4, §7)', function () {
    it('mencatat wara_logs dengan direction out', function () {
        Http::fake(['gateway.test/*' => Http::response(['message_id' => 'msg-9'], 200)]);
        $session = makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        $result = $this->manager->sendMessage('628999888777', 'halo', 'otp', 'org_2');

        $log = WaraLog::query()->first();

        expect($result->accepted)->toBeTrue()
            ->and($log->direction)->toBe('out')
            ->and($log->device_id)->toBe($session->device_id)
            ->and($log->message_id)->toBe('msg-9')
            ->and($log->body)->toBe('halo')
            ->and($log->status)->toBe('accepted');
    });

    it('gateway menolak -> tetap tercatat dengan status rejected', function () {
        Http::fake(['gateway.test/*' => Http::response(['code' => 'SOMETHING'], 422)]);
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        // Terlempar, tapi log tetap harus ada untuk kebutuhan forensik.
        try {
            $this->manager->sendMessage('628999888777', 'halo', 'otp', 'org_2');
        } catch (GatewayException) {
            // diharapkan
        }

        $log = WaraLog::query()->first();

        expect($log)->not->toBeNull()
            ->and($log->direction)->toBe('out')
            ->and($log->status)->toBe('rejected');
    });

    it('sendOtp memakai template standar', function () {
        Http::fake(['gateway.test/*' => Http::response(['message_id' => 'msg-otp'], 200)]);
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        $this->manager->sendOtp('628999888777', '123456', 'otp', 'org_2');

        Http::assertSent(function ($request) {
            return str_contains($request['message'], '123456');
        });
    });

    it('nomor tujuan tidak valid ditolak sebelum menyentuh gateway', function () {
        Http::fake();
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        expect(fn () => $this->manager->sendMessage('bukan-nomor', 'halo', 'otp', 'org_2'))
            ->toThrow(WaraException::class);

        Http::assertNothingSent();
    });
});

describe('parsing katalog device', function () {
    it('membaca katalog dari wrapper results + field id (bentuk nyata GOWA)', function () {
        // Bentuk ini disalin apa adanya dari GET /devices GOWA 29 Sep 2026.
        Http::fake(['gateway.test/*' => Http::response([
            'code' => 'SUCCESS',
            'message' => 'List devices',
            'results' => [
                ['id' => 'Aduan Agent', 'display_name' => 'Papa', 'state' => 'disconnected', 'created_at' => '2026-09-29T13:42:43Z'],
                ['id' => 'wago prod', 'display_name' => 'Nawasara Agent', 'state' => 'logged_in', 'jid' => '6285126061182@s.whatsapp.net', 'created_at' => '2026-09-29T13:42:43Z'],
            ],
        ], 200)]);

        $devices = $this->manager->listDevices();

        expect($devices->count())->toBe(2)
            ->and($devices->findBySessionId('wago prod')?->jid)->toBe('6285126061182@s.whatsapp.net')
            ->and($devices->findBySessionId('wago prod')?->state)->toBe(DeviceState::LoggedIn)
            ->and($devices->findBySessionId('wago prod')?->displayName)->toBe('Nawasara Agent')
            ->and($devices->findBySessionId('Aduan Agent')?->state)->toBe(DeviceState::Disconnected)
            ->and($devices->findBySessionId('Aduan Agent')?->jid)->toBeNull()
            ->and(count($devices->usable()))->toBe(1);
    });

    it('membaca katalog berbentuk results.data (GOWA 10)', function () {
        Http::fake(['gateway.test/*' => Http::response([
            'code' => 'SUCCESS',
            'message' => 'List devices',
            'results' => [
                'data' => [
                    ['id' => 'wago prod', 'phone_number' => '6285126061182', 'display_name' => 'Nawasara Agent', 'state' => 'logged_in', 'jid' => '6285126061182@s.whatsapp.net'],
                    ['id' => 'Aduan Agent', 'phone_number' => '', 'display_name' => 'Papa', 'state' => 'disconnected', 'jid' => ''],
                ],
                'pagination' => ['limit' => 0, 'offset' => 0, 'total' => 2],
            ],
        ], 200)]);

        $devices = $this->manager->listDevices();

        expect($devices->count())->toBe(2)
            ->and($devices->findBySessionId('wago prod')?->jid)->toBe('6285126061182@s.whatsapp.net')
            ->and($devices->findBySessionId('wago prod')?->state)->toBe(DeviceState::LoggedIn)
            ->and($devices->findBySessionId('Aduan Agent')?->jid)->toBeNull()
            ->and(count($devices->usable()))->toBe(1);
    });

    it('membaca device dari field data', function () {
        Http::fake(['gateway.test/*' => Http::response([
            'data' => [
                ['device_id' => 'org_2', 'jid' => '6285126061182@s.whatsapp.net', 'display_name' => 'wago prod', 'state' => 'logged_in'],
            ],
        ], 200)]);

        $devices = $this->manager->listDevices();

        expect($devices->count())->toBe(1)
            ->and($devices->findBySessionId('org_2')?->jid)->toBe('6285126061182@s.whatsapp.net')
            ->and($devices->findBySessionId('org_2')?->state)->toBe(DeviceState::LoggedIn);
    });

    it('device tanpa jid dianggap belum bisa dipakai', function () {
        Http::fake(['gateway.test/*' => Http::response([
            'data' => [
                ['device_id' => 'org_new', 'jid' => null, 'state' => 'logged_in'],
            ],
        ], 200)]);

        $devices = $this->manager->listDevices();

        expect($devices->findBySessionId('org_new')?->isUsable())->toBeFalse();
    });

    it('membaca device dari array polos tanpa wrapper', function () {
        Http::fake(['gateway.test/*' => Http::response([
            ['device_id' => 'org_3', 'jid' => '6285@s.whatsapp.net', 'state' => 'connected'],
        ], 200)]);

        $devices = $this->manager->listDevices();

        expect($devices->count())->toBe(1)
            ->and($devices->findBySessionId('org_3')?->state)->toBe(DeviceState::Connected);
    });
});

describe('wara:sync-devices (PRD §7.1)', function () {
    it('menyimpan katalog device dari gateway', function () {
        Http::fake(['gateway.test/*' => Http::response([
            'data' => [
                ['device_id' => 'org_2', 'jid' => '6285126061182@s.whatsapp.net', 'display_name' => 'wago prod', 'state' => 'logged_in'],
                ['device_id' => 'org_3', 'jid' => '628000000001@s.whatsapp.net', 'display_name' => 'Aduan Agent', 'state' => 'logged_in'],
            ],
        ], 200)]);

        $this->artisan('wara:sync-devices')->assertSuccessful();

        expect(WaraSession::query()->count())->toBe(2);

        $wagoProd = WaraSession::query()->where('device_id', 'org_2')->first();

        expect($wagoProd->display_name)->toBe('wago prod')
            ->and($wagoProd->is_logged_in)->toBeTrue()
            ->and($wagoProd->is_present)->toBeTrue()
            ->and($wagoProd->last_seen_at)->not->toBeNull();
    });

    it('device yang hilang ditandai offline, BUKAN dihapus', function () {
        $lama = makeSessionGatewayIntegrationTest(['device_id' => 'org_lama', 'jid' => '6285@s.whatsapp.net']);
        $client = makeClientGatewayIntegrationTest();
        $route = makeRouteGatewayIntegrationTest($client, 'org_lama');

        Http::fake(['gateway.test/*' => Http::response([
            'data' => [
                ['device_id' => 'org_baru', 'jid' => '6286@s.whatsapp.net', 'state' => 'logged_in'],
            ],
        ], 200)]);

        $this->artisan('wara:sync-devices')->assertSuccessful();

        $lama->refresh();

        expect(WaraSession::query()->count())->toBe(2)
            ->and($lama->is_present)->toBeFalse()
            ->and($lama->is_logged_in)->toBeFalse()
            // Route milik client harus tetap utuh walau device-nya offline.
            ->and($route->fresh()->device_id)->toBe('org_lama');
    });

    it('device tanpa route yang hilang dari gateway langsung dihapus', function () {
        makeSessionGatewayIntegrationTest(['device_id' => 'org_hantu', 'jid' => '6287@s.whatsapp.net']);

        Http::fake(['gateway.test/*' => Http::response([
            'data' => [
                ['device_id' => 'org_baru', 'jid' => '6286@s.whatsapp.net', 'state' => 'logged_in'],
            ],
        ], 200)]);

        $this->artisan('wara:sync-devices')->assertSuccessful();

        // Ghost tanpa route = tidak ada keputusan admin yang hilang, jadi
        // dibersihkan. Device yang masih dipakai route adalah tanggung jawab
        // test "device yang hilang ditandai offline".
        expect(WaraSession::query()->where('device_id', 'org_hantu')->exists())->toBeFalse()
            ->and(WaraSession::query()->count())->toBe(1);
    });

    it('dry-run melaporkan rencana hapus tanpa menulis database', function () {
        makeSessionGatewayIntegrationTest(['device_id' => 'org_hantu', 'jid' => '6287@s.whatsapp.net']);

        Http::fake(['gateway.test/*' => Http::response([
            'data' => [
                ['device_id' => 'org_baru', 'jid' => '6286@s.whatsapp.net', 'state' => 'logged_in'],
            ],
        ], 200)]);

        $this->artisan('wara:sync-devices', ['--dry-run' => true])->assertSuccessful();

        expect(WaraSession::query()->where('device_id', 'org_hantu')->exists())->toBeTrue();
    });

    it('sync tidak pernah menimpa route milik client', function () {
        $session = makeSessionGatewayIntegrationTest(['device_id' => 'org_2', 'jid' => '6285126061182@s.whatsapp.net', 'display_name' => 'nama lama']);
        $client = makeClientGatewayIntegrationTest();
        $route = makeRouteGatewayIntegrationTest($client, 'org_2');

        Http::fake(['gateway.test/*' => Http::response([
            'data' => [
                ['device_id' => 'org_2', 'jid' => '6285126061182@s.whatsapp.net', 'display_name' => 'nama dari gateway', 'state' => 'logged_in'],
            ],
        ], 200)]);

        $this->artisan('wara:sync-devices')->assertSuccessful();

        $session->refresh();

        expect($session->display_name)->toBe('nama dari gateway')
            ->and($route->fresh()->device_id)->toBe('org_2');
    });

    it('gateway tidak dapat dihubungi tidak mengubah data lama', function () {
        $session = makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        Http::fake(['gateway.test/*' => Http::response('gateway down', 503)]);

        $this->artisan('wara:sync-devices')->assertFailed();

        expect(WaraSession::query()->count())->toBe(1)
            ->and($session->fresh()->is_present)->toBeTrue();
    });

    it('gateway melaporkan nol device tidak menandai semua device offline', function () {
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        Http::fake(['gateway.test/*' => Http::response(['data' => []], 200)]);

        $this->artisan('wara:sync-devices')->assertSuccessful();

        expect(WaraSession::query()->first()->is_present)->toBeTrue();
    });
});

describe('wara:poll-status (PRD §8.3)', function () {
    it('memperbarui status device dari gateway', function () {
        $session = makeSessionGatewayIntegrationTest(['device_id' => 'org_2', 'is_logged_in' => false, 'is_connected' => false]);

        Http::fake(['gateway.test/*' => Http::response(['state' => 'logged_in'], 200)]);

        $this->artisan('wara:poll-status')->assertSuccessful();

        $session->refresh();

        expect($session->is_logged_in)->toBeTrue()
            ->and($session->is_present)->toBeTrue();
    });

    it('melaporkan device yang perlu pairing ulang tanpa menggagalkan perintah', function () {
        config()->set('wara.offline_alert_after_minutes', 10);

        makeSessionGatewayIntegrationTest([
            'device_id' => 'org_gak_siap',
            'is_connected' => false,
            'is_logged_in' => false,
            'last_seen_at' => now()->subHour(),
        ]);

        Http::fake(['gateway.test/*' => Http::response(['state' => 'disconnected'], 200)]);

        $this->artisan('wara:poll-status')->assertSuccessful();
    });

    it('menandai device yang perlu pairing ulang sebagai kegagalan dengan --fail-on-unhealthy', function () {
        config()->set('wara.offline_alert_after_minutes', 10);

        makeSessionGatewayIntegrationTest([
            'device_id' => 'org_gak_siap',
            'is_connected' => false,
            'is_logged_in' => false,
            'last_seen_at' => now()->subHour(),
        ]);

        Http::fake(['gateway.test/*' => Http::response(['state' => 'disconnected'], 200)]);

        $this->artisan('wara:poll-status', ['--fail-on-unhealthy' => true])->assertFailed();
    });

    it('semua device baik => sukses', function () {
        makeSessionGatewayIntegrationTest(['device_id' => 'org_2']);

        Http::fake(['gateway.test/*' => Http::response(['state' => 'logged_in'], 200)]);

        $this->artisan('wara:poll-status')->assertSuccessful();
    });
});

describe('jadwal wara:poll-status', function () {
    it('mengikuti interval dari config', function () {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'wara:poll-status'));

        expect($event)->not->toBeNull()
            ->and($event->expression)->toBe('*/2 * * * *');
    });
});

describe('batas gateway tidak bocor (PRD §11.2)', function () {
    it('hanya adapter yang boleh menyebut sufiks JID gateway', function () {
        $adapter = file_get_contents(__DIR__.'/../../src/Gateways/GowaGateway.php');

        expect($adapter)->toContain('@s.whatsapp.net');

        // Manager dan controller tidak boleh menyebutnya.
        $manager = file_get_contents(__DIR__.'/../../src/WaraManager.php');
        $controller = file_get_contents(__DIR__.'/../../src/Http/Controllers/WebhookController.php');

        expect($manager)->not->toContain('@s.whatsapp.net')
            ->and($controller)->not->toContain('@s.whatsapp.net');
    });

    it('hanya adapter yang boleh menyebut header signature', function () {
        $adapter = file_get_contents(__DIR__.'/../../src/Gateways/GowaGateway.php');
        $manager = file_get_contents(__DIR__.'/../../src/WaraManager.php');

        expect($adapter)->toContain('X-Hub-Signature-256')
            ->and($manager)->not->toContain('X-Hub-Signature-256');
    });
});

describe('branding pesan per client (header/footer)', function () {
    it('header dan footer ditempelkan ke pesan yang dikirim ke gateway', function () {
        Http::fake(['gateway.test/*' => Http::response(['message_id' => 'msg-brand'], 200)]);
        $session = makeSessionGatewayIntegrationTest();

        $client = makeClientGatewayIntegrationTest();
        $client->forceFill([
            'header_enabled' => true,
            'header_text' => 'Halo dari Bale',
            'footer_enabled' => true,
            'footer_text' => 'Jangan balas pesan ini',
        ])->save();

        $this->manager->sendMessage('628999888777', 'isi pesan', null, $session->device_id, null, null, $client);

        Http::assertSent(function ($request) {
            return str_starts_with($request['message'], "Halo dari Bale\n\n")
                && str_contains($request['message'], 'isi pesan')
                && str_ends_with($request['message'], "\n\nJangan balas pesan ini");
        });

        // Yang tercatat di log adalah pesan yang BENAR-BENAR dikirim,
        // bukan body mentah sebelum branding.
        expect(WaraLog::query()->first()->body)
            ->toContain("Halo dari Bale\n\nisi pesan\n\nJangan balas pesan ini");
    });

    it('client tanpa branding mengirim pesan apa adanya', function () {
        Http::fake(['gateway.test/*' => Http::response(['message_id' => 'msg-plain'], 200)]);
        $session = makeSessionGatewayIntegrationTest();

        $client = makeClientGatewayIntegrationTest();

        $this->manager->sendMessage('628999888777', 'isi pesan', null, $session->device_id, null, null, $client);

        Http::assertSent(fn ($request) => $request['message'] === 'isi pesan');
    });

    it('toggle mati berarti teks tidak ditempelkan walau kolomnya terisi', function () {
        Http::fake(['gateway.test/*' => Http::response(['message_id' => 'msg-off'], 200)]);
        $session = makeSessionGatewayIntegrationTest();

        $client = makeClientGatewayIntegrationTest();
        $client->forceFill([
            'header_enabled' => false,
            'header_text' => 'Draft header',
            'footer_enabled' => false,
            'footer_text' => 'Draft footer',
        ])->save();

        $this->manager->sendMessage('628999888777', 'isi pesan', null, $session->device_id, null, null, $client);

        Http::assertSent(fn ($request) => $request['message'] === 'isi pesan');
    });

    it('pemanggil tanpa client (jalur internal) tidak diberi branding', function () {
        Http::fake(['gateway.test/*' => Http::response(['message_id' => 'msg-internal'], 200)]);
        $session = makeSessionGatewayIntegrationTest();

        $this->manager->sendMessage('628999888777', 'isi pesan', null, $session->device_id);

        Http::assertSent(fn ($request) => $request['message'] === 'isi pesan');
    });
});

describe('GowaGateway - cek nomor WhatsApp', function () {
    it('membaca results.is_on_whatsapp dan mengirim nomor polos', function () {
        Http::fake([
            'gateway.test/user/check*' => Http::response([
                'code' => 'SUCCESS',
                'results' => ['is_on_whatsapp' => true],
            ], 200),
        ]);
        $session = makeSessionGatewayIntegrationTest(['device_id' => 'org_check']);

        $result = $this->manager->isOnWhatsApp('081234567890', null, $session->device_id);

        expect($result)->toBeTrue();
        Http::assertSent(function ($request) {
            return $request->hasHeader('X-Device-Id', 'org_check')
                && $request['phone'] === '6281234567890';
        });
    });

    it('nomor tanpa akun WhatsApp menghasilkan false', function () {
        Http::fake([
            'gateway.test/user/check*' => Http::response([
                'results' => ['is_on_whatsapp' => false],
            ], 200),
        ]);
        $session = makeSessionGatewayIntegrationTest();

        expect($this->manager->isOnWhatsApp('081234567890', null, $session->device_id))->toBeFalse();
    });
});
