<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Для уже существующих баз: create_items_table теперь сразу создаёт is_obsolete,
 * на свежей установке колонка уже есть и миграция ничего не делает.
 *
 * Значения заполняются разбором raw_response (описание «Устаревшее»):
 *   php artisan items:fetch --process-only --dry-run --from=1 --to=100000
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('items', 'is_obsolete')) {
            return;
        }

        Schema::table('items', function (Blueprint $table) {
            $table->boolean('is_obsolete')->default(false)->after('is_event');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('items', 'is_obsolete')) {
            Schema::table('items', function (Blueprint $table) {
                $table->dropColumn('is_obsolete');
            });
        }
    }
};
