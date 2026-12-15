<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the legacy birth_* tables. The runtime now uses Map/MapDetail
     * (map, map_detail, map_detail_tile, map_detail_tile_element,
     * map_detail_limit, map_detail_limit_detail, map_detail_diffusion).
     */
    public function up(): void
    {
        Schema::dropIfExists('birth_region_detail_data');
        Schema::dropIfExists('birth_region_diffusion_details');
        Schema::dropIfExists('birth_region_limit_details');
        Schema::dropIfExists('birth_region_details');
        Schema::dropIfExists('birth_region_diffusions');
        Schema::dropIfExists('birth_region_limits');
        Schema::dropIfExists('birth_regions');
        Schema::dropIfExists('birth_climates');
        Schema::dropIfExists('birth_planets');
    }

    public function down(): void
    {
        // Le tabelle birth_* non vengono ricreate: il sistema Map/MapDetail
        // le ha sostituite in modo irreversibile.
    }
};
