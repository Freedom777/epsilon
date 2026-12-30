<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MobDropIndex extends Model
{
    protected $table = 'mob_drop_index';

    public $timestamps = false;

    protected $fillable = [
        'mob_id',
        'asset_id',
        'drop_text',
        'normalized',
    ];

    /**
     * Ключ дропа (ресурс или экипировка): единый для индекса поиска и для API бестиария.
     */
    public static function keyFor(Asset|Item $drop): string
    {
        return $drop->normalized_title ?? mb_strtolower((string) $drop->title);
    }

    public function mob(): BelongsTo
    {
        return $this->belongsTo(Mob::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }
}
