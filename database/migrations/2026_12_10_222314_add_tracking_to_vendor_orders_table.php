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
        Schema::table('vendor_orders', function (Blueprint $table) {
            $table->string('vendor_status')->nullable()->after('status');
            $table->string('tracking_number')->nullable()->after('vendor_status');
            $table->string('carrier')->nullable()->after('tracking_number');
            $table->string('tracking_url', 1000)->nullable()->after('carrier');
            $table->timestamp('shipped_at')->nullable()->after('submitted_at');
            $table->timestamp('tracking_synced_at')->nullable()->after('shipped_at');
            $table->timestamp('tracking_notified_at')->nullable()->after('tracking_synced_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vendor_orders', function (Blueprint $table) {
            $table->dropColumn(['vendor_status', 'tracking_number', 'carrier', 'tracking_url', 'shipped_at', 'tracking_synced_at', 'tracking_notified_at']);
        });
    }
};
