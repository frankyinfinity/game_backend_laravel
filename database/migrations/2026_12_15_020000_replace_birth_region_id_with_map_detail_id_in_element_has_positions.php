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
        Schema::table('element_has_positions', function (Blueprint $table) {
            $table->dropForeign(['birth_region_id']);
            $table->dropColumn('birth_region_id');

            $table->unsignedBigInteger('map_detail_id')->nullable()->after('session_id');
            $table->foreign('map_detail_id')->references('id')->on('map_detail')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('element_has_positions', function (Blueprint $table) {
            $table->dropForeign(['map_detail_id']);
            $table->dropColumn('map_detail_id');

            $table->unsignedBigInteger('birth_region_id')->nullable()->after('session_id');
            $table->foreign('birth_region_id')->references('id')->on('birth_regions');
        });
    }
};
