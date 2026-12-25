<?php

use App\Enums\HeroClass;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Для уже существующих баз: create_items_table и create_assets_table теперь сразу
 * создают hero_class, на свежей установке колонка уже есть и миграция ничего не делает.
 *
 * Значения заполняются разбором названий:
 *   php artisan items:fetch  --process-only --dry-run --to=100000
 *   php artisan assets:fetch --process-only --dry-run --to=100000
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['items', 'assets'] as $name) {
            if (Schema::hasColumn($name, 'hero_class')) {
                continue;
            }

            Schema::table($name, function (Blueprint $table) {
                $table->enum('hero_class', array_column(HeroClass::cases(), 'value'))
                    ->nullable()
                    ->after('grade');
            });
        }
    }

    public function down(): void
    {
        foreach (['items', 'assets'] as $name) {
            if (Schema::hasColumn($name, 'hero_class')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropColumn('hero_class');
                });
            }
        }
    }
};
