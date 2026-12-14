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
        Schema::create('map_detail', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_id')->constrained('map')->cascadeOnDelete();
            $table->json('json_region')->nullable();
            $table->json('json_climate')->nullable();
            $table->string('image');
            $table->integer('i');
            $table->integer('j');
            $table->integer('grid_width');
            $table->integer('grid_height');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('map_detail');
    }
};
