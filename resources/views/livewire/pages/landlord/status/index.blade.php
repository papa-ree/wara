<div>
    <x-core::breadcrumb
        :items="[['label' => __('Device WhatsApp'), 'route' => 'wara.device.index']]"
        :active="__('Status')" />

    <div class="mt-6 space-y-6">
        <x-wara::hero
            :title="__('Status Wara')"
            :subtitle="__('Ringkasan kesiapan implementasi, fase yang sudah selesai, dan item yang masih terbuka.')"
            icon="list-checks"
            :badge="__('Status')" />

        {{--
            Rincian fase dan item tetap dirender oleh komponen checklist.
            Hero di atas memberi konteks halaman; judul kartu checklist
            sengaja dibiarkan agar sumber status tetap satu.
        --}}
        <x-core::checklist :data="$status" />
    </div>
</div>
