<?php

declare(strict_types=1);

use App\Domains\Print\Enums\PrintDocumentType;

/**
 * Authoritative print template registry (system defaults).
 *
 * @return array<string, array{
 *     label: string,
 *     description: string,
 *     default: string,
 *     branch_overridable: bool,
 *     templates: list<array{
 *         key: string,
 *         name: string,
 *         description: string,
 *         inertia_page: string,
 *         layout_variant: string|null,
 *         preview_tone: string
 *     }>
 * }>
 */
return [
    'documents' => [
        PrintDocumentType::Bilty->value => [
            'label' => 'Bilty / Lorry Receipt',
            'description' => 'Consignment note and partload bilty layouts.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Standard bilty',
                    'description' => 'Full consignment details with freight presentation rules.',
                    'inertia_page' => 'branch/lorry-receipts/print',
                    'layout_variant' => null,
                    'preview_tone' => 'sky',
                ],
                [
                    'key' => 'compact',
                    'name' => 'Compact bilty',
                    'description' => 'Condensed copy blocks for multi-copy printing.',
                    'inertia_page' => 'branch/lorry-receipts/print',
                    'layout_variant' => 'compact',
                    'preview_tone' => 'slate',
                ],
                [
                    'key' => 'legacy_modern_a',
                    'name' => 'Legacy Modern A',
                    'description' => 'Broker Legacy lr-copy-modern-a green ribbon layout.',
                    'inertia_page' => 'branch/lorry-receipts/print',
                    'layout_variant' => 'legacy_modern_a',
                    'preview_tone' => 'emerald',
                ],
                [
                    'key' => 'legacy_modern_c',
                    'name' => 'Legacy Modern C',
                    'description' => 'Broker Legacy lr-copy-modern-c bordered layout.',
                    'inertia_page' => 'branch/lorry-receipts/print',
                    'layout_variant' => 'legacy_modern_c',
                    'preview_tone' => 'teal',
                ],
                [
                    'key' => 'partload',
                    'name' => 'Partload bilty shell',
                    'description' => 'Partload module print wrapper around the unified LR layout.',
                    'inertia_page' => 'partload/bilties/print',
                    'layout_variant' => 'legacy_partload',
                    'preview_tone' => 'sky',
                ],
            ],
        ],
        PrintDocumentType::LorryHire->value => [
            'label' => 'Lorry hire',
            'description' => 'Broker lorry hire agreement and hire note.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Standard hire',
                    'description' => 'Default broker lorry hire print layout.',
                    'inertia_page' => 'broker/lorry-hires/print',
                    'layout_variant' => null,
                    'preview_tone' => 'amber',
                ],
                [
                    'key' => 'detailed',
                    'name' => 'Detailed hire',
                    'description' => 'Expanded hire terms and charge breakdown.',
                    'inertia_page' => 'broker/lorry-hires/print',
                    'layout_variant' => 'detailed',
                    'preview_tone' => 'orange',
                ],
            ],
        ],
        PrintDocumentType::VoucherPayment->value => [
            'label' => 'Voucher payment',
            'description' => 'Transporter voucher settlement print.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Standard voucher',
                    'description' => 'Default transporter voucher layout.',
                    'inertia_page' => 'broker/vouchers/print',
                    'layout_variant' => null,
                    'preview_tone' => 'violet',
                ],
                [
                    'key' => 'with_memo',
                    'name' => 'Voucher with memo',
                    'description' => 'Voucher print with linked memo references highlighted.',
                    'inertia_page' => 'broker/vouchers/print',
                    'layout_variant' => 'memo',
                    'preview_tone' => 'purple',
                ],
            ],
        ],
        PrintDocumentType::MemoPod->value => [
            'label' => 'Memo / POD',
            'description' => 'Proof of delivery and hire memo layouts.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Standard memo',
                    'description' => 'Broker hire memo print.',
                    'inertia_page' => 'broker/lorry-hires/print',
                    'layout_variant' => 'memo',
                    'preview_tone' => 'teal',
                ],
                [
                    'key' => 'pod',
                    'name' => 'POD emphasis',
                    'description' => 'Memo layout emphasising proof-of-delivery fields.',
                    'inertia_page' => 'broker/lorry-hires/print',
                    'layout_variant' => 'pod',
                    'preview_tone' => 'cyan',
                ],
            ],
        ],
        PrintDocumentType::CustomerInvoice->value => [
            'label' => 'Customer invoice',
            'description' => 'Broker and unified customer tax invoices.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Standard invoice',
                    'description' => 'Default customer invoice layout.',
                    'inertia_page' => 'broker/invoices/print',
                    'layout_variant' => null,
                    'preview_tone' => 'emerald',
                ],
                [
                    'key' => 'partload',
                    'name' => 'Partload invoice',
                    'description' => 'Partload customer invoice layout.',
                    'inertia_page' => 'branch/partload/invoices/print',
                    'layout_variant' => 'legacy_partload',
                    'preview_tone' => 'green',
                ],
            ],
        ],
        PrintDocumentType::PaymentReceipt->value => [
            'label' => 'Payment receipt',
            'description' => 'Customer payment acknowledgement receipts.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Standard receipt',
                    'description' => 'Trip invoice receipt layout.',
                    'inertia_page' => 'branch/trip-invoices/print',
                    'layout_variant' => 'receipt',
                    'preview_tone' => 'lime',
                ],
                [
                    'key' => 'delivery',
                    'name' => 'Delivery receipt',
                    'description' => 'Partload delivery receipt acknowledgement.',
                    'inertia_page' => 'partload/delivery-receipts/print',
                    'layout_variant' => null,
                    'preview_tone' => 'green',
                ],
            ],
        ],
        PrintDocumentType::Challan->value => [
            'label' => 'Challan',
            'description' => 'Partload outward challan.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Standard challan',
                    'description' => 'Default partload challan.',
                    'inertia_page' => 'partload/challans/print',
                    'layout_variant' => 'legacy_partload',
                    'preview_tone' => 'rose',
                ],
                [
                    'key' => 'summary',
                    'name' => 'Summary challan',
                    'description' => 'Totals-first challan for gate copies.',
                    'inertia_page' => 'partload/challans/print',
                    'layout_variant' => 'summary',
                    'preview_tone' => 'pink',
                ],
            ],
        ],
        PrintDocumentType::MainChallan->value => [
            'label' => 'Main challan',
            'description' => 'Partload main challan consolidation.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Standard main challan',
                    'description' => 'Default main challan layout.',
                    'inertia_page' => 'partload/main-challans/print',
                    'layout_variant' => 'legacy_partload',
                    'preview_tone' => 'fuchsia',
                ],
                [
                    'key' => 'manifest',
                    'name' => 'Manifest style',
                    'description' => 'Wide manifest table for hub operations.',
                    'inertia_page' => 'partload/main-challans/print',
                    'layout_variant' => 'manifest',
                    'preview_tone' => 'purple',
                ],
            ],
        ],
        PrintDocumentType::DeliveryReceipt->value => [
            'label' => 'Delivery receipt',
            'description' => 'Branch delivery acknowledgement.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Standard delivery receipt',
                    'description' => 'Default delivery receipt layout.',
                    'inertia_page' => 'partload/delivery-receipts/print',
                    'layout_variant' => 'legacy_partload',
                    'preview_tone' => 'cyan',
                ],
                [
                    'key' => 'signature',
                    'name' => 'Signature block',
                    'description' => 'Enlarged consignee signature block.',
                    'inertia_page' => 'partload/delivery-receipts/print',
                    'layout_variant' => 'signature',
                    'preview_tone' => 'blue',
                ],
            ],
        ],
        PrintDocumentType::DriverSettlement->value => [
            'label' => 'Driver settlement',
            'description' => 'OwnFleet driver settlement statement.',
            'default' => 'standard',
            'branch_overridable' => false,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Settlement statement',
                    'description' => 'Driver earnings and deductions statement.',
                    'inertia_page' => 'branch/trips/driver-settlement-print',
                    'layout_variant' => null,
                    'preview_tone' => 'indigo',
                ],
                [
                    'key' => 'detailed',
                    'name' => 'Detailed settlement',
                    'description' => 'Line-level advances and UTR references.',
                    'inertia_page' => 'branch/trips/driver-settlement-print',
                    'layout_variant' => 'detailed',
                    'preview_tone' => 'violet',
                ],
            ],
        ],
        PrintDocumentType::AccountingVoucher->value => [
            'label' => 'Accounting voucher',
            'description' => 'Posted accounting voucher print/PDF.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Ledger voucher',
                    'description' => 'Standard double-entry voucher layout.',
                    'inertia_page' => 'accounting/vouchers/show',
                    'layout_variant' => 'print',
                    'preview_tone' => 'stone',
                ],
                [
                    'key' => 'compact',
                    'name' => 'Compact voucher',
                    'description' => 'Condensed voucher for attachments.',
                    'inertia_page' => 'accounting/vouchers/show',
                    'layout_variant' => 'print_compact',
                    'preview_tone' => 'zinc',
                ],
            ],
        ],
        PrintDocumentType::TripInvoice->value => [
            'label' => 'Trip invoice',
            'description' => 'OwnFleet trip customer invoice.',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Standard trip invoice',
                    'description' => 'Default OwnFleet trip invoice.',
                    'inertia_page' => 'branch/trip-invoices/print',
                    'layout_variant' => null,
                    'preview_tone' => 'emerald',
                ],
                [
                    'key' => 'gst',
                    'name' => 'GST summary',
                    'description' => 'Trip invoice with prominent GST breakup.',
                    'inertia_page' => 'branch/trip-invoices/print',
                    'layout_variant' => 'gst',
                    'preview_tone' => 'teal',
                ],
            ],
        ],
        PrintDocumentType::LoadingReport->value => [
            'label' => 'Loading report',
            'description' => 'Partload loading report (on-the-fly).',
            'default' => 'standard',
            'branch_overridable' => true,
            'templates' => [
                [
                    'key' => 'standard',
                    'name' => 'Grouped by destination',
                    'description' => 'Default loading report grouping.',
                    'inertia_page' => 'partload/loading-reports/print',
                    'layout_variant' => 'legacy_partload',
                    'preview_tone' => 'amber',
                ],
                [
                    'key' => 'truck',
                    'name' => 'Grouped by truck',
                    'description' => 'Truck-first grouping for yard copies.',
                    'inertia_page' => 'partload/loading-reports/print',
                    'layout_variant' => 'truck',
                    'preview_tone' => 'yellow',
                ],
            ],
        ],
    ],
];
