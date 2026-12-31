<?php

declare(strict_types=1);

use App\Support\Print\SignatureImageTrimmer;

test('trim returns the original bytes when the payload is empty or not an image', function (): void {
    expect(SignatureImageTrimmer::trim(''))->toBe('')
        ->and(SignatureImageTrimmer::trim('not-an-image'))->toBe('not-an-image');
});

test('trim leaves a fully blank signature image unchanged', function (): void {
    $bytes = signatureTrimmerPng(24, 24, withInk: false);

    expect(SignatureImageTrimmer::trim($bytes))->toBe($bytes);
});

test('trim crops transparent padding around signature ink', function (): void {
    $bytes = signatureTrimmerPng(40, 40, withInk: true);
    $trimmed = SignatureImageTrimmer::trim($bytes);

    $source = imagecreatefromstring($bytes);
    $cropped = imagecreatefromstring($trimmed);

    expect($source)->not->toBeFalse()
        ->and($cropped)->not->toBeFalse()
        ->and(imagesx($cropped))->toBeLessThan(imagesx($source))
        ->and(imagesy($cropped))->toBeLessThan(imagesy($source));
});

function signatureTrimmerPng(int $width, int $height, bool $withInk): string
{
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    $transparent = imagecolorallocatealpha($image, 255, 255, 255, 127);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $transparent);

    if ($withInk) {
        imagealphablending($image, true);
        $ink = imagecolorallocatealpha($image, 10, 10, 10, 0);
        imagefilledrectangle($image, 16, 16, 22, 22, $ink);
    }

    ob_start();
    imagepng($image);
    $bytes = ob_get_clean();

    return is_string($bytes) ? $bytes : '';
}
