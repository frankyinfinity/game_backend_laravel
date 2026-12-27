<?php

namespace App\Jobs;

use App\Models\Region;
use App\Models\Tile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;

class GenerateRegionImagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public Region $region
    ) {
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);

        $region = $this->region->fresh();
        if (!$region) {
            return;
        }

        // Load map data
        $map = [];
        if ($region->filename !== null && Storage::disk('regions')->exists($region->id . '/' . $region->filename)) {
            $jsonContent = Storage::disk('regions')->get($region->id . '/' . $region->filename);
            $map = json_decode($jsonContent, true);
        }

        // If no map exists, create a default map with all positions as default tile
        if (empty($map)) {
            $defaultTileId = $region->climate->defaultTile->id ?? null;
            if (!$defaultTileId) {
                return; // No default tile
            }
            $width = $region->width;
            $height = $region->height;
            $map = [];
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $map[$y][$x] = $defaultTileId;
                }
            }
            // Save the default map
            $filename = 'map_' . time() . '.json';
            $jsonData = json_encode($map, JSON_PRETTY_PRINT);
            Storage::disk('regions')->put($region->id . '/' . $filename, $jsonData);
            $region->filename = $filename;
            $region->save();
        }

        $width = $region->width;
        $height = $region->height;
        $tileSize = \App\Helper\Helper::TILE_SIZE;

        // Lookup normalizzato: supporta sia il formato 2D map[y][x] sia gli oggetti {i,j,tile}
        $tileAt = [];
        foreach (Region::normalizeMap($map) as $e) {
            if (!empty($e['tile_id'])) {
                $tileAt[$e['i'] . '_' . $e['j']] = $e['tile_id'];
            }
        }

        // Create canvas using Intervention Image v4
        $manager = ImageManager::usingDriver(Driver::class);
        $canvas = $manager->createImage($width * $tileSize, $height * $tileSize);

        // Layer 1: tile default del climate su TUTTA la griglia, cosi' le aree
        // trasparenti dei tile non restano vuote (stessa regola del map_detail).
        $defaultTile = $region->climate->defaultTile ?? null;
        if ($defaultTile) {
            $defaultName = $defaultTile->image ?: ($defaultTile->id . '.png');
            $defaultPath = null;
            if (Storage::disk('tile')->exists($defaultName)) {
                $defaultPath = Storage::disk('tile')->path($defaultName);
            } elseif (Storage::disk('public')->exists('tiles/' . $defaultName)) {
                $defaultPath = Storage::disk('public')->path('tiles/' . $defaultName);
            }
            if ($defaultPath) {
                $defaultImg = $manager->decode($defaultPath);
                $defaultImg->resize($tileSize, $tileSize);
                for ($y = 0; $y < $height; $y++) {
                    for ($x = 0; $x < $width; $x++) {
                        $canvas->insert($defaultImg, $x * $tileSize, $y * $tileSize, 'top-left');
                    }
                }
            }
        }

        // For each position in map
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $tileId = $tileAt[$y . '_' . $x] ?? null;
                if ($tileId) {
                    $tile = Tile::query()->where('state', Tile::STATE_COMPLETED)->find($tileId);
                    if ($tile && Storage::disk('tile')->exists($tile->id . '.png')) {
                        $tileImagePath = Storage::disk('tile')->path($tile->id . '.png');
                        $tileImage = $manager->decode($tileImagePath);
                        // Resize the tile to fill the grid slot exactly and avoid borders/gaps
                        $tileImage->resize($tileSize, $tileSize);
                        $canvas->insert($tileImage, $x * $tileSize, $y * $tileSize, 'top-left');
                    }
                }
            }
        }

        // Generate unique id
        $uid = time() . '_' . $region->id;

        $originalFilename = 'original_' . $uid . '.png';
        $modifiedFilename = 'modified_' . $uid . '.png';

        // Make sure the directory exists before saving
        if (!Storage::disk('map_tile')->exists((string) $region->id)) {
            Storage::disk('map_tile')->makeDirectory((string) $region->id);
        }

        // Save original_uid.png
        $canvas->save(Storage::disk('map_tile')->path($region->id . '/' . $originalFilename));

        // Save modified_uid.png (identical for now)
        $canvas->save(Storage::disk('map_tile')->path($region->id . '/' . $modifiedFilename));

        // Appiattisce l'alpha su bianco: aree non coperte non devono apparire nere sulla griglia
        \App\Helper\Helper::flattenTransparentPng(Storage::disk('map_tile')->path($region->id . '/' . $originalFilename));
        \App\Helper\Helper::flattenTransparentPng(Storage::disk('map_tile')->path($region->id . '/' . $modifiedFilename));

        // Update region with filenames and set state to STATE_GENERATED
        $region->update([
            'original_image' => $originalFilename,
            'modified_image' => $modifiedFilename,
            'state' => Region::STATE_GENERATED,
        ]);
    }
}
