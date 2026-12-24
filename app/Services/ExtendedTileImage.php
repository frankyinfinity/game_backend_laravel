<?php

namespace App\Services;

/**
 * Genera la variante "extended" di un'immagine tile: copia dell'originale
 * con una griglia nera diagonale (linee / e \) sovrapposta.
 */
class ExtendedTileImage
{
    /**
     * Applica la griglia diagonale nera a $sourcePath e salva in $destPath (PNG).
     * Ritorna true se l'operazione riesce.
     */
    public static function applyDiagonalGrid(string $sourcePath, string $destPath, int $step = 8): bool
    {
        $src = @imagecreatefrompng($sourcePath);
        if ($src === false) {
            return false;
        }

        $w = imagesx($src);
        $h = imagesy($src);

        $dst = imagecreatetruecolor($w, $h);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
        imagedestroy($src);

        imagealphablending($dst, true);
        $black = imagecolorallocate($dst, 0, 0, 0);

        // Diagonali / : y = x + c
        for ($c = -$h; $c <= $w; $c += $step) {
            imageline($dst, 0, $c, $w, $c + $w, $black);
        }
        // Diagonali \ : y = -x + c
        for ($c = 0; $c <= $w + $h; $c += $step) {
            imageline($dst, 0, $c, $w, $c - $w, $black);
        }

        $result = imagepng($dst, $destPath);
        imagedestroy($dst);

        return $result;
    }
}
