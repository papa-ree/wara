<?php

namespace Bale\Wara\Http\Controllers;

use Bale\Wara\Contracts\WaraGateway;
use Bale\Wara\Events\WaraIncomingMessage;
use Bale\Wara\Events\WaraMessageAck;
use Bale\Wara\Jobs\DeliverToConsumer;
use Bale\Wara\Models\WaraLog;
use Bale\Wara\Models\WaraRoute;
use Bale\Wara\Models\WaraSession;
use Bale\Wara\Models\WaraWebhookEndpoint;
use Bale\Wara\Support\DeviceRouter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Receiver webhook gateway (PRD §6).
 *
 * Endpoint ini terbuka untuk internet, jadi verifikasi HMAC adalah satu-satunya
 * penjaganya. Tanpa itu, siapa pun bisa menyamar sebagai gateway.
 */
class WebhookController
{
    /**
     * Event yang punya arti untuk Bale (PRD §6.2).
     */
    protected const EVENT_MESSAGE = 'message';

    protected const EVENT_MESSAGE_ACK = 'message.ack';

    public function __invoke(Request $request, WaraGateway $gateway): JsonResponse
    {
        $rawBody = $request->getContent();
        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if (! $gateway->verifyWebhook($rawBody, $signature)) {
            Log::warning('Webhook Wara ditolak: signature tidak cocok.', [
                'ip' => $request->ip(),
            ]);

            abort(403, 'Invalid signature');
        }

        $payload = $request->json()->all();
        $event = (string) ($payload['event'] ?? '');
        $rawDeviceId = $this->stringOrNull($payload['device_id'] ?? null);
        $deviceId = $this->resolveDeviceId($gateway, $rawDeviceId);
        $data = is_array($payload['payload'] ?? null) ? $payload['payload'] : [];

        $logged = match ($event) {
            self::EVENT_MESSAGE => $this->recordIncoming($deviceId, $data),
            self::EVENT_MESSAGE_ACK => $this->recordAck($deviceId, $data),
            // Event lain tetap dicatat supaya ada jejak, tapi logikanya diabaikan.
            default => $this->recordOther($event, $deviceId, $data),
        };

        // Fan-out ke consumer aktif (PRD §12.3).
        //
        // Dispatch dilakukan SESUDAH baris wara_logs tersimpan, dan dibungkus
        // try/catch supaya kegagalan antrean tidak mengubah 200 menjadi 500.
        // GOWA punya timeout webhook: 500 membuat GOWA mengulang, sementara
        // bukti inbound sudah tersimpan — hasilnya event diproses berulang
        // tanpa ada yang terkirim ke consumer.
        //
        // Job menerima RAW body, bukan array hasil decode, supaya isi yang
        // dikirim ke consumer identik byte-wise dengan yang GOWA kirim
        // (PRD §12.4). Lihat OutgoingPayload.
        $this->dispatchToConsumers($rawBody, $event, $deviceId, $data);

        // Event Laravel untuk consumer dalam proses yang sama (TOPIK §7).
        //
        // Dispatch di LUAR transaksi dan SESUDAH wara_logs tersimpan, dengan
        // try/catch:
        //   - gagal di dalam try/catch => bukti inbound tetap ada di wara_logs;
        //   - 500 => GOWA mengirim ulang event yang sama tanpa ada efek apa pun.
        $this->dispatchIncomingEvent($rawBody, $event, $deviceId, $data);
        $this->dispatchAckEvent($event, $deviceId, $data);

        return response()->json([
            'ok' => true,
            'event' => $event,
            'recorded' => $logged,
        ]);
    }

    /**
     * Pancarkan `WaraIncomingMessage` ke semua listener dalam proses.
     *
     * Kegagalan listener TIDAK boleh mengubah status HTTP. Baris `wara_logs`
     * sudah tersimpan dan itu buktinya, sedangkan 500 membuat GOWA mengulang
     * event yang sama — listener yang listener-nya exception akan dipanggil
     * berulang dengan hasil tetap sama.
     *
     * @param  array<string, mixed>  $data  isi `payload` dari event
     */
    protected function dispatchIncomingEvent(
        string $rawBody,
        string $event,
        ?string $deviceId,
        array $data,
    ): void {
        if ($event !== self::EVENT_MESSAGE || $deviceId === null) {
            return;
        }

        $clientIds = WaraRoute::query()
            ->where('device_id', $deviceId)
            ->where('inbound_webhook_enabled', true)
            ->pluck('client_id')
            ->unique()
            ->values()
            ->all();

        try {
            WaraIncomingMessage::dispatch(
                $deviceId,
                $event,
                $this->stringOrNull($data['id'] ?? $data['message_id'] ?? null),
                $this->stripJid($this->stringOrNull($data['from'] ?? null)),
                $this->stringOrNull($data['chat_id'] ?? null),
                $this->stringOrNull($data['body'] ?? null),
                $rawBody,
                $this->resolveReceivedAt($data),
                $this->mediaFromPayload($data),
                (bool) ($data['is_from_me'] ?? false),
                $this->stringOrNull($data['replied_to_id'] ?? null),
                $this->stringOrNull($data['quoted_body'] ?? null),
                $clientIds,
            );
        } catch (\Throwable $e) {
            Log::error('Wara: gagal dispatch WaraIncomingMessage.', [
                'event' => $event,
                'device_id' => $deviceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Pancarkan bukti terkirim/dibaca ke consumer dalam proses yang sama.
     *
     * Sama seperti event pesan: dikirim sesudah `wara_logs` tersimpan, dan
     * kegagalan listener tidak boleh mengubah 200 menjadi 500.
     *
     * @param  array<string, mixed>  $data  isi `payload` dari event
     */
    protected function dispatchAckEvent(string $event, ?string $deviceId, array $data): void
    {
        if ($event !== self::EVENT_MESSAGE_ACK || $deviceId === null) {
            return;
        }

        $ids = array_values(array_filter(
            (array) ($data['ids'] ?? []),
            fn ($id) => is_string($id) && $id !== '',
        ));

        if ($ids === []) {
            return;
        }

        $chatId = $this->stringOrNull($data['chat_id'] ?? null);

        try {
            WaraMessageAck::dispatch(
                $deviceId,
                $ids,
                $this->stringOrNull($data['receipt_type'] ?? null),
                $chatId,
                $this->stripJid($chatId),
            );
        } catch (\Throwable $e) {
            Log::error('Wara: gagal dispatch WaraMessageAck.', [
                'event' => $event,
                'device_id' => $deviceId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Ambil media dari payload webhook dan samakan bentuknya.
     *
     * GOWA memakai bentuk berbeda-beda tergantung `WHATSAPP_AUTO_DOWNLOAD_MEDIA`
     * dan ada/tidaknya caption: string path, `{path, caption}`, `{url, caption}`,
     * atau `{url, filename}`. Consumer tidak boleh melihat perbedaan itu.
     *
     * @param  array<string, mixed>  $data
     * @return array{type: string, filename: ?string, caption: ?string, path: ?string, url: ?string}|null
     */
    protected function mediaFromPayload(array $data): ?array
    {
        foreach (['image', 'video', 'audio', 'document', 'sticker'] as $type) {
            $raw = $data[$type] ?? null;

            if ($raw === null || $raw === '') {
                continue;
            }

            $meta = is_array($raw) ? $raw : [];
            $path = is_string($raw) ? $raw : $this->stringOrNull($meta['path'] ?? null);
            $filename = $this->stringOrNull($meta['filename'] ?? null)
                ?? ($path !== null ? basename(str_replace('\\', '/', $path)) : null);

            return [
                'type' => $type,
                'filename' => $filename,
                'caption' => $this->stringOrNull($meta['caption'] ?? null),
                'path' => $path,
                'url' => $this->stringOrNull($meta['url'] ?? null),
            ];
        }

        return null;
    }

    /**
     * Waktu penerimaan menurut gateway, kalau gateway mengirimkannya.
     *
     * Sengaja dikembalikan sebagai string: nilai ini milik gateway, bukan
     * milik server kita, jadi tidak boleh disetel ulang ke `now()`.
     */
    protected function resolveReceivedAt(array $data): ?string
    {
        $receivedAt = $this->stringOrNull($data['timestamp'] ?? null);

        if ($receivedAt !== null) {
            return $receivedAt;
        }

        return $this->stringOrNull($data['created_at'] ?? null);
    }

    /**
     * 🔴 Samakan identitas device untuk pesan MASUK.
     *
     * Untuk pesan keluar kita sendiri yang memilih device, jadi `device_id`
     * yang kita tulis sudah benar (nama device, mis. `wago prod`).
     *
     * Untuk pesan masuk, GOWA mengisi `device_id` dengan JID akun yang
     * MENERIMA pesan. Itu membuat kolom `wara_logs.device_id` berarti dua hal
     * berbeda tergantung arah, sehingga query "pesan masuk untuk device X"
     * selalu salah: `device_id` tidak pernah sama dengan
     * `wara_sessions.device_id`.
     *
     * Terbukti di data: 761 baris inbound memakai JID, sementara
     * `wara_sessions.device_id` berisi nama device. Keduanya sebenarnya
     * pasangan yang sama, tapi tidak ada yang mengetahuinya.
     *
     * `wara_sessions.jid` menyimpan nomor device itu, jadi JID bisa dipetakan
     * balik ke nama device. Kalau tidak ada device yang cocok, hasilnya `null` -
     * lebih baik kosong daripada menyimpan identitas palsukan yang tidak akan
     * pernah cocok dengan tabel mana pun.
     *
     * Bentuk JID adalah detail gateway, jadi mengenali JID TIDAK ditulis di
     * sini; kita bertanya ke gateway lewat kontrak.
     */
    protected function resolveDeviceId(WaraGateway $gateway, ?string $rawDeviceId): ?string
    {
        if ($rawDeviceId === null || $rawDeviceId === '') {
            return null;
        }

        if (! $gateway->isDeviceJid($rawDeviceId)) {
            // Sudah nama device (outbound, atau gateway yang mengirim nama).
            return $rawDeviceId;
        }

        // Satu JID bisa punya device lama (offline) dan pengganti yang aktif.
        $sessions = WaraSession::query()->where('jid', $rawDeviceId)->get();

        return $sessions->first(fn (WaraSession $session) => $session->isSendable())?->device_id
            ?? $sessions->first()?->device_id;
    }

    /**
     * Pesan masuk — inilah tempat balasan operator (kode OTP/captcha) tiba.
     */
    protected function recordIncoming(?string $deviceId, array $data): bool
    {
        WaraLog::query()->create([
            'direction' => 'in',
            'event' => self::EVENT_MESSAGE,
            'device_id' => $deviceId,
            'chat_id' => $this->stringOrNull($data['chat_id'] ?? null),
            'phone' => $this->stripJid($this->stringOrNull($data['from'] ?? null)),
            'message_id' => $this->stringOrNull($data['id'] ?? $data['message_id'] ?? null),
            'body' => $this->stringOrNull($data['body'] ?? null),
            'status' => 'received',
        ]);

        return true;
    }

    /**
     * Bukti pesan keluar sampai (`delivered` / `read`).
     *
     * PENTING (PRD §8.1): webhook ini adalah bukti terkirim, bukan jaminan.
     */
    protected function recordAck(?string $deviceId, array $data): bool
    {
        // GOWA mengirim daftar id (`ids[]`), bukan satu `message_id`; ack bisa
        // berlaku untuk beberapa pesan sekaligus.
        $ids = array_values(array_filter(
            (array) ($data['ids'] ?? []),
            fn ($id) => is_string($id) && $id !== '',
        ));

        if ($ids === []) {
            $ids = [$this->stringOrNull($data['message_id'] ?? $data['id'] ?? null)];
        }

        $status = $this->stringOrNull($data['receipt_type'] ?? null);
        $chatId = $this->stringOrNull($data['chat_id'] ?? null);

        foreach ($ids as $id) {
            WaraLog::query()->create([
                'direction' => 'in',
                'event' => self::EVENT_MESSAGE_ACK,
                'device_id' => $deviceId,
                'chat_id' => $chatId,
                'message_id' => $id,
                'status' => $status,
            ]);
        }

        return true;
    }

    protected function recordOther(string $event, ?string $deviceId, array $data): bool
    {
        WaraLog::query()->create([
            'direction' => 'in',
            'event' => $event !== '' ? $event : 'unknown',
            'device_id' => $deviceId,
            'status' => 'ignored',
        ]);

        return true;
    }

    /**
     * Kirim event ke setiap consumer yang aktif dan tertarik (PRD §12.3).
     *
     * Kegagalan enqueue tidak boleh mengubah status HTTP: baris `wara_logs`
     * sudah tersimpan dan itu buktinya, sedangkan 500 akan memicu GOWA
     * mengirim ulang event yang sama.
     *
     * @param  array<string, mixed>  $data  isi `payload` dari event
     */
    protected function dispatchToConsumers(
        string $rawBody,
        string $event,
        ?string $deviceId,
        array $data,
    ): void {
        if ($deviceId === null || $deviceId === '') {
            return;
        }

        $messageId = $this->stringOrNull(
            $data['id'] ?? $data['message_id'] ?? null
        );

        // Satu pesan punya beberapa ack, dan sebagian event tidak membawa id. Tanpa
        // pembeda, semuanya mendapat delivery_id yang sama dan dianggap duplikat.
        if ($event === self::EVENT_MESSAGE_ACK || $messageId === null) {
            $messageId = hash('sha256', $rawBody);
        }

        // 🔴 INI DIGANTI dari `config('wara.consumers')`.
        //
        // Dulu fan-out mencoba semua consumer yang ada di config dan rely
        // enabled global. Sekarang endpoint benar-benar milik CLIENT, dan
        // kelompok yang menerima event ditentukan oleh ROUTE: device ini +
        // purpose ini, dengan `inbound_webhook_enabled = true`.
        //
        // Konsekuensi yang dimaksud: dua client boleh memakai device yang sama
        // untuk `notifikasi`, dan keduanya menerima event itu - masing-masing
        // dengan keputusan on/off-nya sendiri.
        foreach ($this->endpointsForDevice($deviceId) as $endpoint) {
            if (! WaraWebhookEndpoint::subscribesTo($endpoint->events, $event !== '' ? $event : null)) {
                continue;
            }

            try {
                // 🔴 Dispatch DIPAKSA di dalam blok try.
                //
                // `Dispatchable::dispatch()` mengembalikan `PendingDispatch`,
                // dan pekerjaan sebenarnya baru jalan saat objek itu
                // dihancurkan. Kalau dibiarkan sebagai nilai balik yang tidak
                // dipakai, exception dari `JobQueueing` bisa muncul di
                // destructor - DI LUAR try - dan membalas 500 ke GOWA.
                //
                // GOWA punya timeout webhook dan mengulang pada 500, jadi
                // kegagalan enqueue yang lolos ke sini berarti event yang sama
                // terkirim berulang tanpa henti.
                $pending = DeliverToConsumer::dispatch(
                    (string) $endpoint->getKey(),
                    $rawBody,
                    $event !== '' ? $event : null,
                    $deviceId,
                    $messageId,
                );

                unset($pending);
            } catch (\Throwable $e) {
                Log::error('Fan-out Wara: gagal mengantrekan event ke endpoint.', [
                    'endpoint_id' => $endpoint->getKey(),
                    'client_id' => $endpoint->client_id,
                    'event' => $event,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Endpoint yang berhak menerima event inbound untuk sebuah device.
     *
     * Device + purpose -> route -> client -> endpoints yang aktif. Route
     * menentukan siapa yang berhak, endpoint menentukan ke mana dikirim.
     *
     * @return Collection<int, WaraWebhookEndpoint>
     */
    protected function endpointsForDevice(string $deviceId): Collection
    {
        $purposes = app(DeviceRouter::class)->purposesForDevice($deviceId);

        if ($purposes === []) {
            return collect();
        }

        $routeClientIds = WaraRoute::query()
            ->where('device_id', $deviceId)
            ->where('inbound_webhook_enabled', true)
            ->pluck('client_id')
            ->unique()
            ->all();

        if ($routeClientIds === []) {
            return collect();
        }

        return WaraWebhookEndpoint::query()
            ->whereIn('client_id', $routeClientIds)
            ->where('enabled', true)
            ->get();
    }

    /**
     * Buang sufiks JID supaya kolom `phone` konsisten format internasional.
     */
    protected function stripJid(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $atPosition = strpos($value, '@');
        $user = $atPosition === false ? $value : substr($value, 0, $atPosition);

        // JID multi-device membawa sufiks `:12`; bukan bagian nomor.
        $colon = strpos($user, ':');

        return $colon === false ? $user : substr($user, 0, $colon);
    }

    protected function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
