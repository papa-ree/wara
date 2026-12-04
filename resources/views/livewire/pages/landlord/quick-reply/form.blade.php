<div class="space-y-6">
    <x-core::breadcrumb
        :items="[['label' => __('Balasan Cepat'), 'route' => 'wara.quick-reply.index']]"
        :active="$quickReply?->exists ? __('Edit Balasan') : __('Balasan Baru')" />

    <x-wara::hero
        :title="$quickReply?->exists ? __('Edit Balasan Cepat') : __('Balasan Cepat Baru')"
        :subtitle="__('Shortcut dipanggil dengan / di kolom balasan inbox. Isinya menggantikan /shortcut saat dipilih.')"
        icon="message-square-text"
        :badge="__('Balasan Cepat')">
        <x-slot name="actions">
            <a href="{{ route('wara.quick-reply.index') }}"
               class="inline-flex items-center gap-2 rounded-xl bg-white/15 px-4 py-2.5 text-sm font-semibold text-white ring-1 ring-white/20 backdrop-blur-sm transition hover:bg-white/25 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70">
                <x-lucide-arrow-left class="size-4" />
                {{ __('Kembali ke daftar') }}
            </a>
        </x-slot>
    </x-wara::hero>

    <form wire:submit="save" class="space-y-6">
        <x-wara::card
            :title="__('Isi Balasan')"
            :subtitle="__('Shortcut harus unik; isi pesan boleh panjang.')"
            icon="message-square-text"
            accent="teal">
            <div class="space-y-4">
                <div class="sm:max-w-xs">
                    <x-core::label :value="__('Shortcut')" for="shortcut" />
                    <div class="flex items-stretch">
                        <span class="inline-flex items-center rounded-l-xl border border-r-0 border-gray-300 bg-gray-50 px-3 text-sm font-mono text-gray-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-400">/</span>
                        <x-core::input
                            id="shortcut"
                            type="text"
                            wire:model="shortcut"
                            maxlength="30"
                            autocomplete="off"
                            placeholder="{{ __('salam') }}"
                            class="focus:!border-teal-500 focus:!ring-teal-500 rounded-l-none" />
                    </div>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('Huruf kecil, angka, garis bawah, atau tanda hubung.') }}
                    </p>
                    <x-core::input-error for="shortcut" class="mt-1" />
                </div>

                <div>
                    <x-core::label :value="__('Isi Pesan')" for="body" />
                    <x-core::textarea
                        id="body"
                        wire:model="body"
                        rows="6"
                        maxlength="4096"
                        placeholder="{{ __('Halo, terima kasih sudah menghubungi kami.') }}" />
                    <x-core::input-error for="body" class="mt-1" />
                </div>
            </div>
        </x-wara::card>

        <div class="flex flex-wrap items-center justify-end gap-3">
            <x-core::secondary-button link href="{{ route('wara.quick-reply.index') }}" label="{{ __('Batal') }}" />
            <x-core::button
                type="submit"
                label="{{ __('Simpan Balasan') }}"
                wire:loading.attr="disabled"
                wire:target="save">
                <x-slot name="icon"><x-lucide-save class="size-4" /></x-slot>
            </x-core::button>
        </div>
    </form>
</div>
