<tr wire:key="wara-quick-reply-row-{{ $record->getKey() }}"
    class="hover:bg-gray-50/80 dark:hover:bg-gray-800/50 transition-colors duration-150">

    {{-- Shortcut: satu-satunya kolom yang dipakai operator untuk memanggil
    balasan ini, jadi jadi anchor di mobile. --}}
    <td class="px-4 py-3.5 w-full max-w-0 sm:max-w-none sm:w-auto">
        <span class="inline-flex items-center rounded-md bg-gray-100 px-2 py-0.5 font-mono text-sm text-gray-900 dark:bg-gray-800 dark:text-gray-100">
            /{{ $record->shortcut }}
        </span>
    </td>

    <td class="px-4 py-3.5">
        <p class="text-sm text-gray-700 dark:text-gray-300 truncate max-w-md">
            {{ \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish($record->body), 80) }}
        </p>
    </td>

    <td class="px-4 py-3.5 hidden md:table-cell">
        <span class="text-sm text-gray-700 dark:text-gray-300">
            {{ $record->updated_at }}
        </span>
    </td>

    <td class="px-4 py-3.5 whitespace-nowrap w-px">
        <livewire:core.shared-components.item-actions
            :editUrl="route('wara.quick-reply.edit', $record->getKey())"
            :deleteId="$record->getKey()"
            deleteEvent="deleteQuickReply"
            :navigate="false"
            confirmMessage="{{ __('Balasan cepat ini akan dihapus untuk semua operator.') }}"
            wire:key="item-actions-{{ $record->getKey() }}" />
    </td>
</tr>
