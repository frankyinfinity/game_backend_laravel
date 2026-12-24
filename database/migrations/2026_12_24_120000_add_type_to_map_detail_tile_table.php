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
        Schema::table('map_detail_tile', function (Blueprint $table) {
            $table->string('type')->default(MapDetailTile::TYPE_NORMAL)->after('map_detail_id')->before('tile_i');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('map_detail_tile', function (Blueprint $table) {
            $table->dropColumn('type');
        });
    }
};
