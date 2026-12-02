<?php

namespace Bale\Wara\Commands;

use Bale\Wara\Jobs\SyncContactsJob;
use Illuminate\Console\Command;

/**
 * Antrekan sinkronisasi address book device ke `wara_contacts`.
 *
 * Tanpa `--device`, hanya device route `samvada` yang sedang login yang
 * diproses (sama dengan jadwal harian).
 */
class SyncContactsCommand extends Command
{
    protected $signature = 'wara:sync-contacts
                            {--device= : Batasi ke satu device_id}';

    protected $description = 'Antrekan sinkronisasi kontak WhatsApp dari gateway ke wara_contacts';

    public function handle(): int
    {
        $deviceId = $this->option('device') ?: null;

        SyncContactsJob::dispatch($deviceId);

        $this->info($deviceId === null
            ? 'Sinkronisasi kontak untuk semua device samvada yang login sudah diantrekan.'
            : "Sinkronisasi kontak device {$deviceId} sudah diantrekan.");

        return self::SUCCESS;
    }
}
