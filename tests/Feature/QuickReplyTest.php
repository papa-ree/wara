<?php

use App\Models\User;
use Bale\Wara\Livewire\Pages\Landlord\QuickReply\Form as QuickReplyForm;
use Bale\Wara\Livewire\Pages\Landlord\QuickReply\Index as QuickReplyIndex;
use Bale\Wara\Livewire\Pages\Landlord\QuickReply\Section\QuickReplyTable;
use Bale\Wara\Models\WaraQuickReply;
use Bale\Wara\WaraServiceProvider;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\RefreshTestDatabaseSafely;

uses(RefreshTestDatabaseSafely::class);

beforeEach(function () {
    $this->app->register(WaraServiceProvider::class);

    foreach (['wara.quick_reply.read', 'wara.quick_reply.manage'] as $name) {
        Permission::create(['name' => $name]);
    }

    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

describe('daftar balasan cepat', function () {
    it('menolak tanpa permission baca', function () {
        Livewire::test(QuickReplyIndex::class)->assertForbidden();
    });

    it('menampilkan shortcut dan pratinjau isi', function () {
        $this->user->givePermissionTo('wara.quick_reply.read');

        WaraQuickReply::query()->create([
            'shortcut' => 'salam',
            'body' => 'Halo, terima kasih sudah menghubungi kami.',
        ]);

        Livewire::test(QuickReplyIndex::class)
            ->assertOk()
            ->assertSee('/salam')
            ->assertSee('Halo, terima kasih');
    });
});

describe('form balasan cepat', function () {
    beforeEach(fn () => $this->user->givePermissionTo('wara.quick_reply.read', 'wara.quick_reply.manage'));

    it('menyimpan shortcut dalam huruf kecil tanpa spasi tepi', function () {
        Livewire::test(QuickReplyForm::class)
            ->set('shortcut', '  SALAM ')
            ->set('body', 'Halo semua.')
            ->call('save')
            ->assertHasNoErrors();

        expect(WaraQuickReply::query()->where('shortcut', 'salam')->exists())->toBeTrue();
    });

    it('menolak shortcut duplikat', function () {
        WaraQuickReply::query()->create(['shortcut' => 'salam', 'body' => 'Lama']);

        Livewire::test(QuickReplyForm::class)
            ->set('shortcut', 'SALAM')
            ->set('body', 'Baru')
            ->call('save')
            ->assertHasErrors(['shortcut']);
    });

    it('menolak shortcut di luar huruf, angka, garis bawah, dan tanda hubung', function () {
        Livewire::test(QuickReplyForm::class)
            ->set('shortcut', 'salam pagi')
            ->set('body', 'Halo')
            ->call('save')
            ->assertHasErrors(['shortcut']);
    });
});

describe('hapus balasan cepat', function () {
    it('menghapus lewat event khusus dengan permission kelola', function () {
        $this->user->givePermissionTo('wara.quick_reply.read', 'wara.quick_reply.manage');

        $reply = WaraQuickReply::query()->create(['shortcut' => 'salam', 'body' => 'Halo']);

        Livewire::test(QuickReplyTable::class)
            ->dispatch('deleteQuickReply', id: $reply->getKey())
            ->assertDispatched('toast', type: 'success');

        expect(WaraQuickReply::query()->find($reply->getKey()))->toBeNull();
    });

    it('menolak hapus tanpa permission kelola', function () {
        $this->user->givePermissionTo('wara.quick_reply.read');

        $reply = WaraQuickReply::query()->create(['shortcut' => 'salam', 'body' => 'Halo']);

        Livewire::test(QuickReplyTable::class)
            ->dispatch('deleteQuickReply', id: $reply->getKey())
            ->assertForbidden();

        expect(WaraQuickReply::query()->find($reply->getKey()))->not->toBeNull();
    });
});
