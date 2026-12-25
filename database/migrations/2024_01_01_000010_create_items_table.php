<?php

use App\Enums\HeroClass;
use App\Enums\ItemGradeEnum;
use App\Enums\ItemRarityEnum;
use App\Enums\ItemSubtypeEnum;
use App\Enums\ItemTypeEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('title')->nullable();
            $table->string('normalized_title')->nullable();
            $table->enum('type', array_column(ItemTypeEnum::cases(), 'value'))->nullable();
            $table->enum('subtype', array_column(ItemSubtypeEnum::cases(), 'value'))->nullable();
            $table->enum('grade', array_column(ItemGradeEnum::cases(), 'value'))->nullable();
            $table->enum('hero_class', array_column(HeroClass::cases(), 'value'))->nullable(); // класс героя (вариант экипировки)
            $table->enum('rarity', array_column(ItemRarityEnum::cases(), 'value'))->nullable();
            $table->unsignedSmallInteger('durability_max')->nullable();
            $table->unsignedSmallInteger('price')->nullable();
            $table->boolean('is_personal')->default(false);
            $table->boolean('is_event')->default(false);
            $table->boolean('is_obsolete')->default(false); // «Устаревшее»: бот помечает старые версии предметов
            $table->enum('status', ['process', 'ok', 'empty', 'error'])->default('process');
            $table->timestamps();
            $table->text('extra')->nullable();
            $table->text('description')->nullable();
            $table->text('raw_response')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('items');
    }
};
