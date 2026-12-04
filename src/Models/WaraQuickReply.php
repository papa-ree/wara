<?php

namespace Bale\Wara\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Balasan cepat global; dipanggil operator dengan `/shortcut` di inbox.
 */
class WaraQuickReply extends Model
{
    use HasUuids;

    protected $table = 'wara_quick_replies';

    /** @var bool */
    public $incrementing = false;

    /** @var string */
    protected $keyType = 'string';

    protected $fillable = [
        'shortcut',
        'body',
    ];

    protected $casts = [
        'updated_at' => 'datetime:d M Y H:i',
    ];
}
