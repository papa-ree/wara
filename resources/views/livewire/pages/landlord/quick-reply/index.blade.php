<div class="space-y-6">
    <x-core::breadcrumb
        :items="[]"
        :active="__('Balasan Cepat')" />

    <x-wara::hero
        :title="__('Balasan Cepat')"
        :subtitle="__('Kalimat yang sering dipakai operator, dipanggil dengan /shortcut di kolom balasan inbox.')"
        icon="message-square-text"
        :badge="__('Global')">
        <x-slot name="meta">
            <span class="inline-flex items-center gap-1.5">
                <x-lucide-users class="size-3.5" />
                {{ __('Berlaku untuk semua operator') }}
            </span>
            <span class="inline-flex items-center gap-1.5">
                <x-lucide-slash class="size-3.5" />
                {{ __('Ketik / lalu shortcut') }}
            </span>
        </x-slot>

        <x-slot name="actions">
            @can('wara.quick_reply.manage')
                <a href="{{ route('wara.quick-reply.create') }}"
                   class="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-teal-800 shadow-sm transition hover:bg-teal-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70">
                    <x-lucide-plus class="size-4" />
                    {{ __('Balasan Baru') }}
                </a>
            @endcan
        </x-slot>
    </x-wara::hero>

    <livewire:wara.pages.landlord.quick-reply.section.quick-reply-table />
</div>
