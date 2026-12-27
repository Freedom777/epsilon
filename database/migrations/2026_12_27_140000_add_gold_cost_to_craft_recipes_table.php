<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Для уже существующих баз: create_craft_recipes_table теперь сразу создаёт gold_cost,
 * на свежей установке колонка уже есть и миграция ничего не делает.
 *
 * Значения строит команда: php artisan craft:sync
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('craft_recipes', 'gold_cost')) {
            return;
        }

        Schema::table('craft_recipes', function (Blueprint $table) {
            $table->unsignedInteger('gold_cost')->nullable()->after('energy_cost');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('craft_recipes', 'gold_cost')) {
            Schema::table('craft_recipes', function (Blueprint $table) {
                $table->dropColumn('gold_cost');
            });
        }
    }
};
