<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum PurchaseReturnSettlementType: string
{
    case VendorCredit = 'vendor_credit';
    case CashRefund = 'cash_refund';
    case BankRefund = 'bank_refund';

    public function label(): string
    {
        return match ($this) {
            self::VendorCredit => 'Vendor Credit Note (Adjust Payable)',
            self::CashRefund => 'Cash Refund Received',
            self::BankRefund => 'Bank Refund Received',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(
            static fn (self $case): array => ['value' => $case->value, 'label' => $case->label()],
            self::cases(),
        );
    }
}
