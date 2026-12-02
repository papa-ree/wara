<div class="space-y-6">
    <x-wara::hero
        :title="__('Kontak WhatsApp')"
        :subtitle="__('Address book yang tersimpan di device gateway, dipakai untuk menamai percakapan.')"
        icon="book-user"
        :badge="__('Read-only')"
        badge-color="sky">
        <x-slot name="meta">
            <span class="inline-flex items-center gap-1.5">
                <x-lucide-lock class="size-3.5" />
                {{ __('Nomor tersimpan terenkripsi') }}
            </span>
            <span class="inline-flex items-center gap-1.5">
                <x-lucide-search class="size-3.5" />
                {{ __('Cari nomor harus persis') }}
            </span>
        </x-slot>
    </x-wara::hero>

    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
        <div class="flex flex-col gap-3 border-b border-gray-200 px-5 py-4 dark:border-gray-700 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300">
                    <x-lucide-refresh-cw class="size-4" />
                </div>
                <div class="min-w-0">
                    <h2 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Sinkronkan kontak') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('Berjalan otomatis tiap hari. Tombol ini menarik address book sekarang.') }}
                    </p>
                </div>
            </div>
        </div>

        @if ($deviceOptions === [])
            <div class="flex flex-col items-center justify-center py-10 text-center">
                <span class="flex size-12 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400">
                    <x-lucide-smartphone class="size-6" />
                </span>
                <p class="mt-3 text-sm font-medium text-gray-700 dark:text-gray-300">
                    {{ __('Belum ada device yang login.') }}
                </p>
                <p class="mt-1 max-w-sm text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Sinkronisasi kontak butuh device gateway yang sudah terhubung.') }}
                </p>
            </div>
        @else
            <form wire:submit="syncContacts" class="grid gap-4 p-4 sm:p-5 md:grid-cols-[minmax(0,20rem)_auto] md:items-end md:justify-start">
                <div>
                    <x-core::select-dropdown
                        :label="__('Device')"
                        :items="$deviceOptions"
                        model="deviceId"
                        labelField="label"
                        valueField="value"
                        placeholder="{{ __('Pilih device') }}" />

                    @error('deviceId')
                        <p class="mt-1 text-xs text-rose-600 dark:text-rose-400">{{ $message }}</p>
                    @enderror
                </div>

                <x-core::button
                    type="submit"
                    label="{{ __('Sinkronkan Kontak') }}"
                    wire:loading.attr="disabled"
                    wire:target="syncContacts">
                    <x-slot name="icon"><x-lucide-refresh-cw class="size-4" /></x-slot>
                </x-core::button>
            </form>
        @endif
    </div>

    <livewire:wara.pages.landlord.contact.section.contact-table />
</div>
