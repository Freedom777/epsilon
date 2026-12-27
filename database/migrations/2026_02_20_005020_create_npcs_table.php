<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('npcs', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->foreignId('city_id')->nullable()->constrained('cities')->cascadeOnUpdate()->nullOnDelete();
            $table->string('title')->nullable();
            $table->string('normalized_title')->nullable();
            $table->boolean('is_event')->default(false); // ивентовый NPC: в игре появляется только на время ивентов
            $table->timestamps();
            $table->text('description')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('npcs');
    }
};
