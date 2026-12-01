<?php

namespace Bale\Wara\Models;

use Bale\Wara\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Kontak address book gateway, disimpan per device.
 *
 * Nama sengaja plaintext karena dipakai pencarian `LIKE`. Nomor telepon
 * terenkripsi dan hanya bisa dicari persis lewat `phone_hash` — ciphertext
 * bersifat acak, jadi tidak mungkin dicari sebagian.
 */
class WaraContact extends Model
{
    use HasUuids;

    protected $table = 'wara_contacts';

    /** @var bool */
    public $incrementing = false;

    /** @var string */
    protected $keyType = 'string';

    protected $fillable = [
        'device_id',
        'phone',
        'name',
    ];

    protected $casts = [
        'phone' => 'encrypted',
        'updated_at' => 'datetime:d M Y H:i',
    ];

    protected static function booted(): void
    {
        // Upsert di WaraManager melewati event ini, jadi hash di sana diisi
        // eksplisit. Jalur model tetap perlu hook supaya baris yang dibuat
        // dari kode lain tidak diam-diam kehilangan hash.
        static::saving(function (self $contact): void {
            $phone = app(PhoneNumber::class)->toInternational((string) $contact->phone);

            if ($phone !== '') {
                $contact->phone = $phone;
                $contact->phone_hash = static::index($phone);
            }
        });
    }

    /**
     * Blind index nomor: satu-satunya cara mencari kontak berdasarkan nomor.
     */
    public static function index(string $phone): ?string
    {
        $normalized = app(PhoneNumber::class)->toInternational($phone);

        if ($normalized === '' || str_contains($normalized, '@')) {
            return null;
        }

        return hash_hmac('sha256', $normalized, static::indexKey());
    }

    /**
     * Pencarian tabel: angka = nomor persis, selain itu nama.
     *
     * @param  array<int, string>  $searchable
     */
    public static function searchForTable(Builder $builder, string $query, array $searchable): void
    {
        $query = trim($query);

        if ($query === '') {
            return;
        }

        if (preg_match('/^[\d\s+().-]+$/', $query) === 1) {
            $hash = static::index($query);

            $hash === null
                ? $builder->whereRaw('1 = 0')
                : $builder->where('phone_hash', $hash);

            return;
        }

        $builder->where(function (Builder $inner) use ($query, $searchable): void {
            foreach ($searchable as $i => $column) {
                $method = $i === 0 ? 'where' : 'orWhere';
                $inner->{$method}($column, 'like', '%'.$query.'%');
            }
        });
    }

    protected static function indexKey(): string
    {
        $key = trim((string) config('wara.index_key'));

        if ($key === '') {
            throw new RuntimeException('WARA_INDEX_KEY belum diisi di .env.');
        }

        return $key;
    }
}
