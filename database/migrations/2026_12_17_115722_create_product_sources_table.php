<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A product's AliExpress listings in priority order (primary first),
     * each variant's SKU on every one of them, and the listing each
     * variant currently orders from.
     */
    public function up(): void
    {
        Schema::create('product_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('vendor', 30)->default('aliexpress');
            $table->string('url', 2048);
            $table->string('external_id', 64);
            $table->unsignedSmallInteger('priority')->default(1);
            $table->timestamp('last_checked_at')->nullable();
            $table->text('last_error')->nullable();
            // Set while the listing says it is delisted or has no SKUs.
            $table->timestamp('unavailable_since')->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'external_id']);
        });

        Schema::create('product_variant_source_skus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_source_id')->constrained()->cascadeOnDelete();
            $table->string('vendor_sku', 100);
            $table->decimal('cost_price', 10, 2)->nullable();
            $table->unsignedInteger('stock_quantity')->default(0);
            $table->timestamps();

            $table->unique(['product_variant_id', 'product_source_id'], 'variant_source_unique');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->foreignId('product_source_id')->nullable()->after('vendor_sku')->constrained()->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_source_id');
        });

        Schema::dropIfExists('product_variant_source_skus');
        Schema::dropIfExists('product_sources');
    }
};
