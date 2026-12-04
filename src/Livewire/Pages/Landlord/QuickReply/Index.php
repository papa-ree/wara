<?php

namespace Bale\Wara\Livewire\Pages\Landlord\QuickReply;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Daftar balasan cepat. Query dan hapus milik `Section\QuickReplyTable`.
 */
#[Layout('rakaca::layouts.app')]
#[Title('Balasan Cepat')]
class Index extends Component
{
    use AuthorizesRequests;

    public function mount(): void
    {
        $this->authorize('wara.quick_reply.read');
    }

    public function render()
    {
        return view('wara::livewire.pages.landlord.quick-reply.index');
    }
}
