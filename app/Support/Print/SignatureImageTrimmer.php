<?php

declare(strict_types=1);

namespace App\Support\Print;

use GdImage;

final class SignatureImageTrimmer
{
    private const int BLANK_ALPHA = 112;

    private const int NEAR_WHITE = 245;

    private const int PADDING = 2;

    public static function trim(string $bytes): string
    {
        if ($bytes === '' || ! function_exists('imagecreatefromstring')) {
            return $bytes;
        }

        $source = @imagecreatefromstring($bytes);
        if (! $source instanceof GdImage) {
            return $bytes;
        }

        if (! imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }

        imagealphablending($source, false);
        imagesavealpha($source, true);

        $width = imagesx($source);
        $height = imagesy($source);
        $bounds = self::inkBounds($source, $width, $height);
        if ($bounds === null) {
            return $bytes;
        }

        [$minX, $minY, $maxX, $maxY] = $bounds;
        $minX = max(0, $minX - self::PADDING);
        $minY = max(0, $minY - self::PADDING);
        $maxX = min($width - 1, $maxX + self::PADDING);
        $maxY = min($height - 1, $maxY + self::PADDING);

        $cropWidth = $maxX - $minX + 1;
        $cropHeight = $maxY - $minY + 1;
        if ($cropWidth === $width && $cropHeight === $height) {
            return $bytes;
        }

        $cropped = imagecrop($source, [
            'x' => $minX,
            'y' => $minY,
            'width' => $cropWidth,
            'height' => $cropHeight,
        ]);
        if (! $cropped instanceof GdImage) {
            return $bytes;
        }

        imagealphablending($cropped, false);
        imagesavealpha($cropped, true);

        ob_start();
        imagepng($cropped);
        $png = ob_get_clean();

        return is_string($png) && $png !== '' ? $png : $bytes;
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    private static function inkBounds(GdImage $image, int $width, int $height): ?array
    {
        $minX = $width;
        $minY = $height;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgba = imagecolorat($image, $x, $y);
                if ($rgba === false || self::isBlank($rgba)) {
                    continue;
                }

                $minX = min($minX, $x);
                $minY = min($minY, $y);
                $maxX = max($maxX, $x);
                $maxY = max($maxY, $y);
            }
        }

        if ($maxX < 0) {
            return null;
        }

        return [$minX, $minY, $maxX, $maxY];
    }

    private static function isBlank(int $rgba): bool
    {
        $alpha = ($rgba >> 24) & 0x7F;
        if ($alpha >= self::BLANK_ALPHA) {
            return true;
        }

        $red = ($rgba >> 16) & 0xFF;
        $green = ($rgba >> 8) & 0xFF;
        $blue = $rgba & 0xFF;

        return $alpha < 16
            && $red >= self::NEAR_WHITE
            && $green >= self::NEAR_WHITE
            && $blue >= self::NEAR_WHITE;
    }
}
