<?php

declare(strict_types=1);

namespace App\Domains\Master\Catalogue;

use Illuminate\Validation\ValidationException;

/**
 * Optional Goods Type HSN. Stored as a digit string so leading zeros survive.
 */
final class HsnCode
{
    public const MAX_LENGTH = 16;

    public static function normalize(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $code = trim((string) $value);
        if ($code === '') {
            return null;
        }

        if (! preg_match('/^[0-9]{2,'.self::MAX_LENGTH.'}$/', $code)) {
            throw ValidationException::withMessages([
                'hsn_code' => 'HSN Code must be 2 to '.self::MAX_LENGTH.' digits.',
            ]);
        }

        return $code;
    }

    /**
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['nullable', 'string', 'max:'.self::MAX_LENGTH, 'regex:/^[0-9]{2,'.self::MAX_LENGTH.'}$/'];
    }
}
