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
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('manual_fulfillment_alerted_at')->nullable()->after('shipped_notified_at');
        });

        // Orders already past their hold are old news: no burst of alerts
        // about them on the first run.
        DB::table('orders')->where('release_at', '<=', now())->update(['manual_fulfillment_alerted_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('manual_fulfillment_alerted_at');
        });
    }
};
