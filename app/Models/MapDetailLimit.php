<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MapDetailLimit extends Model
{
    protected $table = 'map_detail_limit';

    protected $fillable = ['map_detail_id', 'family_tile_id', 'json_family_tile'];

    protected $casts = [
        'json_family_tile' => 'array',
    ];

    public function mapDetail()
    {
        return $this->belongsTo(MapDetail::class);
    }

    public function familyTile()
    {
        return $this->belongsTo(FamilyTile::class);
    }

    public function mapDetailLimitDetails()
    {
        return $this->hasMany(MapDetailLimitDetail::class);
    }
}
