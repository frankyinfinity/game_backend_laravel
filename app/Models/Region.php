<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Region extends Model
{
    const STATE_CREATED = 0;
    const STATE_GENERATED = 1;
    const STATE_COMPLETED = 2;

    const STATE_CREATED_LABEL = 'Creato';
    const STATE_GENERATED_LABEL = 'Immagine Generata';
    const STATE_COMPLETED_LABEL = 'Completato';

    protected $fillable = ['planet_id', 'climate_id', 'name', 'width', 'height', 'description', 'state', 'filename', 'original_image', 'modified_image', 'pos_x', 'pos_y'];

    protected $casts = [
        'width'  => 'integer',
        'height' => 'integer',
        'pos_x'  => 'integer',
        'pos_y'  => 'integer',
    ];

    /**
     * Normalizza una mappa regione (JSON) in una lista di entry {i, j, tile_id, tile?, generator?}.
     * Supporta il formato oggetti [{i,j,tile|tile_id}] e il formato legacy 2D map[y][x] = tileId.
     */
    public static function normalizeMap($map): array
    {
        $entries = [];
        if (!is_array($map)) {
            return $entries;
        }

        foreach ($map as $key => $item) {
            if (is_array($item) && isset($item['i'], $item['j'])) {
                $entry = ['i' => (int) $item['i'], 'j' => (int) $item['j']];
                $tileData = $item['tile'] ?? null;
                $tileId = is_object($tileData) ? ($tileData->id ?? null) : (is_array($tileData) ? ($tileData['id'] ?? null) : null);
                if (!$tileId && isset($item['tile_id'])) {
                    $tileId = (int) $item['tile_id'];
                }
                if ($tileId) {
                    $entry['tile_id'] = (int) $tileId;
                    if ($tileData) {
                        $entry['tile'] = $tileData;
                    }
                }
                if (isset($item['generator'])) {
                    $entry['generator'] = $item['generator'];
                }
                $entries[] = $entry;
            } elseif (is_int($key) && is_array($item)) {
                // Formato legacy: riga y => [x => tileId]
                foreach ($item as $x => $tileId) {
                    if ($tileId === null) {
                        continue;
                    }
                    $entries[] = ['i' => (int) $key, 'j' => (int) $x, 'tile_id' => (int) $tileId];
                }
            }
        }

        return $entries;
    }

    public function planet()
    {
        return $this->belongsTo(Planet::class);
    }

    public function climate()
    {
        return $this->belongsTo(Climate::class);
    }

    public function getStateLabelAttribute()
    {
        return match ($this->state) {
            self::STATE_CREATED => self::STATE_CREATED_LABEL,
            self::STATE_GENERATED => self::STATE_GENERATED_LABEL,
            self::STATE_COMPLETED => self::STATE_COMPLETED_LABEL,
            default => 'Sconosciuto',
        };
    }

    public function getStateBadgeAttribute()
    {
        return match ($this->state) {
            self::STATE_CREATED => '<span class="badge badge-secondary">' . self::STATE_CREATED_LABEL . '</span>',
            self::STATE_GENERATED => '<span class="badge badge-info">' . self::STATE_GENERATED_LABEL . '</span>',
            self::STATE_COMPLETED => '<span class="badge badge-success">' . self::STATE_COMPLETED_LABEL . '</span>',
            default => '<span class="badge badge-light">Sconosciuto</span>',
        };
    }

    public function isEditable()
    {
        return $this->state !== self::STATE_COMPLETED;
    }

    public function isMapEditable()
    {
        return $this->state === self::STATE_GENERATED;
    }

    public function canGenerateImages()
    {
        return $this->state === self::STATE_CREATED && !$this->original_image;
    }

    public function canComplete()
    {
        return $this->state === self::STATE_GENERATED;
    }

}
