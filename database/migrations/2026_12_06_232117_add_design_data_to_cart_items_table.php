<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->json('design_data')->nullable()->after('product_variant_id');

            // The unique index below is the only index with `cart_id` as a
            // leading column — it's what backs cart_items_cart_id_foreign,
            // not just the uniqueness rule. MySQL refuses to drop it until
            // both of its columns have some other index to fall back on, so
            // each gets a plain one first (committed as its own ALTER TABLE
            // statement — MySQL still refuses the drop further down if the
            // adds and the drop are combined into one statement, even
            // though the replacement indexes are listed first).
            $table->index('cart_id', 'cart_items_cart_id_index');
            $table->index('product_variant_id', 'cart_items_product_variant_id_index');
        });

        Schema::table('cart_items', function (Blueprint $table) {
            // A customized line is unique to the design a customer drew, not
            // just to the variant — two customers (or the same customer
            // twice) can have the same variant in their cart with different
            // artwork, which this constraint would otherwise reject
            // outright regardless of design_data differing.
            $table->dropUnique(['cart_id', 'product_variant_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Deliberately leaves the two plain indexes from up() in place:
        // the composite unique only re-covers cart_id as a FK-satisfying
        // prefix, not product_variant_id (it's second in that index), so
        // dropping cart_items_product_variant_id_index here would hit the
        // exact same "needed in a foreign key constraint" error up() exists
        // to avoid. A harmless redundant index beats that.
        Schema::table('cart_items', function (Blueprint $table) {
            $table->unique(['cart_id', 'product_variant_id']);
            $table->dropColumn('design_data');
        });
    }
};
