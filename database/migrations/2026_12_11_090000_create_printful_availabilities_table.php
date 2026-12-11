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
        Schema::create('printful_availabilities', function (Blueprint $table) {
            $table->id();
            $table->string('vendor_external_id')->unique();
            $table->unsignedInteger('us_variants');
            $table->unsignedInteger('total_variants');
            $table->json('regions');
            $table->timestamp('checked_at')->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('printful_availabilities');
    }
};
