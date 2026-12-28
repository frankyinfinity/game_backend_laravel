<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Map extends Model
{
    protected $table = 'map';

    protected $fillable = ['player_id', 'image', 'grid_width', 'grid_height', 'extended_radius', 'json_star', 'json_planet'];

    protected $casts = [
        'grid_width'      => 'integer',
        'grid_height'     => 'integer',
        'extended_radius' => 'integer',
        'json_star'       => 'array',
        'json_planet'     => 'array',
    ];

    public function player()
    {
        return $this->belongsTo(Player::class);
    }
}
