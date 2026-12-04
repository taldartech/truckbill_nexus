<?php

declare(strict_types=1);

namespace App\Domains\Print\Enums;

enum PrintDocumentType: string
{
    case Bilty = 'bilty';
    case LorryHire = 'lorry_hire';
    case VoucherPayment = 'voucher_payment';
    case MemoPod = 'memo_pod';
    case CustomerInvoice = 'customer_invoice';
    case PaymentReceipt = 'payment_receipt';
    case Challan = 'challan';
    case MainChallan = 'main_challan';
    case DeliveryReceipt = 'delivery_receipt';
    case DriverSettlement = 'driver_settlement';
    case AccountingVoucher = 'accounting_voucher';
    case TripInvoice = 'trip_invoice';
    case LoadingReport = 'loading_report';
    case JobCard = 'job_card';
    case JobCardTaskSheet = 'job_card_task_sheet';
    case SparePartsIssue = 'spare_parts_issue';
    case ServiceCompletion = 'service_completion';
    case InventoryPurchase = 'inventory_purchase';
    case StockTransfer = 'stock_transfer';
    case StockAdjustment = 'stock_adjustment';
    case VehicleAssetStatement = 'vehicle_asset_statement';
}
