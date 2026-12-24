<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Для уже существующих баз: create_locations_table теперь сразу создаёт npc_id,
 * на свежей установке колонка уже есть и миграция ничего не делает.
 *
 * Данные (npc_id у подземелий, локации 60 и 61) вносятся сидерами, они идемпотентны:
 *   php artisan db:seed --class=CitiesSeeder
 *   php artisan db:seed --class=NpcsSeeder
 *   php artisan db:seed --class=LocationsSeeder
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('locations', 'npc_id')) {
            return;
        }

        Schema::table('locations', function (Blueprint $table) {
            $table->foreignId('npc_id')
                ->nullable()
                ->after('city_id')
                ->constrained('npcs')
                ->cascadeOnUpdate()
                ->nullOnDelete(); // NPC, который пускает в подземелье
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('locations', 'npc_id')) {
            return;
        }

        Schema::table('locations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('npc_id');
        });
    }
};
