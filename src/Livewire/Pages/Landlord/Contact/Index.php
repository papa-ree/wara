<?php

namespace Bale\Wara\Livewire\Pages\Landlord\Contact;

use Bale\Wara\Jobs\SyncContactsJob;
use Bale\Wara\Models\WaraSession;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Address book yang tersimpan di tiap device gateway.
 *
 * Halaman ini read-only: sumber kebenarannya gateway, dan sinkronisasi hanya
 * menambah/menyegarkan baris. Tidak ada hapus manual supaya nama yang sudah
 * dipelajari dari gateway tidak hilang karena salah klik.
 */
#[Layout('rakaca::layouts.app')]
#[Title('Kontak WhatsApp')]
class Index extends Component
{
    use AuthorizesRequests;

    /**
     * Device yang dipilih untuk sinkronisasi manual.
     */
    public string $deviceId = '';

    /**
     * Hanya device login: gateway tidak bisa membaca address book device mati.
     *
     * @var array<int, array{label: string, value: string}>
     */
    public array $deviceOptions = [];

    public function mount(): void
    {
        $this->authorize('wara.device.read');

        $this->deviceOptions = WaraSession::query()
            ->where('is_logged_in', true)
            ->orderBy('display_name')
            ->get()
            ->map(fn (WaraSession $device) => [
                'label' => $device->display_name ?? $device->device_id,
                'value' => $device->device_id,
            ])
            ->all();
    }

    public function syncContacts(): void
    {
        $this->validate([
            'deviceId' => ['required', Rule::in(array_column($this->deviceOptions, 'value'))],
        ], [], ['deviceId' => __('Device')]);

        SyncContactsJob::dispatch($this->deviceId);

        $this->dispatch('toast', message: __('Sinkronisasi kontak diantrekan.'), type: 'success');
    }

    public function render()
    {
        return view('wara::livewire.pages.landlord.contact.index');
    }
}
