<?php

namespace Bale\Wara\Jobs;

use Bale\Wara\Models\WaraRoute;
use Bale\Wara\WaraManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Segarkan address book device ke `wara_contacts`.
 *
 * Tanpa `deviceId`, hanya device yang dipakai route `samvada` dan sedang login
 * yang disinkronkan. Kegagalan satu device dicatat dan dilewati supaya device
 * lain tetap jalan.
 */
class SyncContactsJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public ?string $deviceId = null) {}

    public function handle(WaraManager $wara): void
    {
        foreach ($this->devices() as $deviceId) {
            try {
                $wara->syncContacts($deviceId);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * @return array<int, string>
     */
    protected function devices(): array
    {
        if ($this->deviceId !== null) {
            return [$this->deviceId];
        }

        return WaraRoute::query()
            ->where('purpose', 'samvada')
            ->whereHas('session', fn ($query) => $query->where('is_logged_in', true))
            ->distinct()
            ->pluck('device_id')
            ->all();
    }
}
