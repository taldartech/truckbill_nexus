<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum StockTransactionType: string
{
    case OpeningStock = 'opening_stock';
    case PurchaseReceipt = 'purchase_receipt';
    case PurchaseReturn = 'purchase_return';
    case JobCardIssue = 'job_card_issue';
    case JobCardReturn = 'job_card_return';
    case DirectMaintenanceIssue = 'direct_maintenance_issue';
    case StoreTransferOut = 'store_transfer_out';
    case StoreTransferIn = 'store_transfer_in';
    case StockAdjustmentIncrease = 'stock_adjustment_increase';
    case StockAdjustmentDecrease = 'stock_adjustment_decrease';
    case AssetInstallation = 'asset_installation';
    case AssetRemoval = 'asset_removal';
    case Scrap = 'scrap';
    case Disposal = 'disposal';
    case Reversal = 'reversal';

    public function label(): string
    {
        return match ($this) {
            self::OpeningStock => 'Opening Stock',
            self::PurchaseReceipt => 'Purchase Receipt',
            self::PurchaseReturn => 'Purchase Return',
            self::JobCardIssue => 'Job Card Issue',
            self::JobCardReturn => 'Job Card Return',
            self::DirectMaintenanceIssue => 'Direct Maintenance Issue',
            self::StoreTransferOut => 'Store Transfer Out',
            self::StoreTransferIn => 'Store Transfer In',
            self::StockAdjustmentIncrease => 'Stock Adjustment (+)',
            self::StockAdjustmentDecrease => 'Stock Adjustment (-)',
            self::AssetInstallation => 'Asset Installation',
            self::AssetRemoval => 'Asset Removal / Return',
            self::Scrap => 'Scrap',
            self::Disposal => 'Disposal',
            self::Reversal => 'Reversal',
        };
    }

    public function isInbound(): bool
    {
        return match ($this) {
            self::OpeningStock,
            self::PurchaseReceipt,
            self::JobCardReturn,
            self::StoreTransferIn,
            self::StockAdjustmentIncrease,
            self::AssetRemoval => true,
            default => false,
        };
    }
}
