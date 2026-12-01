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

    <livewire:wara.pages.landlord.contact.section.contact-table />
</div>
