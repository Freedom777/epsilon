<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Рецепт = блок «Ресурсы для крафта» со страницы ресурса/предмета.
 * Все NPC, которые крафтят по этому рецепту, лежат в craft_recipe_npc.
 * Таблицы производные: их строит команда craft:sync из raw_response.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('craft_recipes', function (Blueprint $table) {
            $table->id();

            // Результат крафта: item ИЛИ asset (один из двух заполнен)
            $table->foreignId('item_id')->nullable()->constrained('items')->cascadeOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained('assets')->cascadeOnDelete();

            $table->string('craft_skill', 50)->nullable();           // "Алхимия", "Кулинария", "Крафт"
            $table->string('craft_level', 50)->nullable();           // "Грандмастер 2"
            $table->unsignedSmallInteger('energy_cost')->nullable(); // 12
            $table->unsignedInteger('gold_cost')->nullable();        // «💰 Золото: (есть/999)»: деньги, а не ресурс

            $table->timestamps();

            $table->index('item_id');
            $table->index('asset_id');
        });

        Schema::create('craft_recipe_npc', function (Blueprint $table) {
            $table->foreignId('craft_recipe_id')->constrained('craft_recipes')->cascadeOnDelete();
            $table->foreignId('npc_id')->constrained('npcs')->cascadeOnDelete();

            $table->primary(['craft_recipe_id', 'npc_id']);
            $table->index('npc_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('craft_recipe_npc');
        Schema::dropIfExists('craft_recipes');
    }
};
