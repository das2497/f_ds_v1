<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Rich text; every h3 starts a full-width section under the details.
            $table->mediumText('page_sections')->nullable()->after('highlights');
        });

        DB::table('products')->whereNotNull('story_sections')->select('id', 'story_sections')->lazyById()->each(function (object $product) {
            $html = collect(json_decode($product->story_sections, true) ?: [])
                ->map(fn (array $section) => '<h3 class="bi-'.e($section['icon'] ?? 'stars').'">'.e($section['heading']).'</h3><p>'.e($section['text']).'</p>')
                ->implode('');

            DB::table('products')->where('id', $product->id)->update(['page_sections' => $html ?: null]);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('story_sections');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('story_sections')->nullable()->after('highlights');
            $table->dropColumn('page_sections');
        });
    }
};
