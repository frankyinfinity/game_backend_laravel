<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MapDetailTile extends Model
{
    public const TYPE_NORMAL = 'normal';
    public const TYPE_EXTENDED = 'extended';

    protected $table = 'map_detail_tile';

    protected $fillable = ['map_detail_id', 'type', 'tile_i', 'tile_j', 'json_tile', 'json_generator', 'json_coordinates', 'data'];

    protected $casts = [
        'tile_i'           => 'integer',
        'tile_j'           => 'integer',
        'json_tile'        => 'array',
        'json_generator'   => 'array',
        'json_coordinates' => 'array',
        'data'             => 'array',
    ];

    public function mapDetail()
    {
        return $this->belongsTo(MapDetail::class);
    }

    public function mapDetailTileElements()
    {
        return $this->hasMany(MapDetailTileElement::class);
    }
}
