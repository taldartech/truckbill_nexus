<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Rules\IndianMobileNumber;

/**
 * Converts stored contact numbers to the international digits Meta expects.
 */
final class WhatsAppPhoneNumber
{
    /**
     * Indian mobiles may be stored without a country code. Any other country must
     * be written with a leading + or 00 so a local number is never misdirected.
     */
    public static function normalize(?string $value): ?string
    {
        $trimmed = trim((string) $value);
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        $isInternational = str_starts_with($trimmed, '+');

        if (! $isInternational && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $isInternational = true;
        }

        if (! $isInternational && strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        $nationalNumber = IndianMobileNumber::normalizeExternal($digits);
        if (IndianMobileNumber::isValid($nationalNumber) && (! $isInternational || strlen($digits) === 12)) {
            return '91'.$nationalNumber;
        }

        if (! $isInternational || str_starts_with($digits, '91')) {
            return null;
        }

        return preg_match('/^[1-9]\d{7,14}$/', $digits) === 1 ? $digits : null;
    }

    public static function hash(string $normalized): string
    {
        return hash_hmac('sha256', $normalized, (string) config('app.key'));
    }

    public static function display(string $normalized): string
    {
        return str_starts_with($normalized, '91') && strlen($normalized) === 12
            ? '+91 '.substr($normalized, 2, 5).' '.substr($normalized, 7)
            : '+'.$normalized;
    }

    public static function mask(?string $value): string
    {
        $digits = preg_replace('/\D+/', '', (string) $value) ?? '';
        if (strlen($digits) < 6) {
            return '—';
        }

        return '+'.substr($digits, 0, 2).str_repeat('•', strlen($digits) - 6).substr($digits, -4);
    }

    /**
     * Hide phone-like digit runs in provider text before it is stored or logged.
     */
    public static function redact(string $text): string
    {
        return preg_replace('/\+?\d[\d\s-]{7,}\d/', '[number hidden]', $text) ?? '';
    }
}
