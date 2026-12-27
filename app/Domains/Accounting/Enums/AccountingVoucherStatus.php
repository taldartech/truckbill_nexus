<?php

namespace App\Domains\Accounting\Enums;

enum AccountingVoucherStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Reversed = 'reversed';

    /**
     * Reversal posts an offsetting journal and marks the original reversed.
     * Balances must keep both entries so the pair nets to zero.
     *
     * @return list<string>
     */
    public static function balanceAffectingValues(): array
    {
        return [
            self::Posted->value,
            self::Reversed->value,
        ];
    }
}
