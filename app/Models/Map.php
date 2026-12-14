<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Map extends Model
{
    protected $table = 'map';

    protected $fillable = ['player_id', 'image', 'grid_width', 'grid_height', 'json_star', 'json_planet'];

    protected $casts = [
        'grid_width'  => 'integer',
        'grid_height' => 'integer',
        'json_star'   => 'array',
        'json_planet' => 'array',
    ];

    public function player()
    {
        return $this->belongsTo(Player::class);
    }
}
