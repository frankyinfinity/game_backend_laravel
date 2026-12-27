<?php

namespace App\Jobs;

use App\Models\Planet;
use App\Models\Region;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;

/**
 * Quando un pianeta raggiunge lo stato finale (COMPLETED), compone
 * un'unica immagine con tutte le sue regioni e la salva sul disk
 * 'planet_maps' come {planet_id}.png.
 */
class GeneratePlanetMapJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public Planet $planet
    ) {
    }

    public function handle(): void
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);

        $planet = $this->planet->fresh();
        if (!$planet) {
            return;
        }

        $regions = $planet->regions()
            ->whereIn('state', [Region::STATE_GENERATED, Region::STATE_COMPLETED])
            ->whereNotNull('modified_image')
            ->get();

        if ($regions->isEmpty()) {
            return;
        }

        $tileSize = \App\Helper\Helper::TILE_SIZE;
        $first = $regions->first();
        $regionPixelW = $first->width * $tileSize;
        $regionPixelH = $first->height * $tileSize;

        $gridW = (int) $planet->planet_region_width;
        $gridH = (int) $planet->planet_region_height;
        if ($gridW <= 0 || $gridH <= 0) {
            return;
        }

        $manager = ImageManager::usingDriver(Driver::class);
        $canvas = $manager->createImage($gridW * $regionPixelW, $gridH * $regionPixelH);

        // Layer 1: tile default del climate del pianeta su TUTTA la mappa,
        // cosi' le aree non coperte dalle regioni non restano vuote.
        $defaultTile = $planet->climate->defaultTile ?? null;
        if ($defaultTile) {
            $tileSizePx = $tileSize;
            $defaultName = $defaultTile->image ?: ($defaultTile->id . '.png');
            $defaultPath = null;
            if (Storage::disk('tile')->exists($defaultName)) {
                $defaultPath = Storage::disk('tile')->path($defaultName);
            } elseif (Storage::disk('public')->exists('tiles/' . $defaultName)) {
                $defaultPath = Storage::disk('public')->path('tiles/' . $defaultName);
            }
            if ($defaultPath) {
                $defaultImg = $manager->decode($defaultPath);
                $defaultImg->resize($tileSizePx, $tileSizePx);
                $mapW = $gridW * $regionPixelW;
                $mapH = $gridH * $regionPixelH;
                for ($y = 0; $y < $mapH; $y += $tileSizePx) {
                    for ($x = 0; $x < $mapW; $x += $tileSizePx) {
                        $canvas->insert($defaultImg, $x, $y, 'top-left');
                    }
                }
            }
        }

        foreach ($regions as $region) {
            $path = Storage::disk('map_tile')->path($region->id . '/' . $region->modified_image);
            if (!is_file($path)) {
                continue;
            }
            $img = $manager->decode($path);
            $img->resize($regionPixelW, $regionPixelH);
            $canvas->insert(
                $img,
                $region->pos_x * $regionPixelW,
                $region->pos_y * $regionPixelH,
                'top-left'
            );
        }

        // Limita a 4096px sul lato maggiore: le texture GPU hanno un limite
        // massimo, oltre la mappa risulta nera nel frontend (PIXI).
        $fullW = $gridW * $regionPixelW;
        $fullH = $gridH * $regionPixelH;
        $maxDim = max($fullW, $fullH);
        if ($maxDim > 4096) {
            $scale = 4096 / $maxDim;
            $canvas->resize((int) round($fullW * $scale), (int) round($fullH * $scale));
        }

        $path = Storage::disk('planet_maps')->path($planet->id . '.png');
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        $canvas->save($path);

        // Appiattisce l'alpha su bianco (aree non coperte non devono apparire nere)
        \App\Helper\Helper::flattenTransparentPng($path);
    }
}
