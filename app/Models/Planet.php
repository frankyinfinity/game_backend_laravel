<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Planet extends Model
{
    const STATE_CREATED = 0;
    const STATE_COMPLETED = 1;

    const STATE_CREATED_LABEL = 'Creato';
    const STATE_COMPLETED_LABEL = 'Completato';

    protected $guarded = ['id', 'created_at', 'updated_at'];

    protected $casts = [
        'planet_region_width'  => 'integer',
        'planet_region_height' => 'integer',
        'planet_climate_id'    => 'integer',
        'state'                => 'integer',
        'generation_data'      => 'array',
    ];

    public function regions(){
        return $this->hasMany(Region::class);
    }

    public function climate()
    {
        return $this->belongsTo(Climate::class, 'planet_climate_id');
    }

    public function zonePlanets()
    {
        return $this->hasMany(StarZoneHasPlanet::class, 'planet_id');
    }

}
