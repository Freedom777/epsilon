<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Для уже существующих баз: create_craft_recipes_table теперь сразу создаёт итоговую схему
 * (craft_skill, craft_level, связь с NPC через craft_recipe_npc, без craft_recipes.npc_id).
 * На свежей установке всё это уже есть, и миграция ничего не делает.
 *
 * Данные рецептов производные, поэтому старые строки удаляются, а после миграции их надо построить заново:
 *   php artisan craft:sync --dry-run
 *   php artisan craft:sync
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('craft_recipes', 'craft_skill')) {
            return;
        }

        DB::table('craft_recipe_item_components')->delete();
        DB::table('craft_recipes')->delete();

        Schema::table('craft_recipes', function (Blueprint $table) {
            $table->dropForeign(['npc_id']);
            $table->dropColumn('npc_id');
            $table->string('craft_skill', 50)->nullable()->after('asset_id');
        });

        if (!Schema::hasTable('craft_recipe_npc')) {
            Schema::create('craft_recipe_npc', function (Blueprint $table) {
                $table->foreignId('craft_recipe_id')->constrained('craft_recipes')->cascadeOnDelete();
                $table->foreignId('npc_id')->constrained('npcs')->cascadeOnDelete();

                $table->primary(['craft_recipe_id', 'npc_id']);
                $table->index('npc_id');
            });
        }
    }

    public function down(): void
    {
        // Откат не поддерживается: данные рецептов восстанавливаются командой craft:sync.
    }
};
