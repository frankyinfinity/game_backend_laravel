<?php

use App\Services\ExtendedBorderService;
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
        Schema::table('map', function (Blueprint $table) {
            $table->unsignedSmallInteger('extended_radius')->default(ExtendedBorderService::EXTENDED_RADIUS)->after('grid_height');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('map', function (Blueprint $table) {
            $table->dropColumn('extended_radius');
        });
    }
};
