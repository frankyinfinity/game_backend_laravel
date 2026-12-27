<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Tile extends Model
{
    public const STATE_CREATED = 'created';
    public const STATE_COMPLETED = 'completed';
    public const STATE_EXTENDED = 'extended';

    protected $fillable = [
        'name',
        'family_tile_id',
        'color',
        'type',
        'state',
        'image',
        'tile_id',
    ];

    public static function getStateLabels(): array
    {
        return [
            self::STATE_CREATED => 'Creato',
            self::STATE_COMPLETED => 'Completato',
        ];
    }

    protected static function booted()
    {
        static::observe(\App\Observers\TileObserver::class);
    }

    public function familyTile()
    {
        return $this->belongsTo(FamilyTile::class);
    }

    public function defaultClimates(){
        return $this->hasMany(Climate::class,'default_tile_id','id');
    }

}
