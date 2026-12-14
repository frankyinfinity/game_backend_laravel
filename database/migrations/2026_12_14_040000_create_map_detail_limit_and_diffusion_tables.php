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
        Schema::create('map_detail_limit', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_detail_id')->constrained('map_detail')->cascadeOnDelete();
            $table->foreignId('family_tile_id')->constrained('family_tiles')->cascadeOnDelete();
            $table->json('json_family_tile');
            $table->timestamps();
        });

        Schema::create('map_detail_limit_detail', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_detail_limit_id')->constrained('map_detail_limit')->cascadeOnDelete();
            $table->json('json_chimical_element')->nullable();
            $table->json('json_complex_chimical_element')->nullable();
            $table->integer('limit_value');
            $table->timestamps();
        });

        Schema::create('map_detail_diffusion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_detail_id')->constrained('map_detail')->cascadeOnDelete();
            $table->foreignId('family_tile_id')->constrained('family_tiles')->cascadeOnDelete();
            $table->json('json_family_tile');
            $table->timestamps();
        });

        Schema::create('map_detail_diffusion_detail', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_detail_diffusion_id')->constrained('map_detail_diffusion')->cascadeOnDelete();
            $table->json('json_chimical_element')->nullable();
            $table->json('json_complex_chimical_element')->nullable();
            $table->integer('from');
            $table->integer('to');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('map_detail_diffusion_detail');
        Schema::dropIfExists('map_detail_diffusion');
        Schema::dropIfExists('map_detail_limit_detail');
        Schema::dropIfExists('map_detail_limit');
    }
};
