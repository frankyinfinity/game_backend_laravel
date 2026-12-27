<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MapDetail extends Model
{
    protected $table = 'map_detail';

    protected $fillable = ['map_id', 'json_region', 'json_climate', 'image', 'image_extended', 'i', 'j', 'grid_width', 'grid_height'];

    protected $casts = [
        'i'           => 'integer',
        'j'           => 'integer',
        'grid_width'  => 'integer',
        'grid_height' => 'integer',
        'json_region' => 'array',
        'json_climate'=> 'array',
    ];

    public function map()
    {
        return $this->belongsTo(Map::class);
    }
}
