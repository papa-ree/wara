<tr wire:key="wara-contact-row-{{ $record->getKey() }}"
    class="hover:bg-gray-50/80 dark:hover:bg-gray-800/50 transition-colors duration-150">

    {{-- Nama --}}
    <td class="px-4 py-3.5 w-full max-w-0 sm:max-w-none sm:w-auto">
        <div class="flex items-center gap-3">
            <div class="size-9 rounded-lg bg-teal-50 border border-teal-200/50 dark:bg-teal-900/20 dark:border-teal-700/30 flex items-center justify-center shrink-0">
                <x-lucide-user-round class="size-4 text-teal-600 dark:text-teal-400" />
            </div>
            <div class="min-w-0 flex-1">
                <p class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate">{{ $record->name }}</p>
            </div>
        </div>
    </td>

    {{-- Nomor --}}
    <td class="px-4 py-3.5 hidden sm:table-cell">
        <div class="text-sm font-mono text-gray-700 dark:text-gray-300">
            {{ $record->phone }}
        </div>
    </td>

    {{-- Device --}}
    <td class="px-4 py-3.5 hidden lg:table-cell">
        <div class="text-sm text-gray-700 dark:text-gray-300 truncate max-w-xs">
            {{ $record->device_id }}
        </div>
    </td>

    {{-- Waktu --}}
    <td class="px-4 py-3.5 hidden md:table-cell whitespace-nowrap">
        <div class="text-sm text-gray-700 dark:text-gray-300">
            {{ $record->updated_at }}
        </div>
    </td>
</tr>
