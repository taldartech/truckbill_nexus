<?php

declare(strict_types=1);

namespace App\Domains\Print;

/**
 * Official TruckBill print branding assets for customer-facing documents.
 */
final class TruckBillPrintBrand
{
    public static function logoPath(): string
    {
        return public_path('brand/truckbill-logo.png');
    }

    public static function logoPngBytes(): ?string
    {
        $path = self::logoPath();
        if (! is_file($path)) {
            return null;
        }

        $bytes = @file_get_contents($path);

        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    public static function logoDataUri(): ?string
    {
        $bytes = self::logoPngBytes();
        if ($bytes === null) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($bytes);
    }
}
