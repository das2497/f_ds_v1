<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per package. A vendor order can ship in several: AliExpress
     * splits it by seller. `vendor_orders.tracking_number` stays as a summary
     * of all of them; its carrier, tracking_url and tracking_notified_at
     * columns are no longer written.
     */
    public function up(): void
    {
        Schema::create('vendor_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_order_id')->constrained()->cascadeOnDelete();
            $table->string('vendor_external_order_id')->nullable();
            $table->string('tracking_number', 100);
            // The number the vendor gave, kept when an admin corrects it.
            $table->string('vendor_tracking_number', 100)->nullable();
            $table->string('carrier')->nullable();
            $table->string('tracking_url', 1000)->nullable();
            $table->json('order_item_ids')->nullable();
            $table->boolean('edited_by_admin')->default(false);
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['vendor_order_id', 'tracking_number']);
        });

        DB::table('vendor_orders')->whereNotNull('tracking_number')->orderBy('id')->each(function (object $vendorOrder) {
            $numbers = array_values(array_unique(array_filter(array_map(trim(...), explode(',', $vendorOrder->tracking_number)))));
            $externalIds = array_filter(array_map(trim(...), explode(',', (string) $vendorOrder->vendor_external_order_id)));

            foreach ($numbers as $number) {
                DB::table('vendor_shipments')->insert([
                    'vendor_order_id' => $vendorOrder->id,
                    'vendor_external_order_id' => count($externalIds) === 1 ? reset($externalIds) : null,
                    'tracking_number' => mb_substr($number, 0, 100),
                    'carrier' => $vendorOrder->carrier,
                    'tracking_url' => count($numbers) === 1 ? $vendorOrder->tracking_url : null,
                    'shipped_at' => $vendorOrder->shipped_at,
                    // Never email customers again about packages from before this table.
                    'notified_at' => $vendorOrder->tracking_notified_at ?? now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_shipments');
    }
};
