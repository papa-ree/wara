<?php

use App\Models\User;
use Bale\Wara\Jobs\SyncContactsJob;
use Bale\Wara\Livewire\Pages\Landlord\Contact\Index as ContactIndex;
use Bale\Wara\Livewire\Pages\Landlord\Contact\Section\ContactTable;
use Bale\Wara\Models\WaraContact;
use Bale\Wara\Models\WaraSession;
use Bale\Wara\WaraServiceProvider;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\RefreshTestDatabaseSafely;

uses(RefreshTestDatabaseSafely::class);

beforeEach(function () {
    $this->app->register(WaraServiceProvider::class);

    config()->set('wara.index_key', 'kunci-index-test-wara');

    $this->user = User::factory()->create();
    $this->user->assignRole(Role::create(['name' => 'admin']));
    $this->actingAs($this->user);
});

function makeContact(string $name, string $phone, string $deviceId = 'dev-a'): WaraContact
{
    return WaraContact::query()->create([
        'device_id' => $deviceId,
        'phone' => $phone,
        'name' => $name,
    ]);
}

function contactTable()
{
    return Livewire::test('core-shared-components::data-table', [
        'model' => WaraContact::class,
        'rowView' => 'wara::livewire.pages.landlord.contact.section.contact-row',
        'columns' => [['key' => 'name', 'label' => 'Nama']],
        'searchable' => ['name'],
        'searchUsing' => WaraContact::class.'::searchForTable',
    ]);
}

describe('halaman kontak', function () {
    it('menolak tanpa permission wara.device.read', function () {
        Livewire::test(ContactIndex::class)->assertForbidden();
    });

    it('mengizinkan dengan permission wara.device.read', function () {
        Permission::create(['name' => 'wara.device.read']);
        $this->user->givePermissionTo('wara.device.read');

        Livewire::test(ContactIndex::class)->assertOk();
    });

    it('menawarkan device dari katalog sebagai filter', function () {
        WaraSession::query()->create([
            'device_id' => 'dev-a', 'jid' => '628000000001@s.whatsapp.net',
            'display_name' => 'Device A', 'is_present' => true,
            'is_connected' => true, 'is_logged_in' => true, 'last_seen_at' => now(),
        ]);

        $device = collect(Livewire::test(ContactTable::class)->get('filterOptions'))->firstWhere('key', 'device_id');

        expect($device['options'])->toHaveKey('dev-a', 'Device A');
    });
});

describe('sinkronisasi kontak', function () {
    beforeEach(function () {
        Permission::firstOrCreate(['name' => 'wara.device.read', 'guard_name' => 'web']);
        $this->user->givePermissionTo('wara.device.read');
    });

    it('hanya menawarkan device yang login', function () {
        WaraSession::query()->create([
            'device_id' => 'dev-a', 'jid' => '628000000001@s.whatsapp.net',
            'display_name' => 'Device A', 'is_present' => true,
            'is_connected' => true, 'is_logged_in' => true, 'last_seen_at' => now(),
        ]);
        WaraSession::query()->create([
            'device_id' => 'dev-b', 'jid' => '628000000002@s.whatsapp.net',
            'display_name' => 'Device B', 'is_present' => true,
            'is_connected' => true, 'is_logged_in' => false, 'last_seen_at' => now(),
        ]);

        $options = Livewire::test(ContactIndex::class)->get('deviceOptions');

        expect(collect($options)->pluck('value')->all())->toBe(['dev-a']);
    });

    it('mengantrekan sinkronisasi untuk device terpilih', function () {
        Queue::fake();

        WaraSession::query()->create([
            'device_id' => 'dev-a', 'jid' => '628000000001@s.whatsapp.net',
            'display_name' => 'Device A', 'is_present' => true,
            'is_connected' => true, 'is_logged_in' => true, 'last_seen_at' => now(),
        ]);

        Livewire::test(ContactIndex::class)
            ->set('deviceId', 'dev-a')
            ->call('syncContacts')
            ->assertHasNoErrors()
            ->assertDispatched('toast', type: 'success');

        Queue::assertPushed(SyncContactsJob::class, fn (SyncContactsJob $job) => $job->deviceId === 'dev-a');
    });

    it('menolak device di luar daftar', function () {
        Queue::fake();

        WaraSession::query()->create([
            'device_id' => 'dev-a', 'jid' => '628000000001@s.whatsapp.net',
            'display_name' => 'Device A', 'is_present' => true,
            'is_connected' => true, 'is_logged_in' => true, 'last_seen_at' => now(),
        ]);

        Livewire::test(ContactIndex::class)
            ->set('deviceId', 'dev-lain')
            ->call('syncContacts')
            ->assertHasErrors(['deviceId']);

        Queue::assertNotPushed(SyncContactsJob::class);
    });
});

describe('pencarian kontak', function () {
    it('mencocokkan nomor persis saja', function () {
        makeContact('Budi Santoso', '628123456789');
        makeContact('Siti', '628999888777');

        contactTable()
            ->set('query', '628123456789')
            ->assertSee('Budi Santoso')
            ->assertDontSee('Siti');

        contactTable()
            ->set('query', '6281234')
            ->assertDontSee('Budi Santoso');
    });

    it('tetap mencari nama dengan LIKE', function () {
        makeContact('Budi Santoso', '628123456789');

        contactTable()
            ->set('query', 'budi')
            ->assertSee('Budi Santoso');
    });
});
