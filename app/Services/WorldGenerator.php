<?php

namespace App\Services;

/**
 * Generatore di mondo casuale basato su rumore di Perlin (fBm).
 * Produce una mappa di elevazione 2D normalizzata 0..1.
 */
class WorldGenerator
{
    private array $perm = [];

    public function __construct(int $seed = 0)
    {
        $p = range(0, 255);
        mt_srand($seed ?: random_int(1, PHP_INT_MAX));
        for ($i = 255; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$p[$i], $p[$j]] = [$p[$j], $p[$i]];
        }
        $this->perm = array_merge($p, $p);
    }

    private function fade(float $t): float
    {
        return $t * $t * $t * ($t * ($t * 6 - 15) + 10);
    }

    private function lerp(float $a, float $b, float $t): float
    {
        return $a + $t * ($b - $a);
    }

    private function grad(int $hash, float $x, float $y): float
    {
        $h = $hash & 7;
        $u = $h < 4 ? $x : $y;
        $v = $h < 4 ? $y : $x;
        return (($h & 1) === 0 ? $u : -$u) + (($h & 2) === 0 ? $v : -$v);
    }

    /**
     * Rumore di Perlin 2D in [-1, 1].
     */
    public function noise(float $x, float $y): float
    {
        $X = (int) floor($x) & 255;
        $Y = (int) floor($y) & 255;
        $x -= floor($x);
        $y -= floor($y);

        $u = $this->fade($x);
        $v = $this->fade($y);

        $A = $this->perm[$X] + $Y;
        $AA = $this->perm[$A];
        $AB = $this->perm[$A + 1];
        $B = $this->perm[$X + 1] + $Y;
        $BA = $this->perm[$B];
        $BB = $this->perm[$B + 1];

        return $this->lerp(
            $this->lerp($this->grad($this->perm[$AA], $x, $y), $this->grad($this->perm[$BA], $x - 1, $y), $u),
            $this->lerp($this->grad($this->perm[$AB], $x, $y - 1), $this->grad($this->perm[$BB], $x - 1, $y - 1), $u),
            $v
        );
    }

    /**
     * fBm: somma di ottave di Perlin. Ritorna valore in [0, 1].
     */
    public function fbm(float $x, float $y, int $octaves = 5, float $lacunarity = 2.0, float $gain = 0.5): float
    {
        $sum = 0.0;
        $amp = 1.0;
        $freq = 1.0;
        $norm = 0.0;
        for ($i = 0; $i < $octaves; $i++) {
            $sum += $amp * $this->noise($x * $freq, $y * $freq);
            $norm += $amp;
            $amp *= $gain;
            $freq *= $lacunarity;
        }
        // noise in [-1,1] -> [0,1]
        return ($sum / $norm + 1.0) / 2.0;
    }

    /**
     * Genera una mappa di elevazione worldW x worldH in [0,1].
     * $scale: dimensione "caratteristica" del mondo (più piccolo = più dettagli).
     */
    public function elevationMap(int $worldW, int $worldH, float $scale = 8.0, int $octaves = 5): array
    {
        $map = [];
        for ($y = 0; $y < $worldH; $y++) {
            $row = [];
            for ($x = 0; $x < $worldW; $x++) {
                $nx = $x / $scale;
                $ny = $y / $scale;
                $row[] = $this->fbm($nx, $ny, $octaves);
            }
            $map[] = $row;
        }
        return $map;
    }

    /**
     * Campiona il rumore secondo l'algoritmo scelto.
     */
    private function sample(float $x, float $y, int $octaves, string $algorithm): float
    {
        if ($algorithm === 'ridged') {
            // Ridged multifractal: 1 - |2n-1| -> creste/frastagliato
            $n = $this->fbm($x, $y, $octaves);
            return 1.0 - abs(2.0 * $n - 1.0);
        }
        return $this->fbm($x, $y, $octaves);
    }

    /**
     * Genera la mappa di elevazione completa con tutti i parametri.
     * $params: algorithm, scale, octaves, warp_strength, sea_level, island_falloff
     */
    public function generateMap(int $worldW, int $worldH, array $params = []): array
    {
        $scale = (float) ($params['scale'] ?? 8.0);
        $octaves = (int) ($params['octaves'] ?? 5);
        $warp = (float) ($params['warp_strength'] ?? 6.0);
        $seaLevel = (float) ($params['sea_level'] ?? 0.0);
        $falloff = (float) ($params['island_falloff'] ?? 0.0);
        $algorithm = (string) ($params['algorithm'] ?? 'perlin');

        $map = [];
        $cx = $worldW / 2.0;
        $cy = $worldH / 2.0;
        $maxDist = sqrt($cx * $cx + $cy * $cy);
        if ($maxDist <= 0) {
            $maxDist = 1.0;
        }

        for ($y = 0; $y < $worldH; $y++) {
            $row = [];
            for ($x = 0; $x < $worldW; $x++) {
                $nx = $x / $scale;
                $ny = $y / $scale;

                // Dominio warp
                $qx = $this->fbm($nx * 0.5, $ny * 0.5, 3);
                $qy = $this->fbm($nx * 0.5 + 100.0, $ny * 0.5 + 100.0, 3);
                $wx = $nx + $warp * ($qx - 0.5);
                $wy = $ny + $warp * ($qy - 0.5);

                $e = $this->sample($wx, $wy, $octaves, $algorithm);

                // Island falloff: riduce l'elevazione verso i bordi
                if ($falloff > 0) {
                    $dist = sqrt(($x - $cx) * ($x - $cx) + ($y - $cy) * ($y - $cy)) / $maxDist;
                    $e *= (1.0 - $falloff * $dist);
                }

                // Sea level: rimappa [seaLevel,1] -> [0,1], sotto -> 0
                if ($seaLevel > 0) {
                    $e = ($e - $seaLevel) / max(0.0001, 1.0 - $seaLevel);
                    $e = max(0.0, min(1.0, $e));
                }

                $row[] = $e;
            }
            $map[] = $row;
        }
        return $map;
    }

    /**
     * Mappa di elevazione con dominio warp: distorce le coordinate di campionamento
     * con un campo di rumore a bassa frequenza, producendo coasts/isole piu' organiche.
     * $warpStrength: intensita' della distorsione (0 = disattivata).
     */
    public function elevationMapWarped(int $worldW, int $worldH, float $scale = 8.0, int $octaves = 5, float $warpStrength = 6.0): array
    {
        $map = [];
        for ($y = 0; $y < $worldH; $y++) {
            $row = [];
            for ($x = 0; $x < $worldW; $x++) {
                $nx = $x / $scale;
                $ny = $y / $scale;

                // Campo di warp a bassa frequenza
                $qx = $this->fbm($nx * 0.5, $ny * 0.5, 3);
                $qy = $this->fbm($nx * 0.5 + 100.0, $ny * 0.5 + 100.0, 3);

                // Coordinate distorte
                $wx = $nx + $warpStrength * ($qx - 0.5);
                $wy = $ny + $warpStrength * ($qy - 0.5);

                $row[] = $this->fbm($wx, $wy, $octaves);
            }
            $map[] = $row;
        }
        return $map;
    }
}
