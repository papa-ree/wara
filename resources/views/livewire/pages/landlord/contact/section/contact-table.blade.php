<div>
    <livewire:core-shared-components::data-table
        model="Bale\Wara\Models\WaraContact"
        rowView="wara::livewire.pages.landlord.contact.section.contact-row"
        :columns="[
            [
                'key' => 'name',
                'label' => __('Nama'),
                'sortable' => true,
            ],
            [
                'key' => 'phone',
                'label' => __('Nomor'),
                'hidden' => 'sm',
            ],
            [
                'key' => 'device_id',
                'label' => __('Device'),
                'hidden' => 'lg',
            ],
            [
                'key' => 'updated_at',
                'label' => __('Terakhir disegarkan'),
                'hidden' => 'md',
                'sortable' => true,
            ],
        ]"
        {{--
            `phone` tidak ada di `searchable`: kolomnya terenkripsi, jadi
            `LIKE` tidak akan pernah cocok. `searchUsing` menangani angka
            sebagai pencarian nomor persis lewat `phone_hash`, dan sisanya
            sebagai `LIKE` nama.
        --}}
        :searchable="['name']"
        searchUsing="Bale\Wara\Models\WaraContact::searchForTable"
        :searchPlaceholder="__('Cari nama, atau ketik nomor lengkap')"
        :filterOptions="$filterOptions"
        sortField="name"
        sortDirection="asc"
        :perPage="25" />
</div>
