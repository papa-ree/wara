<?php

namespace Bale\Wara\Livewire\Pages\Landlord\QuickReply\Section;

use Bale\Core\Traits\HasDeleteOption;
use Bale\Wara\Models\WaraQuickReply;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Tabel balasan cepat.
 *
 * 🔴 Hapus memakai event sendiri (`deleteQuickReply`) supaya
 * `data-table` generik tidak menghapus lebih dulu tanpa izin
 * `wara.quick_reply.manage`.
 */
class QuickReplyTable extends Component
{
    use AuthorizesRequests, HasDeleteOption;

    protected string $modelClass = WaraQuickReply::class;

    public function mount(): void
    {
        $this->authorize('wara.quick_reply.read');
    }

    #[On('deleteQuickReply')]
    public function deleteQuickReply($id): void
    {
        $this->deleteId = $id;
        $this->performDelete();
    }

    public function performDelete(string $message = 'Balasan cepat dihapus.')
    {
        $this->authorize('wara.quick_reply.manage');

        $reply = WaraQuickReply::query()->find($this->deleteId);

        if ($reply === null) {
            $this->dispatch('toast', message: __('Balasan cepat tidak ditemukan.'), type: 'error');

            return;
        }

        $reply->delete();

        $this->dispatch('toast', message: $message, type: 'success');
    }

    public function render()
    {
        return view('wara::livewire.pages.landlord.quick-reply.section.quick-reply-table');
    }
}
