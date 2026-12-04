<?php

namespace Bale\Wara\Livewire\Pages\Landlord\QuickReply;

use Bale\Wara\Models\WaraQuickReply;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Form buat/edit balasan cepat.
 *
 * Shortcut disimpan tanpa garis miring; `/` hanya ditambahkan di UI inbox.
 */
#[Layout('rakaca::layouts.app')]
#[Title('Form Balasan Cepat')]
class Form extends Component
{
    use AuthorizesRequests;

    public ?WaraQuickReply $quickReply = null;

    public string $shortcut = '';

    public string $body = '';

    public function mount(?WaraQuickReply $quickReply = null): void
    {
        $this->authorize('wara.quick_reply.manage');

        $this->quickReply = $quickReply?->exists ? $quickReply : null;

        if ($this->quickReply !== null) {
            $this->shortcut = (string) $this->quickReply->shortcut;
            $this->body = (string) $this->quickReply->body;
        }
    }

    public function save(): void
    {
        $this->authorize('wara.quick_reply.manage');

        $this->shortcut = Str::lower(trim($this->shortcut));

        $validated = $this->validate([
            'shortcut' => [
                'required',
                'string',
                'max:30',
                'regex:/^[a-z0-9_-]+$/',
                Rule::unique('wara_quick_replies', 'shortcut')->ignore($this->quickReply?->getKey()),
            ],
            'body' => ['required', 'string', 'max:4096'],
        ]);

        $reply = $this->quickReply ?? new WaraQuickReply;
        $reply->fill($validated)->save();

        $this->dispatch('toast', message: __('Balasan cepat disimpan.'), type: 'success');
        $this->redirect(route('wara.quick-reply.index'), navigate: true);
    }

    public function render()
    {
        return view('wara::livewire.pages.landlord.quick-reply.form');
    }
}
