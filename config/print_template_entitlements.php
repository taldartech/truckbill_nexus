<?php

declare(strict_types=1);

use App\Domains\Print\Enums\PrintDocumentType;

/**
 * Subscription visibility for owner print template configuration and resolution guards.
 *
 * Document values are module slugs (any active module grants visibility) or the sentinel `accounting`
 * for the Accounting add-on. Template overrides are keyed by document type then template key.
 *
 * @return array{
 *     documents: array<string, list<string>>,
 *     templates: array<string, array<string, list<string>>>
 * }
 */
return [
    'documents' => [
        PrintDocumentType::Bilty->value => ['broker', 'ownfleet', 'partload'],
        PrintDocumentType::BrokerBilty->value => ['broker'],
        PrintDocumentType::OwnfleetBilty->value => ['ownfleet'],
        PrintDocumentType::PartloadBilty->value => ['partload'],
        PrintDocumentType::LorryHire->value => ['broker'],
        PrintDocumentType::VoucherPayment->value => ['broker'],
        PrintDocumentType::MemoPod->value => ['broker'],
        PrintDocumentType::CustomerInvoice->value => ['broker', 'ownfleet', 'partload'],
        PrintDocumentType::PaymentReceipt->value => ['broker', 'ownfleet', 'partload'],
        PrintDocumentType::Challan->value => ['partload'],
        PrintDocumentType::MainChallan->value => ['partload'],
        PrintDocumentType::DeliveryReceipt->value => ['broker', 'ownfleet', 'partload'],
        PrintDocumentType::DriverSettlement->value => ['ownfleet'],
        PrintDocumentType::AccountingVoucher->value => ['accounting'],
        PrintDocumentType::TripInvoice->value => ['ownfleet'],
        PrintDocumentType::LoadingReport->value => ['partload'],
    ],
    'templates' => [
        PrintDocumentType::Bilty->value => [
            'partload' => ['partload'],
            'legacy_modern_a' => ['broker'],
            'legacy_modern_c' => ['broker'],
        ],
        PrintDocumentType::CustomerInvoice->value => [
            'partload' => ['partload'],
            'broker_classic' => ['broker', 'ownfleet', 'partload'],
        ],
        PrintDocumentType::PaymentReceipt->value => [
            'delivery' => ['partload'],
        ],
        PrintDocumentType::DeliveryReceipt->value => [
            'partload_delivery_receipt' => ['partload'],
        ],
    ],
];
