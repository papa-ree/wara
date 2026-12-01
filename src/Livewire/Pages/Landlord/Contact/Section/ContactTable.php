<?php

namespace Bale\Wara\Livewire\Pages\Landlord\Contact\Section;

use Bale\Wara\Models\WaraSession;
use Illuminate\Support\Collection;
use Livewire\Component;

class ContactTable extends Component
{
    /**
     * Device untuk dropdown filter.
     *
     * @var Collection<int, WaraSession>
     */
    public Collection $devices;

    /**
     * @var array<int, array<string, mixed>>
     */
    public array $filterOptions = [];

    public function mount(): void
    {
        $this->devices = WaraSession::query()->orderBy('display_name')->get();

        $this->filterOptions = [
            [
                'key' => 'device_id',
                'label' => __('Device'),
                'allLabel' => __('Semua Device'),
                'options' => $this->devices
                    ->mapWithKeys(fn (WaraSession $device) => [
                        $device->device_id => $device->display_name ?? $device->device_id,
                    ])
                    ->all(),
            ],
        ];
    }

    public function render()
    {
        return view('wara::livewire.pages.landlord.contact.section.contact-table');
    }
}
