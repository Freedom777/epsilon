<?php

namespace App\Models;

use App\Enums\ItemGradeEnum;
use App\Enums\ItemRarityEnum;
use App\Enums\ItemSubtypeEnum;
use App\Enums\ItemTypeEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Item extends Model
{
    public $incrementing = false;
    protected $keyType = 'integer';

    protected $fillable = [
        'id',
        'title',
        'normalized_title',
        'type',
        'subtype',
        'grade',
        'hero_class',
        'rarity',
        'durability_max',
        'price',
        'is_personal',
        'is_event',
        'is_obsolete',
        'status',
        'extra',
        'description',
        'raw_response',
    ];

    protected $casts = [
        'id'                 => 'integer',
        'is_personal'        => 'boolean',
        'is_event'           => 'boolean',
        'is_obsolete'        => 'boolean',
    ];

    public function listings(): HasMany
    {
        return $this->hasMany(Listing::class);
    }
}
