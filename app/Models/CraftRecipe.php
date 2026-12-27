<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CraftRecipe extends Model
{
    protected $fillable = [
        'item_id',
        'asset_id',
        'craft_skill',
        'craft_level',
        'energy_cost',
        'gold_cost',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /** Все NPC, которые крафтят по этому рецепту. */
    public function npcs(): BelongsToMany
    {
        return $this->belongsToMany(Npc::class, 'craft_recipe_npc');
    }

    public function components(): HasMany
    {
        return $this->hasMany(CraftRecipeItemComponent::class);
    }

    /**
     * Результат крафта: item или asset.
     */
    public function product(): Item|Asset|null
    {
        return $this->item ?? $this->asset;
    }

    public function isItem(): bool
    {
        return $this->item_id !== null;
    }

    public function isAsset(): bool
    {
        return $this->asset_id !== null;
    }

    /** «Алхимия: Мастер 1» / «Мастер 1» / «Алхимия» / null */
    public function skillLabel(): ?string
    {
        $parts = array_filter([$this->craft_skill, $this->craft_level]);

        return $parts === [] ? null : implode(': ', $parts);
    }
}
