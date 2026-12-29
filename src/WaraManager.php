<?php

namespace Bale\Wara;

use Bale\Wara\Contracts\WaraGateway;
use Bale\Wara\Data\ChatMessage;
use Bale\Wara\Data\ChatSummary;
use Bale\Wara\Data\ContactSummary;
use Bale\Wara\Data\DeviceList;
use Bale\Wara\Data\DeviceState;
use Bale\Wara\Data\DeviceStatus;
use Bale\Wara\Data\DownloadedMedia;
use Bale\Wara\Data\SendResult;
use Bale\Wara\Events\WaraDeviceDisconnected;
use Bale\Wara\Events\WaraMessageSent;
use Bale\Wara\Exceptions\BackoffException;
use Bale\Wara\Exceptions\DeviceNotFoundException;
use Bale\Wara\Exceptions\DeviceNotReadyException;
use Bale\Wara\Exceptions\GatewayException;
use Bale\Wara\Exceptions\TemplateWorkflowException;
use Bale\Wara\Exceptions\TooManyAttemptsException;
use Bale\Wara\Exceptions\WaraException;
use Bale\Wara\Models\WaraClient;
use Bale\Wara\Models\WaraContact;
use Bale\Wara\Models\WaraLog;
use Bale\Wara\Models\WaraSession;
use Bale\Wara\Models\WaraTemplate;
use Bale\Wara\Services\TemplateRenderer;
use Bale\Wara\Support\DeviceRouter;
use Bale\Wara\Support\PhoneNumber;
use Bale\Wara\Support\SendPacer;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Otak package: resolusi device pengirim dan pengiriman pesan.
 *
 * Kelas ini TIDAK boleh tahu detail gateway. Semua hal gateway-spesifik berhenti
 * di `WaraGateway` (PRD §11.2).
 */
class WaraManager
{
    public function __construct(
        protected WaraGateway $gateway,
        protected PhoneNumber $phone,
        protected SendPacer $pacer,
        protected DeviceRouter $router,
        protected TemplateRenderer $templates,
    ) {}

    /**
     * Kirim pesan teks biasa.
     *
     * @param  string|null  $purpose  Tujuan layanan, mis. `otp`. NULL atau
     *                                kosong memakai jaring pengaman
     *                                `default_device_id`.
     * @param  string|null  $deviceId  Escape-hatch: paksa device tertentu
     *                                 (Session ID). Hanya untuk tes/override.
     * @param  string|null  $sessionKey  Sesi login untuk batas percobaan
     *                                   (PRD §8.2). NULL melewati batas tersebut.
     * @param  string|null  $notification  Kelas notifikasi pemicu bila dipanggil
     *                                     lewat `WaraChannel`. NULL untuk
     *                                     pemanggilan internal — dipakai untuk
     *                                     menandai asal pada `WaraMessageSent`
     *                                     (PRD §13.4).
     */
    public function sendMessage(
        string $phone,
        string $message,
        ?string $purpose = null,
        ?string $deviceId = null,
        ?string $sessionKey = null,
        ?string $notification = null,
        ?WaraClient $client = null,
        ?string $replyToMessageId = null,
    ): SendResult {
        $normalized = $this->phone->toInternational($phone);

        if ($normalized === '') {
            throw WaraException::misconfigured('nomor tujuan', 'nomor telepon valid', $phone);
        }

        $session = $this->resolveDevice($purpose, $deviceId, $client);

        $this->guardDeviceBackoff($session);
        $this->guardSessionAttempts($normalized, $sessionKey, $session);

        // Cooldown MENAHAN sampai batas aman, lalu melempar
        // `CooldownException` (PRD §8.2). Menunggu penuh 61 detik tidak
        // mungkin: `max_execution_time` request HTTP adalah 60 detik, jadi
        // pemanggillah yang harus menunggu lewat 429 + `Retry-After`.
        $this->pacer->waitForPhoneCooldown($normalized);

        $attempt = $sessionKey !== null ? $this->pacer->recordAttempt($sessionKey) : null;

        $startedAt = microtime(true);

        // Branding per client (header/footer statis, diatur di form Client)
        // diterapkan SEBELUM pesan masuk gateway, supaya gateway, `wara_logs`,
        // dan konsumen lain melihat pesan yang sama persis.
        $finalMessage = $this->applyClientBranding($client, $message);

        try {
            $result = $this->gateway->sendText($session->device_id, $normalized, $finalMessage, $replyToMessageId);
        } catch (GatewayException $e) {
            // Percobaan yang gagal tetap dicatat: pola restriksi harus terlihat
            // SEBELUM kejadian (PRD §10.2), bukan setelah.
            $this->markDeviceBackoff($session);

            $this->recordOutgoing($session, $normalized, $finalMessage, $sessionKey, $attempt, SendResult::rejected(
                'GATEWAY_ERROR',
                $e->getMessage()
            ), $client, null);

            throw $e;
        }

        $this->pacer->recordSend($normalized, $attempt);
        $this->pacer->clearDeviceBackoff($session->device_id);

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        $this->recordOutgoing($session, $normalized, $finalMessage, $sessionKey, $attempt, $result, $client, $latencyMs);

        // Event korelasi (PRD §13.4). Dipancarkan di sini, bukan di channel,
        // supaya pengiriman internal (mis. `sendOtp()` dari `bale/srikandi`)
        // ikut teramati.
        //
        // Isi pesan SENGAJA tidak disertakan: `bale/wara` tidak tahu APA yang
        // dikirim ke SIAPA.
        WaraMessageSent::dispatch(
            destination: $normalized,
            deviceId: $session->device_id,
            messageId: $result->messageId,
            latencyMs: $latencyMs,
            notification: $notification,
        );

        return $result;
    }

    /**
     * Kirim OTP. Wrapper `sendMessage` dengan template standar.
     *
     * @param  string|null  $sessionKey  Sesi login untuk batas percobaan
     *                                   (PRD §8.2). Disarankan selalu diisi untuk
     *                                   OTP agar batasnya benar-benar berlaku.
     */
    public function sendOtp(
        string $phone,
        string $otpCode,
        ?string $purpose = null,
        ?string $deviceId = null,
        ?string $sessionKey = null,
        ?WaraClient $client = null,
    ): SendResult {
        return $this->sendMessage(
            $phone,
            $this->buildOtpMessage($otpCode),
            $purpose,
            $deviceId,
            $sessionKey,
            null,
            $client
        );
    }

    /**
     * Kirim pesan dari template APPROVED (PRD §16.6).
     *
     * Hanya template `APPROVED` yang boleh lewat. Pemeriksaan ada di sini,
     * bukan hanya di UI, supaya pemanggil API tidak bisa memakai draft.
     *
     * @param  array<string|int, string>  $parameters
     * @param  string|null  $headerMediaUrl  wajib bila header template media
     *
     * @throws TemplateWorkflowException
     * @throws WaraException
     */
    public function sendTemplate(
        string $phone,
        WaraTemplate $template,
        array $parameters = [],
        ?string $headerMediaUrl = null,
        ?string $purpose = null,
        ?string $deviceId = null,
        ?string $sessionKey = null,
        ?WaraClient $client = null,
    ): SendResult {
        if (! $template->isApproved()) {
            throw TemplateWorkflowException::notApproved($template->status->value);
        }

        $rendered = $this->templates->render($template, $parameters, $headerMediaUrl);

        $normalized = $this->phone->toInternational($phone);

        if ($normalized === '') {
            throw WaraException::misconfigured('nomor tujuan', 'nomor telepon valid', $phone);
        }

        $session = $this->resolveDevice($purpose, $deviceId, $client);

        $this->guardDeviceBackoff($session);
        $this->guardSessionAttempts($normalized, $sessionKey, $session);
        $this->pacer->waitForPhoneCooldown($normalized);

        $attempt = $sessionKey !== null ? $this->pacer->recordAttempt($sessionKey) : null;

        $startedAt = microtime(true);

        $finalText = $this->applyClientBranding($client, $rendered['text']);

        try {
            $result = match ($rendered['media']['type'] ?? null) {
                'IMAGE' => $this->gateway->sendImage($session->device_id, $normalized, $rendered['media']['url'], $finalText),
                'VIDEO' => $this->gateway->sendVideo($session->device_id, $normalized, $rendered['media']['url'], $finalText),
                'DOCUMENT' => $this->gateway->sendDocument($session->device_id, $normalized, $rendered['media']['url'], $finalText),
                default => $this->gateway->sendText($session->device_id, $normalized, $finalText),
            };
        } catch (GatewayException $e) {
            $this->markDeviceBackoff($session);

            $this->recordOutgoing($session, $normalized, $finalText, $sessionKey, $attempt, SendResult::rejected(
                'GATEWAY_ERROR',
                $e->getMessage()
            ), $client, null);

            throw $e;
        }

        $this->pacer->recordSend($normalized, $attempt);
        $this->pacer->clearDeviceBackoff($session->device_id);

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        $this->recordOutgoing($session, $normalized, $finalText, $sessionKey, $attempt, $result, $client, $latencyMs);

        WaraMessageSent::dispatch(
            destination: $normalized,
            deviceId: $session->device_id,
            messageId: $result->messageId,
            latencyMs: $latencyMs,
            notification: null,
        );

        return $result;
    }

    /**
     * Kirim media dari URL. GOWA mengunduh URL itu sendiri, jadi pemanggil
     * wajib memberi URL yang bisa dijangkau gateway (mis. URL bertanda tangan).
     *
     * Jenis yang didukung v1: `image`, `document`, `audio`.
     */
    public function sendMedia(
        string $type,
        string $phone,
        string $mediaUrl,
        ?string $caption = null,
        ?string $deviceId = null,
        ?string $sessionKey = null,
        ?WaraClient $client = null,
        ?string $notification = null,
        ?string $replyToMessageId = null,
        ?string $purpose = null,
    ): SendResult {
        $normalized = $this->phone->toInternational($phone);

        if ($normalized === '') {
            throw WaraException::misconfigured('nomor tujuan', 'nomor telepon valid', $phone);
        }

        $session = $this->resolveDevice(purpose: $purpose, deviceId: $deviceId, client: $client);

        $this->guardDeviceBackoff($session);
        $this->guardSessionAttempts($normalized, $sessionKey, $session);
        $this->pacer->waitForPhoneCooldown($normalized);

        $attempt = $sessionKey !== null ? $this->pacer->recordAttempt($sessionKey) : null;

        $startedAt = microtime(true);

        $caption = trim($this->applyClientBranding($client, (string) $caption));

        try {
            $result = match ($type) {
                'image' => $this->gateway->sendImage($session->device_id, $normalized, $mediaUrl, $caption, $replyToMessageId),
                'document' => $this->gateway->sendDocument($session->device_id, $normalized, $mediaUrl, $caption, $replyToMessageId),
                'audio' => $this->gateway->sendAudio($session->device_id, $normalized, $mediaUrl, $caption, $replyToMessageId),
                default => throw WaraException::misconfigured('jenis media', 'image, document, atau audio', $type),
            };
        } catch (GatewayException $e) {
            $this->markDeviceBackoff($session);

            $this->recordOutgoing($session, $normalized, $caption, $sessionKey, $attempt, SendResult::rejected(
                'GATEWAY_ERROR',
                $e->getMessage()
            ), $client, null);

            throw $e;
        }

        $this->pacer->recordSend($normalized, $attempt);
        $this->pacer->clearDeviceBackoff($session->device_id);

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);

        $this->recordOutgoing($session, $normalized, $caption, $sessionKey, $attempt, $result, $client, $latencyMs);

        WaraMessageSent::dispatch(
            destination: $normalized,
            deviceId: $session->device_id,
            messageId: $result->messageId,
            latencyMs: $latencyMs,
            notification: $notification,
        );

        return $result;
    }

    /**
     * Unduh media pesan masuk lewat gateway.
     *
     * Tidak memakai `resolveDevice()`: mengunduh tidak butuh device yang siap
     * mengirim, dan `deviceId` sudah datang dari webhook pesan itu sendiri.
     */
    public function downloadMedia(string $deviceId, string $messageId, string $phone): ?DownloadedMedia
    {
        return $this->gateway->downloadMedia($deviceId, $messageId, $phone);
    }

    /**
     * Kirim tanda dibaca untuk pesan masuk lewat gateway.
     *
     * Tidak memakai `resolveDevice()`: `deviceId` sudah milik pesan itu.
     */
    public function markRead(string $deviceId, string $messageId, string $phone): void
    {
        $this->gateway->markRead($deviceId, $messageId, $phone);
    }

    /** "Hapus untuk semua": tarik pesan dari semua peserta. */
    public function revokeMessage(string $deviceId, string $messageId, string $phone): void
    {
        $this->gateway->revokeMessage($deviceId, $messageId, $phone);
    }

    /** "Hapus untuk saya": hapus pesan dari akun ini saja. */
    public function deleteMessage(string $deviceId, string $messageId, string $phone): void
    {
        $this->gateway->deleteMessage($deviceId, $messageId, $phone);
    }

    /**
     * Riwayat chat yang tersimpan di gateway, satu halaman.
     *
     * @return Collection<int, ChatSummary>
     */
    public function chats(string $deviceId, int $limit = 100, int $offset = 0): Collection
    {
        return $this->gateway->chats($deviceId, $limit, $offset);
    }

    /**
     * Segarkan kontak address book device dari gateway ke `wara_contacts`.
     *
     * Upsert saja: kontak yang tidak muncul di respons tidak dihapus, karena
     * respons kosong sesaat tidak boleh menghapus seluruh address book.
     */
    public function syncContacts(string $deviceId): void
    {
        $now = now();

        $rows = $this->gateway->contacts($deviceId)
            ->filter(fn (ContactSummary $contact) => $contact->phone !== null && $contact->name !== null)
            ->map(function (ContactSummary $contact) use ($deviceId, $now): array {
                $phone = $this->phone->toInternational((string) $contact->phone);

                return [
                    'id' => (string) Str::orderedUuid(),
                    'device_id' => $deviceId,
                    'phone' => Crypt::encryptString($phone),
                    'phone_hash' => WaraContact::index($phone),
                    'name' => $contact->name,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            })
            ->filter(fn (array $row) => $row['phone_hash'] !== null)
            // JID multi-device membawa nomor yang sama dengan sufiks `:12`.
            ->unique('phone_hash')
            ->values()
            ->all();

        if ($rows === []) {
            return;
        }

        WaraContact::query()->upsert($rows, ['device_id', 'phone_hash'], ['name', 'updated_at']);
    }

    /**
     * Kontak simpanan untuk satu device, urut nama.
     *
     * @return Collection<int, WaraContact>
     */
    public function contacts(string $deviceId): Collection
    {
        return WaraContact::query()
            ->where('device_id', $deviceId)
            ->orderBy('name')
            ->get();
    }

    /**
     * Pesan satu percakapan dari chat storage gateway, terbaru lebih dulu.
     *
     * @return Collection<int, ChatMessage>
     */
    public function chatMessages(
        string $deviceId,
        string $phone,
        ?DateTimeInterface $since = null,
        int $limit = 100,
        int $offset = 0,
    ): Collection {
        return $this->gateway->chatMessages($deviceId, $phone, $since, $limit, $offset);
    }

    /**
     * Apakah nomor ini punya akun WhatsApp, menurut device pengirim.
     *
     * Memakai `resolveDevice()` yang sama dengan pengiriman: device yang tidak
     * siap gagal keras, bukan diam-diam berpindah ke device lain.
     */
    public function isOnWhatsApp(
        string $phone,
        ?string $purpose = null,
        ?string $deviceId = null,
        ?WaraClient $client = null,
    ): bool {
        $normalized = $this->normalizeDestination($phone);

        $session = $this->resolveDevice($purpose, $deviceId, $client);

        return $this->gateway->isOnWhatsApp($session->device_id, $normalized);
    }

    protected function normalizeDestination(string $phone): string
    {
        $normalized = $this->phone->toInternational($phone);

        if ($normalized === '') {
            throw WaraException::misconfigured('nomor tujuan', 'nomor telepon valid', $phone);
        }

        return $normalized;
    }

    /**
     * Backoff device: jangan mencoba ulang berkali-kali dalam waktu singkat
     * (PRD §8.2). Itu menghasilkan daftar device yang `disconnected`/`connecting`
     * terus, dan memboros request.
     */
    protected function guardDeviceBackoff(WaraSession $session): void
    {
        $remaining = $this->pacer->deviceBackoffRemaining($session->device_id);

        if ($remaining <= 0) {
            return;
        }

        throw BackoffException::forDevice($session->device_id, $remaining);
    }

    protected function markDeviceBackoff(WaraSession $session): void
    {
        $this->pacer->markDeviceBackoff($session->device_id);
    }

    /**
     * Batas percobaan per sesi login (PRD §8.2).
     *
     * 🔴 PEMANGGIL TANPA `session_key` TIDAK PERNAH DI-BATAS — INI KEPUTUSAN
     * SADAR, BUKAN KELALAIN (disepakati 4 Okt 2026).
     *
     * Baris `return` di bawah berarti Aturan §8.2 sama sekali tidak berlaku:
     * tidak ada penghitung yang bertambah, jadi `attempt` juga null dan tidak
     * ada baris log yang bisa dibaca untuk melihat polanya. Jalur ini tetap
     * punya cooldown per nomor dan backoff per device, jadi tidak tanpa
     * pengaman — hanya tanpa pengaman spesifik sesi.
     *
     * Konsekuensi yang harus disadari: client API yang dibuat dengan scope
     * kirim baru bisa mengaktifkan jalur tanpa batas percobaan. Itu sebabnya
     * setiap pemanggil eksternal WAJIB mengirim `session_key`. Yang dibolehkan
     * tanpa `session_key` hanya jalur internal yang memang tidak punya konsep
     * sesi, yaitu `WaraChannel`.
     *
     * Kalau nanti ini berubah jadi "wajib", jangan lupa mengecualikan
     * `WaraChannel` secara eksplisit — kalau tidak, semua notifikasi internal
     * ikut rusak.
     */
    protected function guardSessionAttempts(string $phone, ?string $sessionKey, WaraSession $session): void
    {
        if ($sessionKey === null) {
            return;
        }

        $remaining = $this->pacer->sessionAttemptsRemaining($sessionKey);

        if ($remaining <= 0) {
            throw TooManyAttemptsException::forSession(
                $sessionKey,
                $this->pacer,
                $this->pacer->attemptsInSession($sessionKey)
            );
        }
    }

    /**
     * Resolusi device pengirim.
     *
     * 🔴 URUTAN INI BERUBAH, dan itu disengaja.
     *
     * Schema lama menjawab "device mana untuk purpose ini?" secara global,
     * lalu jatuh ke `default_device_id`. Itu tidak bisa jadi router: begitu
     * ada dua client, keduanya akan berebut device yang sama, dan tidak ada
     * cara tahu client mana yang sebenarnya berhak.
     *
     * Sekarang urutannya:
     *   1. `$deviceId` eksplisit
     *   2. `$client` + `$purpose` lewat `wara_routes`
     *   3. jaring pengaman `default_device_id`
     *
     * Baris 2 TIDAK diam-diam jatuh ke baris 3 kalau client tidak punya
     * route-nya: itu justru kesalahan konfigurasi yang harus terlihat.
     * Jaring pengaman hanya dipakai kalau `$client` memang tidak diberikan
     * (jalur internal, mis. `WaraChannel`).
     *
     * Setiap hasil wajib lolos gerbang §6.5.2 tanpa fallback ke device lain.
     *
     * @param  WaraClient|null  $client  Client yang memanggil, atau null untuk
     *                                   jalur internal yang tidak punya client.
     */
    public function resolveDevice(
        ?string $purpose = null,
        ?string $deviceId = null,
        ?WaraClient $client = null,
    ): WaraSession {
        $context = $this->describeContext($purpose, $deviceId, $client);

        if (filled($deviceId)) {
            $session = WaraSession::query()->where('device_id', $deviceId)->first();

            if ($session === null) {
                throw DeviceNotFoundException::forSessionId($deviceId);
            }
        } elseif ($client !== null && filled($purpose)) {
            // 🔴 Gagal keras kalau route-nya tidak ada. Mengganti dengan
            // `default_device_id` di sini berarti pesan terkirim dari nomor yang
            // tidak Asked - dan penerima tidak akan pernah tahu.
            $session = $this->router->resolveSession($client, $purpose);
        } else {
            $session = $this->resolveDefaultDevice($context);
        }

        $this->assertSendable($session, $context);

        return $session;
    }

    /**
     * Jaring pengaman: `config('wara.default_device_id')` yang berformat JID.
     */
    protected function resolveDefaultDevice(string $context): WaraSession
    {
        $jid = (string) config('wara.default_device_id');

        if ($jid === '') {
            throw WaraException::misconfigured(
                'WARA_DEFAULT_DEVICE_ID',
                'JID device pengirim default (lihat config/wara.php untuk formatnya)'
            );
        }

        $session = WaraSession::query()->where('jid', $jid)->first();

        if ($session === null) {
            throw DeviceNotReadyException::notFound(
                $context,
                null,
                $jid
            );
        }

        return $session;
    }

    /**
     * Gerbang §6.5.2 — gagal keras, tanpa fallback ke device lain.
     *
     * Melewati device yang dipilih demi "yang jelas jalan" justru menyembunyikan
     * masalah yang harus diperbaiki admin: nomor pengirim adalah bagian dari
     * yang dilihat operator di WhatsApp.
     */
    protected function assertSendable(WaraSession $session, string $context): void
    {
        if (! $session->isSendable()) {
            throw DeviceNotReadyException::forDevice(
                $context,
                $session->display_name,
                $session->jid,
                $session->readinessConditions()
            );
        }
    }

    /**
     * Status device (§8.3) — dipanggil scheduler, bukan hanya saat sync.
     *
     * Transisi `logged_in -> tidak siap` memancarkan `WaraDeviceDisconnected`
     * (alert Slack di listener). Keadaan lama ditangkap SEBELUM baris ditulis:
     * begitu `is_logged_in` false tersimpan, poll berikutnya membaca keadaan
     * lama yang sudah tidak *usable* dan tidak memancarkan event lagi —
     * penangkal duplikat ini berlaku lintas jalur (poll, sync, orphan).
     */
    public function pollDeviceStatus(WaraSession $session): DeviceStatus
    {
        $previous = $session->currentState();

        $status = $this->gateway->deviceStatus($session->device_id);

        // Status endpoint tidak selalu menyertakan `jid`, jadi kelayakan di sini
        // hanya dibaca dari state gateway. JID yang sudah tersimpan tidak
        // ditimpa oleh nilai kosong dari endpoint status.
        $session->forceFill([
            'is_present' => true,
            'is_connected' => $status->state !== DeviceState::Disconnected,
            'is_logged_in' => $status->state->isUsable(),
            'last_seen_at' => now(),
        ])->save();

        $this->notifyWhenDeviceBecomesUnusable($session, $previous, $status->state);

        return $status;
    }

    /**
     * Pancarkan `WaraDeviceDisconnected` hanya pada transisi nyata: device yang
     * tadinya *usable* (`logged_in`) berubah menjadi tidak *usable*.
     *
     * Alasan diarahkan ke *usable*, bukan `needsAttention()`: keadaan
     * `connected` (terhubung tapi belum login) juga berarti device tidak bisa
     * mengirim pesan, dan operator harus tahu begitu itu terjadi — bukan hanya
     * saat `disconnected`/`connecting`.
     */
    public function notifyWhenDeviceBecomesUnusable(WaraSession $session, DeviceState $previous, DeviceState $current): void
    {
        if ($previous->isUsable() && ! $current->isUsable()) {
            WaraDeviceDisconnected::dispatch(
                session: $session,
                state: $current,
                previous: $previous,
                detectedAt: now(),
            );
        }
    }

    /**
     * Katalog device dari gateway (PRD §7.1).
     */
    public function listDevices(): DeviceList
    {
        return $this->gateway->listDevices();
    }

    /**
     * Sinkronkan katalog device dari gateway ke `wara_sessions` (PRD §7.1).
     *
     * SATU-SATUNYA sumber sinkron: perintah `wara:sync-devices` dan tombol
     * "Sinkronkan Sekarang" di halaman Device sama-sama memanggil method ini.
     *
     * 🔴 Dulu tombol halaman hanya memanggil `listDevices()` (baca saja),
     * jadi device baru dari gateway TIDAK PERNAH tersimpan — sinkron terlihat
     * berhasil (katalog terbaca) padahal database tidak berubah. Devian itu
     * yang diperbaiki di sini: logika sinkron diangkat dari `SyncDevicesCommand`
     * ke method ini.
     *
     * 🔴 Device yang hilang dari gateway DIPERLAKUKAN DUA CARA, dan bedanya
     * yang penting:
     *
     * - Masih dipakai `wara_routes` → ditandai `is_present = false`, TIDAK
     *   dihapus. Menghapus baris akan diam-diam membuang keputusan admin yang
     *   tersimpan di `wara_routes` (`client_id` + `purpose`) dan menyembunyikan
     *   fakta bahwa routing-nya kini menunjuk device yang tak ada.
     * - Tidak dipakai route mana pun → DIHAPUS. Tidak ada keputusan admin yang
     *   hilang, dan membiarkannya berarti ghost device terus menumpuk di
     *   halaman Device setelah admin membersihkannya di GOWA.
     *
     * 🔴 Gateway melaporkan NOL device = jangan ubah apa pun. Kalau nol
     * diartikan "semua hilang", daftar yang kebetulan kosong menghapus/menandai
     * SEMUA device dalam satu sinkron.
     *
     * @param  bool  $dryRun  kembalikan rencana tanpa menulis database
     * @return array{
     *     total: int,
     *     skipped: int,
     *     saved: list<array{device_id: string, display_name: string|null, state: DeviceState}>,
     *     orphaned: list<array{device_id: string, display_name: string|null}>,
     *     deleted: list<array{device_id: string, display_name: string|null}>
     * }
     *
     * @throws WaraException ketidakmampuan menghubungi gateway → pemanggil
     *                       memutuskan: command gagal, Livewire tampilkan toast
     */
    public function syncDevices(bool $dryRun = false): array
    {
        $devices = $this->listDevices();

        if ($devices->count() === 0) {
            return ['total' => 0, 'skipped' => 0, 'saved' => [], 'orphaned' => [], 'deleted' => []];
        }

        $result = [
            'total' => $devices->count(),
            'skipped' => 0,
            'saved' => [],
            'orphaned' => [],
            'deleted' => [],
        ];

        $seen = [];

        foreach ($devices as $device) {
            if ($device->sessionId === '') {
                $result['skipped']++;

                continue;
            }

            $seen[] = $device->sessionId;

            $session = WaraSession::query()->firstOrNew(['device_id' => $device->sessionId]);

            $previous = $session->currentState();

            $session->fill([
                'jid' => $device->jid,
                'display_name' => $device->displayName,
                'is_present' => true,
                'is_connected' => $device->state !== DeviceState::Disconnected,
                'is_logged_in' => $device->state->isUsable(),
                'last_seen_at' => now(),
            ]);

            if (! $dryRun) {
                $session->save();

                // Transisi `logged_in -> tidak siap` memancarkan
                // WaraDeviceDisconnected (alert Slack). Ditulis setelah
                // `save()` supaya keadaan baru sudah tersimpan saat listener
                // membaca session.
                $this->notifyWhenDeviceBecomesUnusable($session, $previous, $device->state);
            }

            $result['saved'][] = [
                'device_id' => $device->sessionId,
                'display_name' => $device->displayName,
                'state' => $device->state,
            ];
        }

        $orphaned = WaraSession::query()
            ->whereNotIn('device_id', $seen)
            ->where('is_present', true)
            ->get();

        foreach ($orphaned as $session) {
            // Route yang menunjuk device ini = keputusan admin. Kehadirannya
            // mengubah perlakuan: device yang masih terpakai disimpan (offline),
            // yang tak terpakai dihapus. `wara_routes.device_id` tidak punya FK
            // ke `wara_sessions`, jadi menghapus hanya aman selama tak ada route.
            $hasRoutes = $session->routes()->exists();

            if (! $dryRun && ! $hasRoutes) {
                $session->delete();

                $result['deleted'][] = [
                    'device_id' => $session->device_id,
                    'display_name' => $session->display_name,
                ];

                continue;
            }

            if (! $dryRun) {
                $previous = $session->currentState();

                $session->forceFill([
                    'is_present' => false,
                    'is_connected' => false,
                    'is_logged_in' => false,
                ])->save();

                // Device hilang dari katalog = tidak tersedia, sama seperti
                // disconnected. Tetap lewat jalur yang sama supaya alert Slack
                // (dan consumer lain) mendengar satu kontrak yang konsisten.
                $this->notifyWhenDeviceBecomesUnusable($session, $previous, DeviceState::Disconnected);
            }

            $result['orphaned'][] = [
                'device_id' => $session->device_id,
                'display_name' => $session->display_name,
            ];
        }

        return $result;
    }

    public function gateway(): WaraGateway
    {
        return $this->gateway;
    }

    /**
     * Catat pesan keluar. Kegagalan pencatatan tidak boleh menggagalkan
     * pengiriman — yang penting pesannya terkirim.
     *
     * `session_key` dan `attempt` diisi supaya pola percobaan pada satu sesi
     * login bisa dibaca dari `wara_logs` (PRD §10.2). Tanpa itu, pola restriksi
     * baru terlihat setelah kejadian — dan saat itu nomor sudah bermasalah.
     */
    protected function recordOutgoing(
        WaraSession $session,
        string $phone,
        string $body,
        ?string $sessionKey,
        ?int $attempt,
        SendResult $result,
        ?WaraClient $client = null,
        ?int $latencyMs = null,
    ): void {
        try {
            WaraLog::query()->create([
                'direction' => 'out',
                'event' => 'message',
                'device_id' => $session->device_id,
                // 🔴 Hanya untuk arah keluar (PRD §14). Inbound tidak bisa
                // diatribusikan: webhook hanya tahu `device_id`, dan satu
                // device boleh melayani banyak client. `WebHookController`
                // tidak pernah mengisi kolom ini.
                'client_id' => $client?->id,
                'phone' => $phone,
                'message_id' => $result->messageId,
                'body' => $body,
                'status' => $result->accepted ? 'accepted' : 'rejected',
                'session_key' => $sessionKey,
                'attempt' => $attempt,
                // Null berarti "tidak terukur" — jalur `GatewayException` tidak
                // punya angka yang jujur. Lihat catatan migration.
                'latency_ms' => $latencyMs,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Gagal mencatat pesan keluar Wara ke wara_logs', [
                // Pesan QueryException memuat nilai kolom: nomor dan isi pesan.
                'message' => ($e->getPrevious() ?? $e)->getMessage(),
            ]);
        }
    }

    /**
     * Terapkan header/footer branding milik client, kalau client punya.
     *
     * Branding adalah teks statis per client (admin-only, diatur di form
     * Client) yang ditempelkan ke SEMUA pesan keluar atas nama client itu,
     * dipisah body dengan dua newline. Toggle mati atau teks kosong berarti
     * pesan dikirim apa adanya.
     *
     * Pemanggil tanpa `?WaraClient` (mis. `WaraChannel`, jalur internal) tidak
     * punya client yang bisa membranding, jadi method ini membiarkannya lewat.
     */
    protected function applyClientBranding(?WaraClient $client, string $message): string
    {
        if ($client === null) {
            return $message;
        }

        $header = $client->header_enabled ? trim((string) $client->header_text) : '';
        $footer = $client->footer_enabled ? trim((string) $client->footer_text) : '';

        if ($header !== '') {
            $message = $header."\n\n".$message;
        }

        if ($footer !== '') {
            $message .= "\n\n".$footer;
        }

        return $message;
    }

    protected function buildOtpMessage(string $otpCode): string
    {
        return sprintf("Kode OTP Anda: *%s*\n\nMasukkan kode ini untuk melanjutkan.", $otpCode);
    }

    /**
     * Label konteks untuk pesan exception — wajib menyebut tujuan/device yang
     * bermasalah agar admin tahu harus memperbaiki apa (§6.5.2).
     *
     * 🔴 Client ikut disebut. Tanpa itu, dua client yang sama-sama memakai
     * purpose `notifikasi` akan menghasilkan pesan error yang identik, dan
     * admin tidak akan tahu route client mana yang bermasalah.
     */
    protected function describeContext(
        ?string $purpose,
        ?string $deviceId,
        ?WaraClient $client = null,
    ): string {
        if (filled($deviceId)) {
            return sprintf('device "%s"', $deviceId);
        }

        if ($client !== null && filled($purpose)) {
            return sprintf('client "%s" purpose "%s"', $client->name, $purpose);
        }

        if (filled($purpose)) {
            return sprintf('purpose "%s"', $purpose);
        }

        return 'default_device_id';
    }
}
