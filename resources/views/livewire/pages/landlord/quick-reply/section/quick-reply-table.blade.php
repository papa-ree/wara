<div>
    <livewire:core-shared-components::data-table
        model="Bale\Wara\Models\WaraQuickReply"
        rowView="wara::livewire.pages.landlord.quick-reply.section.quick-reply-row"
        cardView="wara::livewire.pages.landlord.quick-reply.section.quick-reply-card"
        :columns="[
            ['key' => 'shortcut', 'label' => __('Shortcut'), 'sortable' => true],
            ['key' => 'body', 'label' => __('Pratinjau'), 'sortable' => false],
            ['key' => 'updated_at', 'label' => __('Diperbarui'), 'hidden' => 'md', 'sortable' => true],
        ]"
        :searchable="['shortcut', 'body']"
        :searchPlaceholder="__('Cari shortcut atau isi pesan')"
        :sort-field="'shortcut'"
        :sort-direction="'asc'"
        :per-page="25" />
</div>
