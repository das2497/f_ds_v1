<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per homepage hero panel (the big main panel and the two promo
     * cards beside it). A slot with no row yet shows its built-in default.
     */
    public function up(): void
    {
        Schema::create('homepage_hero_panels', function (Blueprint $table) {
            $table->id();
            $table->string('slot', 20)->unique();
            $table->string('eyebrow', 60)->nullable();
            $table->string('title', 120);
            $table->string('body', 300)->nullable();
            $table->string('link_label', 40)->nullable();
            $table->string('link_url')->nullable();
            $table->string('image_path')->nullable();
            $table->string('background_color', 7);
            $table->string('text_color', 7);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('homepage_hero_panels');
    }
};
