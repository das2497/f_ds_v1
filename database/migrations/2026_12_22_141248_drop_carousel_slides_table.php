<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * The homepage carousel was removed, so its slides, their uploaded media
 * and the global carousel size settings are deleted for good.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('carousel_slides');

        DB::table('app_settings')->whereIn('key', ['carousel.width', 'carousel.height'])->delete();

        Storage::disk('public')->deleteDirectory('carousel');
    }

    /**
     * Recreates the empty table only: deleted slides and media can't be restored.
     */
    public function down(): void
    {
        Schema::create('carousel_slides', function (Blueprint $table) {
            $table->id();
            $table->enum('media_type', ['image', 'video'])->default('image');
            $table->string('media_path')->nullable();
            $table->string('background_color', 7)->default('#DBEAFE');
            $table->unsignedSmallInteger('media_width')->default(300);
            $table->unsignedSmallInteger('media_height')->default(300);
            $table->string('eyebrow_text')->nullable();
            $table->string('headline')->nullable();
            $table->text('subtext')->nullable();
            $table->string('cta_label')->nullable();
            $table->string('cta_link')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }
};
