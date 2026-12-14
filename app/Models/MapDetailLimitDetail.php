<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MapDetailLimitDetail extends Model
{
    protected $table = 'map_detail_limit_detail';

    protected $fillable = ['map_detail_limit_id', 'json_chimical_element', 'json_complex_chimical_element', 'limit_value'];

    protected $casts = [
        'json_chimical_element'        => 'array',
        'json_complex_chimical_element'=> 'array',
        'limit_value'                  => 'integer',
    ];

    public function mapDetailLimit()
    {
        return $this->belongsTo(MapDetailLimit::class);
    }
}
