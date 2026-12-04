<?php

namespace App\Domains\Numbering\Enums;

enum DocumentNumberType: string
{
    case Enquiry = 'enquiry';
    case LorryReceipt = 'lorry_receipt';
    case TripInvoice = 'trip_invoice';
    case LorryHire = 'lorry_hire';
    case BrokerVoucher = 'broker_voucher';
    case BrokerInvoice = 'broker_invoice';
    case BrokerCustomerReceipt = 'broker_customer_receipt';
    case LinkedBiltyGroup = 'linked_bilty_group';
    case PartloadChallan = 'partload_challan';
    case PartloadMainChallan = 'partload_main_challan';
    case PartloadInward = 'partload_inward';
    case PartloadDeliveryReceipt = 'partload_delivery_receipt';
    case PartloadInvoice = 'partload_invoice';
    case TyreAsset = 'tyre_asset';
    case BatteryAsset = 'battery_asset';
    case JobCard = 'job_card';
    case InventoryPurchase = 'inventory_purchase';
    case PurchaseReturn = 'purchase_return';
    case StockTransfer = 'stock_transfer';
    case StockAdjustment = 'stock_adjustment';
    case VehicleMaintenance = 'vehicle_maintenance';
    case VehicleBreakdown = 'vehicle_breakdown';
}
