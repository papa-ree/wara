<?php

namespace Bale\Wara\Livewire\Pages\Landlord\Contact;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Address book yang tersimpan di tiap device gateway.
 *
 * Halaman ini read-only: sumber kebenarannya gateway, dan `syncContacts()`
 * hanya menambah/menyegarkan baris. Tidak ada hapus manual supaya nama yang
 * sudah dipelajari dari gateway tidak hilang karena salah klik.
 */
#[Layout('rakaca::layouts.app')]
#[Title('Kontak WhatsApp')]
class Index extends Component
{
    use AuthorizesRequests;

    public function mount(): void
    {
        $this->authorize('wara.device.read');
    }

    public function render()
    {
        return view('wara::livewire.pages.landlord.contact.index');
    }
}
