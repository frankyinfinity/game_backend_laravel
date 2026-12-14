<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MapDetailTileElement extends Model
{
    protected $table = 'map_detail_tile_element';

    protected $fillable = ['map_detail_tile_id', 'json_chimical_element_id', 'json_complex_chimical_element_id', 'quantity'];

    protected $casts = [
        'json_chimical_element_id'        => 'array',
        'json_complex_chimical_element_id'=> 'array',
        'quantity'                        => 'integer',
    ];

    public function mapDetailTile()
    {
        return $this->belongsTo(MapDetailTile::class);
    }
}
