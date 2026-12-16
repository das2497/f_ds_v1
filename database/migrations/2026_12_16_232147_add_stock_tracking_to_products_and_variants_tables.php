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
        Schema::table('product_variants', function (Blueprint $table) {
            // Null means unknown — Printful, for one, never gives a number.
            $table->unsignedInteger('stock_quantity')->nullable()->after('stock_status');
        });

        Schema::table('products', function (Blueprint $table) {
            // out_of_stock, not_available or api_error; null when the
            // product wasn't taken off sale by the stock check.
            $table->string('auto_deactivated_reason', 30)->nullable()->index();
            $table->timestamp('auto_deactivated_at')->nullable();
            // Last time the source answered / was asked.
            $table->timestamp('stock_checked_at')->nullable();
            $table->timestamp('stock_attempted_at')->nullable();
            $table->text('stock_check_error')->nullable();
            $table->timestamp('source_missing_since')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('stock_quantity');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['auto_deactivated_reason']);
            $table->dropColumn([
                'auto_deactivated_reason', 'auto_deactivated_at', 'stock_checked_at',
                'stock_attempted_at', 'stock_check_error', 'source_missing_since',
            ]);
        });
    }
};
