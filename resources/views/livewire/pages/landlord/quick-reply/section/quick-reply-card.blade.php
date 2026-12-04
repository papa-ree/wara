{{-- Card untuk layar sempit. Data-table menyajikannya di bawah md, di atas
     tabel desktop yang disembunyikan. --}}
<div wire:key="wara-quick-reply-card-{{ $record->getKey() }}"
    class="flex items-start justify-between gap-3 px-4 py-3.5">

    <div class="min-w-0 flex-1">
        <div class="flex items-center gap-2">
            <span class="inline-flex items-center rounded-md bg-gray-100 px-2 py-0.5 font-mono text-sm text-gray-900 dark:bg-gray-800 dark:text-gray-100">
                /{{ $record->shortcut }}
            </span>
            <span class="text-xs text-gray-400 dark:text-gray-500">{{ $record->updated_at }}</span>
        </div>

        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300 line-clamp-2">
            {{ \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish($record->body), 120) }}
        </p>
    </div>

    <livewire:core.shared-components.item-actions
        :editUrl="route('wara.quick-reply.edit', $record->getKey())"
        :deleteId="$record->getKey()"
        deleteEvent="deleteQuickReply"
        :navigate="false"
        confirmMessage="{{ __('Balasan cepat ini akan dihapus untuk semua operator.') }}"
        wire:key="item-actions-{{ $record->getKey() }}" />
</div>
