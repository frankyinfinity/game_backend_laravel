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
        Schema::create('map_detail_tile_element', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_detail_tile_id')->constrained('map_detail_tile')->cascadeOnDelete();
            $table->json('json_chimical_element_id')->nullable();
            $table->json('json_complex_chimical_element_id')->nullable();
            $table->integer('quantity');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('map_detail_tile_element');
    }
};
