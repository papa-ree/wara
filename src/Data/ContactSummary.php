<?php

namespace Bale\Wara\Data;

/**
 * Satu kontak tersimpan di address book device gateway.
 *
 * `name` adalah nama yang ditampilkan gateway, jadi consumer tidak perlu
 * menebaknya dari nomor. `phone` NULL berarti JID itu bukan nomor telepon.
 */
final readonly class ContactSummary
{
    public function __construct(
        public ?string $phone = null,
        public ?string $name = null,
    ) {}
}
