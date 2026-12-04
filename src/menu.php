<?php

return [
    'type' => 'landlord',

    'groups' => [
        [
            'key' => 'wara',
            'label' => 'Wara',
            'icon' => 'message-circle',
            'items' => [
                [
                    // 🔴 Client placed BEFORE Device, deliberately.
                    //
                    // urutan ini bukan soal tampilan. `wara_sessions` tidak
                    // punya `purpose` lagi, jadi "device ini untuk siapa" hanya
                    // bisa dijawab lewat peta `(client, purpose)`. Admin yang
                    // membuka Device duluan akan mencari kolom purpose yang
                    // memang tidak ada di sana.
                    'label' => 'Client',
                    'url' => 'wara/client',
                    'icon' => 'users',
                    'permission' => 'wara.client.read',
                    'table' => 'wara_clients',
                ],
                [
                    'label' => 'Device',
                    'url' => 'wara/device',
                    'icon' => 'smartphone',
                    'permission' => 'wara.device.read',
                    'table' => 'wara_sessions',
                ],
                [
                    // Address book ikut device, jadi diletakkan tepat setelah
                    // Device. Halamannya read-only dan hanya bisa disegarkan
                    // lewat sinkronisasi kontak dari gateway.
                    'label' => 'Kontak',
                    'url' => 'wara/contact',
                    'icon' => 'book-user',
                    'permission' => 'wara.device.read',
                    'table' => 'wara_contacts',
                ],
                [
                    // Balasan cepat dipakai operator di inbox, bukan oleh guest,
                    // jadi letaknya dekat Kontak dan bukan di antrean template.
                    'label' => 'Balasan Cepat',
                    'url' => 'wara/quick-reply',
                    'icon' => 'message-square-text',
                    'permission' => 'wara.quick_reply.read',
                    'table' => 'wara_quick_replies',
                ],
                [
                    // Antrean review template guest. Diletakkan setelah Device
                    // karena keputusan template bergantung pada device mana
                    // yang akan mengirimnya.
                    'label' => 'Template',
                    'url' => 'wara/template',
                    'icon' => 'file-text',
                    'permission' => 'wara.template.read',
                    'table' => 'wara_templates',
                ],
                [
                    'label' => 'Log Pesan',
                    'url' => 'wara/log',
                    'icon' => 'message-square',
                    'permission' => 'wara.log.read',
                    'table' => 'wara_logs',
                ],
                [
                    // 🔴 `table: 'wara_logs'` dipakai supaya item ini hilang
                    // otomatis di instalasi yang belum menjalankan migration
                    // analytics — persis seperti Log Pesan. Tanpa itu, menu
                    // menampilkan tautan ke halaman yang 500.
                    //
                    // Diletakkan SETELAH Log Pesan: Analitik menjawab
                    // "apakah gateway sehat", dan itu pertanyaan lanjutan.
                    // Menaruhnya lebih dulu membuat orang mengira ini
                    // dashboard utama saat sebenarnya baris pertamanya nol.
                    'label' => 'Analitik',
                    'url' => 'wara/analitik',
                    'icon' => 'chart-line',
                    'permission' => 'wara.log.read',
                    'table' => 'wara_logs',
                ],
                [
                    'label' => 'Dokumentasi API',
                    'url' => 'wara/docs',
                    'icon' => 'book-open',
                    'permission' => 'wara.client.read',
                ],
                [
                    'label' => 'Status',
                    'url' => 'wara/status',
                    'icon' => 'list-checks',
                    'permission' => 'wara.status.read',
                ],
            ],
        ],
    ],
];
