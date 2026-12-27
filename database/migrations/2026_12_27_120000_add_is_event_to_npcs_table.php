<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Для уже существующих баз: create_npcs_table теперь сразу создаёт is_event,
 * на свежей установке колонка уже есть и миграция ничего не делает.
 *
 * Значения вносит сидер: php artisan db:seed --class=NpcsSeeder
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('npcs', 'is_event')) {
            return;
        }

        Schema::table('npcs', function (Blueprint $table) {
            $table->boolean('is_event')->default(false)->after('normalized_title');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('npcs', 'is_event')) {
            Schema::table('npcs', function (Blueprint $table) {
                $table->dropColumn('is_event');
            });
        }
    }
};
