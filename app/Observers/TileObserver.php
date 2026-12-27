<?php

namespace App\Observers;

use App\Models\Tile;
use App\Models\FamilyTile;
use App\Services\ExtendedTileImage;
use Illuminate\Support\Facades\Storage;

class TileObserver
{
    /**
     * Handle the Tile "created" event.
     */
    public function created(Tile $tile): void
    {
        $this->setTypeFromFamily($tile);
    }

    /**
     * Handle the Tile "updated" event.
     */
    public function updated(Tile $tile): void
    {
        if ($tile->wasChanged('family_tile_id')) {
            $this->setTypeFromFamily($tile);
        }

        // Quando un tile passa da created a completed, il tile originale resta
        // invariato e viene creato un duplicato in stato 'extended' con
        // l'immagine originale + griglia diagonale nera (extended_{id}.png).
        if ($tile->wasChanged('state')
            && $tile->state === Tile::STATE_COMPLETED
            && $tile->getOriginal('state') === Tile::STATE_CREATED) {
            $this->createExtendedCopy($tile);
        }
    }

    /**
     * Handle the Tile "deleted" event.
     */
    public function deleted(Tile $tile): void
    {
        //
    }

    /**
     * Handle the Tile "restored" event.
     */
    public function restored(Tile $tile): void
    {
        //
    }

    /**
     * Handle the Tile "force deleted" event.
     */
    public function forceDeleted(Tile $tile): void
    {
        //
    }

    private function createExtendedCopy(Tile $tile): void
    {
        $imageName = 'extended_' . $tile->id . '.png';

        // Evita duplicati (es. re-save o re-completamento)
        if (Tile::query()->where('image', $imageName)->exists()) {
            return;
        }

        $sourceName = $tile->image ?: ($tile->id . '.png');
        $sourcePath = null;
        if (Storage::disk('tile')->exists($sourceName)) {
            $sourcePath = Storage::disk('tile')->path($sourceName);
        } elseif (Storage::disk('public')->exists('tiles/' . $sourceName)) {
            $sourcePath = Storage::disk('public')->path('tiles/' . $sourceName);
        }

        // Senza immagine originale non c'e' nulla da estendere
        if ($sourcePath === null) {
            return;
        }

        $tmpDest = tempnam(sys_get_temp_dir(), 'ext_tile_') . '.png';
        if (!ExtendedTileImage::applyDiagonalGrid($sourcePath, $tmpDest)) {
            @unlink($tmpDest);
            return;
        }

        $imageContent = file_get_contents($tmpDest);
        @unlink($tmpDest);

        Storage::disk('tile')->put($imageName, $imageContent);
        Storage::disk('public')->put('tiles/' . $imageName, $imageContent);

        Tile::query()->create([
            'name' => $tile->name,
            'family_tile_id' => $tile->family_tile_id,
            'color' => $tile->color,
            'type' => $tile->type,
            'state' => Tile::STATE_EXTENDED,
            'image' => $imageName,
            'tile_id' => $tile->id,
        ]);
    }

    private function setTypeFromFamily(Tile $tile): void
    {
        if ($tile->family_tile_id) {
            $family = FamilyTile::find($tile->family_tile_id);
            if ($family) {
                $tile->updateQuietly(['type' => $family->type]);
            }
        }
    }
}
