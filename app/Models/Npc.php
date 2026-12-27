<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Npc extends Model
{
    public $incrementing = false;
    protected $keyType = 'integer';

    protected $fillable = [
        'id', 'city_id', 'title', 'normalized_title', 'is_event', 'description',
    ];

    protected $casts = [
        'id'       => 'integer',
        'is_event' => 'boolean',
    ];

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /** Рецепты, которые крафтит этот NPC. */
    public function craftRecipes(): BelongsToMany
    {
        return $this->belongsToMany(CraftRecipe::class, 'craft_recipe_npc');
    }
}
