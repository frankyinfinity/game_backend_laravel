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
        Schema::table('planets', function (Blueprint $table) {
            $table->unsignedInteger('planet_region_width')->default(0);
            $table->unsignedInteger('planet_region_height')->default(0);
            $table->foreignId('planet_climate_id')->nullable()->constrained('climates')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('planets', function (Blueprint $table) {
            $table->dropForeign(['planet_climate_id']);
            $table->dropColumn(['planet_region_width', 'planet_region_height', 'planet_climate_id']);
        });
    }
};
