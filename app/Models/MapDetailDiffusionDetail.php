<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MapDetailDiffusionDetail extends Model
{
    protected $table = 'map_detail_diffusion_detail';

    protected $fillable = ['map_detail_diffusion_id', 'json_chimical_element', 'json_complex_chimical_element', 'from', 'to'];

    protected $casts = [
        'json_chimical_element'        => 'array',
        'json_complex_chimical_element'=> 'array',
        'from'                         => 'integer',
        'to'                           => 'integer',
    ];

    public function mapDetailDiffusion()
    {
        return $this->belongsTo(MapDetailDiffusion::class);
    }
}
