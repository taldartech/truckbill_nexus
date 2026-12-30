<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Consignment\BiltyPrintConfig;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\CustomerInvoiceTaxFooting;
use App\Domains\OwnFleet\Driver\DriverAdvanceService;
use App\Domains\OwnFleet\Trip\OwnFleetBiltyGoodsDescription;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Billing\SubscriptionInvoiceDocumentService;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Support\DecimalMath;
use App\Domains\Tax\CustomerInvoiceGstPrintPolicy;
use App\Domains\Tax\CustomerTaxInvoicePresentation;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\BrokerDelivery;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadMainChallan;
use App\Models\SubscriptionInvoice;
use App\Models\TransporterVoucher;
use App\Models\Trip;
use App\Models\User;
use App\Support\Files\PrivateFileService;
use App\Support\Files\StoredFile;
use App\Support\Formatting\DisplayNumberFormatter;
use App\Support\Formatting\IndianAmountInWords;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Presentation\PostalAddressFormatter;
use Illuminate\Support\Facades\Storage;

/**
 * Single authoritative document data, permission, entitlement, snapshot, and template loader
 * shared across Browser PDF Downloads, Email attachments, and WhatsApp attachments.
 */
final class DocumentPrintDataProvider
{
    public function __construct(
        private readonly PrintTemplateResolver $resolver,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
        private readonly CustomerTaxInvoicePresentation $taxInvoicePresentation = new CustomerTaxInvoicePresentation,
        private readonly EffectiveGstConfigurationResolver $gstResolver = new EffectiveGstConfigurationResolver,
        private readonly CustomerInvoiceGstPrintPolicy $gstPrintPolicy = new CustomerInvoiceGstPrintPolicy,
        private readonly PrivateFileService $files = new PrivateFileService,
        private readonly LorryHireCalculationService $hireCalculations = new LorryHireCalculationService,
        private readonly InvoicePrintTerms $invoicePrintTerms = new InvoicePrintTerms,
    ) {}

    public function documentTypeForSubject(string $subjectType): ?PrintDocumentType
    {
        return match ($subjectType) {
            'lorry_receipt', 'bilty' => PrintDocumentType::BrokerBilty,
            'partload_bilty' => PrintDocumentType::PartloadBilty,
            'lorry_hire' => PrintDocumentType::LorryHire,
            'transporter_voucher' => PrintDocumentType::VoucherPayment,
            'broker_delivery', 'memo', 'memo_pod' => PrintDocumentType::MemoPod,
            'broker_invoice' => PrintDocumentType::CustomerInvoice,
            'payment_receipt',
            'broker_invoice_payment' => PrintDocumentType::PaymentReceipt,
            'driver_settlement', 'trip' => PrintDocumentType::DriverSettlement,
            'partload_challan' => PrintDocumentType::Challan,
            'partload_main_challan' => PrintDocumentType::MainChallan,
            'partload_delivery_receipt' => PrintDocumentType::DeliveryReceipt,
            'accounting_voucher' => PrintDocumentType::AccountingVoucher,
            'partload_loading_report', 'loading_report' => PrintDocumentType::LoadingReport,
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function build(
        Company $company,
        ?Branch $branch,
        string $subjectType,
        string $subjectId,
        ?User $actor = null,
        ?string $previewTemplateKey = null,
        bool $forceHideFreight = false,
        bool $allowInternalUnapprovedSubscription = false,
        ?bool $withFreight = null,
    ): array {
        if ($branch !== null && $branch->company_id !== $company->id) {
            throw new DocumentPrintException('unauthorized_branch', 'Branch does not belong to the specified company.');
        }

        if ($subjectType === 'subscription_invoice') {
            return $this->buildSubscriptionInvoice(
                $company,
                $subjectId,
                $actor,
                $allowInternalUnapprovedSubscription,
            );
        }

        if ($branch === null) {
            throw new DocumentPrintException('unauthorized_branch', 'Operational documents require a branch workspace.');
        }

        $suppressFreight = $forceHideFreight || $withFreight === false;
        $maySeeFreight = ! $suppressFreight && ($actor === null || $this->maySeeFreight($actor, $company, $branch));

        if (in_array($subjectType, ['lorry_receipt', 'bilty', 'partload_bilty'], true)) {
            return $this->buildLorryReceipt(
                $company,
                $branch,
                $subjectId,
                $actor,
                $maySeeFreight,
                $previewTemplateKey,
                requirePartload: $subjectType === 'partload_bilty',
                withFreight: $withFreight,
            );
        }

        return match ($subjectType) {
            'lorry_hire' => $this->buildLorryHire($company, $branch, $subjectId, $actor, $maySeeFreight, $previewTemplateKey),
            'transporter_voucher' => $this->buildTransporterVoucher($company, $branch, $subjectId, $actor, $maySeeFreight, $previewTemplateKey),
            'broker_delivery', 'memo', 'memo_pod' => $this->buildMemoPod($company, $branch, $subjectId, $actor, $maySeeFreight, $previewTemplateKey),
            'broker_invoice' => $this->buildBrokerInvoice($company, $branch, $subjectId, $actor, $maySeeFreight, $previewTemplateKey),
            'payment_receipt',
            'broker_invoice_payment' => $this->buildPaymentReceipt($company, $branch, $subjectType, $subjectId, $actor, $maySeeFreight, $previewTemplateKey),
            'driver_settlement', 'trip' => $this->buildDriverSettlement($company, $branch, $subjectId, $actor, $maySeeFreight, $previewTemplateKey),
            'partload_challan' => $this->buildPartloadChallan($company, $branch, $subjectId, $actor, $maySeeFreight, $previewTemplateKey),
            'partload_main_challan' => $this->buildPartloadMainChallan($company, $branch, $subjectId, $actor, $maySeeFreight, $previewTemplateKey),
            'partload_delivery_receipt' => $this->buildPartloadDeliveryReceipt($company, $branch, $subjectId, $actor, $maySeeFreight, $previewTemplateKey),
            'accounting_voucher' => $this->buildAccountingVoucher($company, $branch, $subjectId, $actor, $maySeeFreight, $previewTemplateKey),
            default => throw new DocumentPrintException('unsupported_document_type', "Unsupported print document subject [{$subjectType}]."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLorryReceipt(
        Company $company,
        Branch $branch,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
        bool $requirePartload,
        ?bool $withFreight = null,
    ): array {
        $lr = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->with([
                'goodsRows.goodsType',
                'goodsRows.packageType',
                'ewayBills',
                'additionalCharges',
                'consignor',
                'consignee',
                'billingCustomer',
                'fromStation',
                'toStation',
                'vehicle',
                'driver',
            ])
            ->find($subjectId);

        if ($lr === null) {
            throw new DocumentPrintException('subject_not_found', 'Lorry Receipt not found in this company and branch.');
        }

        if ($requirePartload && $lr->workflow_context !== LrWorkflowContext::Partload) {
            throw new DocumentPrintException('subject_not_found', 'Requested document is not a Partload Bilty.');
        }

        $capability = match ($lr->workflow_context) {
            LrWorkflowContext::OwnFleet => CompanyCapabilities::OWNFLEET_LR,
            LrWorkflowContext::Partload => CompanyCapabilities::PARTLOAD_LR,
            default => CompanyCapabilities::BROKER_LR,
        };
        $this->assertCapabilityRead($company, $capability);
        $this->assertActorPermission($actor, $company, $branch, PermissionCodes::LR_VIEW);

        $systemDefault = $lr->workflow_context === LrWorkflowContext::Partload ? 'partload' : null;
        $documentType = PrintDocumentType::forLrWorkflowContext($lr->workflow_context);
        $template = $this->resolver->resolveWithPreview($company, $branch, $documentType, $previewTemplateKey, $systemDefault);

        $effectiveGst = $this->gstResolver->resolve($company, $branch);
        $gstRatePercent = (float) ($effectiveGst->gstRateSnapshot['rate_percent'] ?? 0);
        $exemptionLimit = (float) ($effectiveGst->gstExemptionLimit);
        $subtotalStr = DecimalMath::add(
            $this->moneyStr($lr->freight_total),
            $this->moneyStr($lr->additional_charges_total),
            2,
        );
        $gstSummary = BiltyPrintConfig::calculatePrintGstSummary(
            subtotalAmount: $subtotalStr,
            gstRatePercent: $gstRatePercent,
            exemptionLimit: $exemptionLimit,
            gstLiabilityBy: $lr->gst_liability_by,
        );

        $printConfig = is_array($branch->bilty_print_config) ? $branch->bilty_print_config : null;
        $copies = BiltyPrintConfig::resolvePrintCopies(
            $printConfig,
            $template['copies_source'],
            $template['enabled_copies'],
            $lr->freight_payment_term,
            $withFreight !== false,
        );
        if ($copies === []) {
            $copies = [[
                'key' => 'office',
                'label' => 'Office Copy',
                'show_amount' => ($withFreight !== false) && BiltyPrintConfig::shouldShowAmount($printConfig, $lr->freight_payment_term),
                'payment_stamp' => BiltyPrintConfig::paymentStampLabel($printConfig, $lr->freight_payment_term),
            ]];
        }

        $fromLabel = $lr->fromStation->name ?? (string) ($lr->from_text ?? '—');
        $toLabel = $lr->toStation->name ?? (string) ($lr->to_text ?? '—');
        $ewbSummary = $lr->ewayBills->map(fn ($ewb): string => trim($ewb->ewb_number.($ewb->valid_until ? ' (exp '.$ewb->valid_until->format('d-m-Y').')' : '')))->implode(', ');
        $bobLabel = BiltyPrintConfig::basisOfBookingLabel($lr->freight_payment_term);

        $goodsHeaders = [
            ['label' => '#', 'width' => 5, 'align' => 'left'],
            ['label' => 'Description / Goods', 'width' => 41, 'align' => 'left'],
            ['label' => 'Packages', 'width' => 12, 'align' => 'right'],
            ['label' => 'Weight', 'width' => 14, 'align' => 'right'],
            ['label' => 'Rate', 'width' => 14, 'align' => 'right'],
            ['label' => 'Amount', 'width' => 14, 'align' => 'right'],
        ];

        $pages = [];
        foreach ($copies as $copy) {
            $showMoney = $maySeeFreight && $copy['show_amount'];
            $rows = [];
            foreach ($lr->goodsRows as $idx => $gRow) {
                $desc = $lr->workflow_context === LrWorkflowContext::OwnFleet
                    ? OwnFleetBiltyGoodsDescription::fromGoodsRow($gRow)
                    : (filled($gRow->goods_description)
                        ? (string) $gRow->goods_description
                        : (string) ($gRow->goodsType->name ?? 'Goods'));
                $pkgType = $gRow->packageType?->name ? ' ('.$gRow->packageType->name.')' : '';
                $actualWeight = DisplayNumberFormatter::printWeightFromKg($gRow->actual_weight ?? 0);
                if ($lr->workflow_context === LrWorkflowContext::Partload) {
                    $rows[] = [
                        (string) ($idx + 1),
                        BiltyGoodsHsn::appendToDescription($desc.$pkgType, $gRow->hsn_code),
                        DisplayNumberFormatter::quantity($gRow->package_count ?? 0),
                        $actualWeight,
                        DisplayNumberFormatter::printWeightFromKg($gRow->charged_weight ?? 0),
                        $showMoney ? $this->inr($gRow->freight_rate ?? 0) : '—',
                        $showMoney ? $this->inr($gRow->freight_amount ?? 0) : '—',
                    ];
                } else {
                    $rows[] = [
                        (string) ($idx + 1),
                        BiltyGoodsHsn::appendToDescription($desc.$pkgType, $gRow->hsn_code),
                        DisplayNumberFormatter::quantity($gRow->package_count ?? 0),
                        $actualWeight,
                        $showMoney ? $this->inr($gRow->freight_rate ?? 0) : '—',
                        $showMoney ? $this->inr($gRow->freight_amount ?? 0) : '—',
                    ];
                }
            }

            $summaryRows = [];
            if ($showMoney) {
                $summaryRows[] = ['label' => 'Freight Total', 'value' => $this->inr($lr->freight_total ?? 0), 'bold' => false];
                if (DecimalMath::compare($this->moneyStr($lr->additional_charges_total), '0.00', 2) > 0) {
                    $summaryRows[] = ['label' => 'Additional Charges', 'value' => $this->inr($lr->additional_charges_total ?? 0), 'bold' => false];
                }
                foreach ($lr->additionalCharges as $charge) {
                    $summaryRows[] = [
                        'label' => '  · '.(string) $charge->description,
                        'value' => $this->inr($charge->amount ?? 0),
                        'bold' => false,
                    ];
                }
                if (! $gstSummary['exempted'] && $gstSummary['gst_amount'] > 0) {
                    $summaryRows[] = [
                        'label' => 'GST ('.DisplayNumberFormatter::percent($gstSummary['gst_rate_percent']).'%)',
                        'value' => $this->inr($gstSummary['gst_amount']),
                        'bold' => false,
                    ];
                }
                $summaryRows[] = [
                    'label' => 'Grand Total',
                    'value' => $this->inr($gstSummary['grand_total']),
                    'bold' => true,
                ];
            } else {
                $summaryRows[] = ['label' => 'Freight Display', 'value' => $bobLabel !== '' ? $bobLabel : 'Hidden', 'bold' => true];
            }

            $pages[] = [
                'copy_key' => $copy['key'],
                'copy_label' => $copy['label'],
                'show_money' => $showMoney,
                'payment_stamp' => $copy['payment_stamp'],
                'meta_pairs' => array_values(array_filter([
                    ['label' => 'From', 'value' => $fromLabel],
                    ['label' => 'To', 'value' => $toLabel],
                    ['label' => 'Vehicle', 'value' => (string) ($lr->vehicle->registration_number ?? '—')],
                    ['label' => 'Driver', 'value' => (string) ($lr->driver->name ?? '—')],
                    ['label' => 'Booking Basis', 'value' => $bobLabel !== '' ? $bobLabel : '—'],
                    ['label' => 'Client Inv No', 'value' => (string) ($lr->client_invoice_number ?? '—')],
                    filled($lr->seal_number) ? ['label' => 'Seal Number', 'value' => (string) $lr->seal_number] : null,
                    filled($lr->lc_number) ? ['label' => 'LC Number', 'value' => (string) $lr->lc_number] : null,
                    $lr->lc_date !== null ? ['label' => 'LC Date', 'value' => $lr->lc_date->format('d-m-Y')] : null,
                    $this->ownFleetDeclaredValuePair($lr),
                    ['label' => 'E-Way Bill', 'value' => $ewbSummary !== '' ? $ewbSummary : '—'],
                ])),
                'party_boxes' => [
                    [
                        'heading' => 'Consignor',
                        'lines' => [
                            (string) ($lr->consignor->name ?? '—'),
                            (string) ($lr->consignor->address ?? ''),
                            $lr->consignor?->gstin ? 'GSTIN: '.$lr->consignor->gstin : '',
                        ],
                    ],
                    [
                        'heading' => 'Consignee',
                        'lines' => [
                            (string) ($lr->consignee->name ?? '—'),
                            (string) ($lr->consignee->address ?? ''),
                            $lr->consignee?->gstin ? 'GSTIN: '.$lr->consignee->gstin : '',
                        ],
                    ],
                    [
                        'heading' => 'Billing Party',
                        'lines' => [
                            (string) ($lr->billingCustomer?->name ?: $lr->consignor?->name ?: '—'),
                            (string) ($lr->billingCustomer?->address ?: ''),
                            $lr->billingCustomer?->gstin ? 'GSTIN: '.$lr->billingCustomer->gstin : '',
                        ],
                    ],
                ],
                'tables' => [[
                    'heading' => 'Consignment Goods Details',
                    'columns' => $goodsHeaders,
                    'rows' => $rows,
                ]],
                'summary_rows' => $summaryRows,
                'amount_in_words' => $showMoney ? IndianAmountInWords::format($gstSummary['grand_total']) : null,
                'gst_payable_by' => app(BiltyGstPayableBy::class)->resolve($lr, $company, $branch),
                'notes' => array_values(array_filter([
                    $lr->gst_liability_by ? 'GST Liability By: '.$lr->gst_liability_by : null,
                    $this->gstPayableByNote($lr, $company, $branch),
                    'Goods carried at owner\'s risk unless insured separately.',
                ])),
                'footer_left' => 'Receiver Signature & Stamp',
                'footer_right' => 'For '.(string) $company->name,
            ];
        }

        return $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: $lr->workflow_context === LrWorkflowContext::Partload ? 'PARTLOAD BILTY / LR' : 'CONSIGNMENT NOTE / BILTY',
            documentNumber: (string) $lr->lr_number,
            documentDate: $lr->lr_date?->format('d-m-Y') ?: '',
            statusBadge: null,
            watermark: $lr->status->value === 'cancelled' ? 'CANCELLED' : null,
            gstinOverride: $effectiveGst->gstin,
            pages: $pages,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLorryHire(
        Company $company,
        Branch $branch,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
    ): array {
        $this->assertCapabilityRead($company, CompanyCapabilities::BROKER_LORRY_HIRE);
        $this->assertActorPermission($actor, $company, $branch, PermissionCodes::BROKER_LORRY_HIRE_VIEW);

        $hire = LorryHire::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->with([
                'vehicle',
                'transporter',
                'goodsLines.lrGoodsRow.goodsType',
                'vouchers.bankCashAccount',
                'adjustments',
                'customAmounts',
                'lorryReceipt.fromStation',
                'lorryReceipt.toStation',
                'lorryReceipt.driver',
                'lorryReceipt.ewayBills',
                'lorryReceipt.delivery',
            ])
            ->find($subjectId);

        if ($hire === null) {
            throw new DocumentPrintException('subject_not_found', 'Lorry Hire not found in this company and branch.');
        }

        $template = $this->resolver->resolveWithPreview($company, $branch, PrintDocumentType::LorryHire, $previewTemplateKey);
        $summary = $this->hireCalculations->summarize($hire);
        $lr = $hire->lorryReceipt;
        $firstEwb = $lr?->ewayBills->first();

        $voucherRows = [];
        foreach ($hire->vouchers as $v) {
            $voucherRows[] = [
                (string) $v->voucher_number,
                $v->voucher_date?->format('d-m-Y') ?: '—',
                ucfirst((string) $v->payment_type->value),
                strtoupper((string) ($v->payment_mode->value ?? '—')),
                strtoupper((string) $v->status->value),
                $maySeeFreight ? $this->inr($v->amount) : '—',
            ];
        }

        $isHindi = $template['layout_variant'] === 'broker_challan_hindi';
        $summaryRows = $maySeeFreight ? [
            ['label' => $isHindi ? 'कुल भाड़ा (Lorry Hire Freight)' : 'Lorry Hire Freight', 'value' => $this->inr($summary['freight_total']), 'bold' => false],
            ['label' => $isHindi ? 'टीडीएस (TDS Deducted)' : 'TDS Deducted', 'value' => $this->inr($summary['tds_amount']), 'bold' => false],
            ['label' => $isHindi ? 'शुद्ध देय (Net Payable)' : 'Net Payable', 'value' => $this->inr($summary['net_payable']), 'bold' => false],
            ['label' => $isHindi ? 'अग्रिम / भुगतान (Paid)' : 'Paid via Vouchers', 'value' => $this->inr($summary['paid_voucher_amount']), 'bold' => false],
            ['label' => $isHindi ? 'शेष देय (Outstanding Balance)' : 'Outstanding Balance', 'value' => $this->inr($summary['outstanding_amount']), 'bold' => true],
        ] : [
            ['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true],
        ];

        $fromLabel = $lr->fromStation->name ?? (string) ($lr->from_text ?? '—');
        $toLabel = $lr->toStation->name ?? (string) ($lr->to_text ?? '—');

        return $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: $isHindi ? '(भाड़ा-चालान) LORRY HIRE CHALLAN' : 'LORRY HIRE CHALLAN',
            documentNumber: (string) $hire->hire_number,
            documentDate: $hire->created_at?->setTimezone($this->companyTimezone($company))->format('d-m-Y') ?? '',
            statusBadge: strtoupper((string) $hire->status->value),
            watermark: $hire->status === LorryHireStatus::Cancelled ? 'CANCELLED' : null,
            gstinOverride: null,
            pages: [[
                'header_banner' => $hire->status === LorryHireStatus::Cancelled ? 'Cancelled lorry hire — void for operational settlement.' : null,
                'meta_pairs' => [
                    ['label' => $isHindi ? 'बिल्टी नं. (LR No)' : 'Linked LR No', 'value' => (string) ($lr->lr_number ?? '—')],
                    ['label' => $isHindi ? 'कहाँ से → कहाँ को' : 'Route', 'value' => $fromLabel.' → '.$toLabel],
                    ['label' => $isHindi ? 'ट्रक नं. (Vehicle No)' : 'Vehicle No', 'value' => (string) ($hire->vehicle->registration_number ?? '—')],
                    ['label' => $isHindi ? 'ड्राईवर श्री (Driver)' : 'Driver', 'value' => (string) ($lr->driver->name ?? '—')],
                    ['label' => 'E-Way Bill', 'value' => (string) ($firstEwb->ewb_number ?? '—')],
                    ['label' => 'Memo / POD', 'value' => trim(($lr->delivery->memo_number ?? '—').' / '.($lr->delivery->pod_number ?? '—'))],
                ],
                'party_boxes' => [
                    [
                        'heading' => $isHindi ? 'ट्रक मालिक का नाम (Transporter)' : 'Transporter / Truck Owner',
                        'lines' => [
                            (string) ($hire->transporter->name ?? '—'),
                            $hire->transporter?->pan ? 'PAN: '.$hire->transporter->pan : '',
                            $hire->transporter?->contact_number ? 'Ph: '.$hire->transporter->contact_number : '',
                        ],
                    ],
                    [
                        'heading' => $isHindi ? 'चालान विवरण (Consignment Reference)' : 'Consignment Reference',
                        'lines' => [
                            'LR: '.(string) ($lr->lr_number ?? '—'),
                            'Vehicle: '.(string) ($hire->vehicle->registration_number ?? '—'),
                            (string) ($hire->remarks ?? ''),
                        ],
                    ],
                ],
                'tables' => [[
                    'heading' => 'Linked Transporter Vouchers',
                    'columns' => [
                        ['label' => 'Voucher No', 'width' => 22, 'align' => 'left'],
                        ['label' => 'Date', 'width' => 14, 'align' => 'left'],
                        ['label' => 'Type', 'width' => 16, 'align' => 'left'],
                        ['label' => 'Mode', 'width' => 14, 'align' => 'left'],
                        ['label' => 'Status', 'width' => 16, 'align' => 'left'],
                        ['label' => 'Amount', 'width' => 18, 'align' => 'right'],
                    ],
                    'rows' => $voucherRows,
                ]],
                'summary_rows' => $summaryRows,
                'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($summary['net_payable']) : null,
                'notes' => $this->cleanLines($hire->remarks),
                'footer_left' => 'Driver / Transporter Acceptance',
                'footer_right' => 'For '.(string) $company->name,
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTransporterVoucher(
        Company $company,
        Branch $branch,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
    ): array {
        $this->assertCapabilityRead($company, CompanyCapabilities::BROKER_VOUCHERS);
        $this->assertActorPermission($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_VIEW);

        $voucher = TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->with([
                'transporter',
                'bankCashAccount',
                'lorryHire.lorryReceipt.fromStation',
                'lorryHire.lorryReceipt.toStation',
                'lorryHire.lorryReceipt.driver',
                'lorryHire.lorryReceipt.delivery',
            ])
            ->find($subjectId);

        if ($voucher === null) {
            throw new DocumentPrintException('subject_not_found', 'Transporter Voucher not found in this company and branch.');
        }

        $template = $this->resolver->resolveWithPreview($company, $branch, PrintDocumentType::VoucherPayment, $previewTemplateKey);
        $lr = $voucher->lorryHire?->lorryReceipt;
        $route = $lr !== null
            ? ($lr->fromStation->name ?? $lr->from_text ?? '—').' → '.($lr->toStation->name ?? $lr->to_text ?? '—')
            : '—';

        return $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: 'TRANSPORTER PAYMENT VOUCHER',
            documentNumber: (string) $voucher->voucher_number,
            documentDate: $voucher->voucher_date?->format('d-m-Y') ?: '',
            statusBadge: strtoupper((string) $voucher->status->value),
            watermark: null,
            gstinOverride: null,
            pages: [[
                'meta_pairs' => [
                    ['label' => 'Payment Type', 'value' => ucfirst((string) $voucher->payment_type->value)],
                    ['label' => 'Payment Mode', 'value' => strtoupper((string) ($voucher->payment_mode->value ?? '—'))],
                    ['label' => 'Lorry Hire', 'value' => (string) ($voucher->lorryHire->hire_number ?? 'Linked Group')],
                    ['label' => 'LR / Route', 'value' => trim(($lr->lr_number ?? '—').' · '.$route)],
                    ['label' => 'Memo / POD', 'value' => trim(($lr->delivery->memo_number ?? '—').' / '.($lr->delivery->pod_number ?? '—'))],
                    ['label' => 'Bank / Cash A/c', 'value' => (string) ($voucher->bankCashAccount->name ?? '—')],
                ],
                'party_boxes' => [[
                    'heading' => 'Payee Transporter',
                    'lines' => [
                        (string) ($voucher->transporter->name ?? '—'),
                        $voucher->transporter?->pan ? 'PAN: '.$voucher->transporter->pan : '',
                        $voucher->cash_reference ? 'Ref: '.$voucher->cash_reference : ($voucher->pump_reference ? 'Pump Ref: '.$voucher->pump_reference : ''),
                    ],
                ]],
                'tables' => [[
                    'heading' => 'Voucher Particulars',
                    'columns' => [
                        ['label' => 'Particulars', 'width' => 58, 'align' => 'left'],
                        ['label' => 'Reference', 'width' => 22, 'align' => 'left'],
                        ['label' => 'Amount', 'width' => 20, 'align' => 'right'],
                    ],
                    'rows' => [[
                        ucfirst((string) $voucher->payment_type->value).' Payment towards '.(string) ($voucher->lorryHire->hire_number ?? 'Linked Bilty'),
                        (string) ($voucher->cash_reference ?: ($voucher->pump_reference ?: '—')),
                        $maySeeFreight ? $this->inr($voucher->amount) : 'Restricted',
                    ]],
                ]],
                'summary_rows' => [[
                    'label' => 'Voucher Amount',
                    'value' => $maySeeFreight ? $this->inr($voucher->amount) : 'Restricted',
                    'bold' => true,
                ]],
                'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($voucher->amount) : null,
                'notes' => $this->cleanLines($voucher->remark),
                'footer_left' => 'Receiver Signature',
                'footer_right' => 'Authorized Signatory · '.(string) $company->name,
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMemoPod(
        Company $company,
        Branch $branch,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
    ): array {
        $this->assertCapabilityRead($company, CompanyCapabilities::BROKER_DELIVERIES);
        $this->assertActorPermission($actor, $company, $branch, PermissionCodes::BROKER_LORRY_HIRE_VIEW);

        // Disambiguate cleanly across LorryHire ID, BrokerDelivery ID, or LorryReceipt ID strictly within tenant.
        $hire = LorryHire::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->with([
                'vehicle',
                'transporter',
                'adjustments',
                'lorryReceipt.consignor',
                'lorryReceipt.consignee',
                'lorryReceipt.billingCustomer',
                'lorryReceipt.fromStation',
                'lorryReceipt.toStation',
                'lorryReceipt.goodsRows.goodsType',
                'lorryReceipt.delivery',
            ])
            ->find($subjectId);

        if ($hire === null) {
            $deliveryRecord = BrokerDelivery::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->find($subjectId);
            $lrId = $deliveryRecord->lorry_receipt_id ?? $subjectId;
            $hire = LorryHire::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('lorry_receipt_id', $lrId)
                ->with([
                    'vehicle',
                    'transporter',
                    'adjustments',
                    'lorryReceipt.consignor',
                    'lorryReceipt.consignee',
                    'lorryReceipt.billingCustomer',
                    'lorryReceipt.fromStation',
                    'lorryReceipt.toStation',
                    'lorryReceipt.goodsRows.goodsType',
                    'lorryReceipt.delivery',
                ])
                ->first();
        }

        if ($hire === null) {
            throw new DocumentPrintException('subject_not_found', 'Memo / POD record not found in this company and branch.');
        }

        $lr = $hire->lorryReceipt;
        $delivery = $lr?->delivery;
        if ($delivery === null || ! filled($delivery->memo_number)) {
            throw new DocumentPrintException('unassigned_memo', 'Memo number is not assigned for this Bilty.');
        }

        $template = $this->resolver->resolveWithPreview($company, $branch, PrintDocumentType::MemoPod, $previewTemplateKey);
        $variant = is_string($template['layout_variant'] ?? null) ? $template['layout_variant'] : null;
        $templateKey = (string) $template['template_key'];
        $isBrokerClassic = $variant === 'broker_classic' || $templateKey === 'broker_classic';
        $isPod = $variant === 'pod' || $templateKey === 'pod';

        $memoNumber = (string) $delivery->memo_number;
        $siblingReceipts = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->whereHas('delivery', fn ($q) => $q->where('memo_number', $memoNumber)->whereNull('deleted_at'))
            ->with([
                'vehicle:id,registration_number',
                'billingCustomer:id,name,address,gstin',
                'consignor:id,name',
                'consignee:id,name',
                'fromStation:id,name',
                'toStation:id,name',
                'goodsRows.goodsType',
                'delivery',
                'lorryHire.adjustments',
                'lorryHire.transporter:id,name',
                'lorryHire.vehicle:id,registration_number',
            ])
            ->orderBy('lr_date')
            ->get();

        if ($siblingReceipts->isEmpty()) {
            $siblingReceipts = collect([$lr])->filter();
        }

        $shortageTotal = '0.00';
        $damageTotal = '0.00';
        $customerFreight = '0.00';
        $detailRows = [];
        /** @var array<string, array{charge_type: string, qty_mt: float, amount: string}> $chargeSummary */
        $chargeSummary = [];
        foreach ($siblingReceipts as $siblingLr) {
            $siblingHire = $siblingLr->lorryHire;
            $rowShortage = '0.00';
            $rowDamage = '0.00';
            foreach ($siblingHire !== null ? $siblingHire->adjustments : [] as $adj) {
                if ($adj->type === BrokerAdjustmentType::Shortage) {
                    $rowShortage = DecimalMath::add($rowShortage, $this->moneyStr($adj->amount), 2);
                } elseif ($adj->type === BrokerAdjustmentType::Damage) {
                    $rowDamage = DecimalMath::add($rowDamage, $this->moneyStr($adj->amount), 2);
                }
            }
            $shortageTotal = DecimalMath::add($shortageTotal, $rowShortage, 2);
            $damageTotal = DecimalMath::add($damageTotal, $rowDamage, 2);
            $rowFreight = $this->moneyStr($siblingLr->freight_total ?? 0);
            $customerFreight = DecimalMath::add($customerFreight, $rowFreight, 2);

            $loadingKg = (float) ($siblingLr->goodsRows->sum('charged_weight') ?? 0);
            $loadingMtValue = $loadingKg / 1000;
            $latestUnloadKg = $siblingHire !== null
                ? $this->hireCalculations->latestUnloadingWeight($siblingHire)
                : null;
            $unloadingKg = $latestUnloadKg !== null
                ? (float) $latestUnloadKg
                : $loadingKg;
            $unloadingMtValue = $unloadingKg / 1000;
            $loadingMt = DisplayNumberFormatter::printWeightFromKg($loadingKg);
            $unloadingMt = DisplayNumberFormatter::printWeightFromKg($unloadingKg);

            $fromPlaceRaw = (string) ($siblingLr->fromStation->name ?? $siblingLr->from_text ?? '—');
            $toPlaceRaw = (string) ($siblingLr->toStation->name ?? $siblingLr->to_text ?? '—');
            $fromPlace = $isBrokerClassic ? $this->shortPlaceLabel($fromPlaceRaw) : $fromPlaceRaw;
            $toPlace = $isBrokerClassic ? $this->shortPlaceLabel($toPlaceRaw) : $toPlaceRaw;
            $lane = trim($fromPlace.'-'.$toPlace, '-');
            if ($lane === '' || $lane === '—-—') {
                $lane = 'Road';
            }

            $firstGoodsRow = $siblingLr->goodsRows->first();
            $rateValue = $firstGoodsRow !== null ? ($firstGoodsRow->freight_rate ?? 0) : 0;
            $hireVehicleNo = null;
            if ($siblingHire !== null && $siblingHire->vehicle !== null) {
                $hireVehicleNo = $siblingHire->vehicle->registration_number;
            }
            $lrVehicleNo = $siblingLr->vehicle !== null ? $siblingLr->vehicle->registration_number : null;
            $truckNo = (string) ($hireVehicleNo ?? $lrVehicleNo ?? '—');
            if ($isBrokerClassic) {
                $truckNo = $this->shortPlaceLabel($truckNo);
            }
            $row = [
                $truckNo,
                $fromPlace,
                $toPlace,
                (string) ($siblingLr->lr_number ?? '—'),
                $siblingLr->lr_date?->format('d-m-Y') ?: '—',
                $lane,
                $loadingMt,
                $unloadingMt,
            ];
            if ($isBrokerClassic) {
                $row[] = $maySeeFreight ? $this->moneyPlain($rateValue) : '—';
                $row[] = $maySeeFreight ? $this->moneyPlain($rowDamage) : '—';
                $row[] = $maySeeFreight ? $this->moneyPlain($rowShortage) : '—';
                $row[] = $maySeeFreight ? $this->moneyPlain($rowFreight) : '—';
                $row[] = $maySeeFreight ? '0.00' : '—';
                $row[] = $maySeeFreight ? '0.00' : '—';
            } else {
                $row[] = $maySeeFreight ? $this->inr($rateValue) : '—';
                $row[] = $maySeeFreight ? $this->inr($rowDamage) : '—';
                $row[] = $maySeeFreight ? $this->inr($rowShortage) : '—';
                $row[] = $maySeeFreight ? $this->inr($rowFreight) : '—';
            }
            $detailRows[] = $row;

            $chargeKey = $lane;
            if (! isset($chargeSummary[$chargeKey])) {
                $chargeSummary[$chargeKey] = ['charge_type' => $chargeKey, 'qty_mt' => 0.0, 'amount' => '0.00'];
            }
            $chargeSummary[$chargeKey]['qty_mt'] += $loadingMtValue;
            if ($maySeeFreight) {
                $chargeSummary[$chargeKey]['amount'] = DecimalMath::add($chargeSummary[$chargeKey]['amount'], $rowFreight, 2);
            }
        }

        $deductions = DecimalMath::add($shortageTotal, $damageTotal, 2);
        $netMemo = DecimalMath::sub($customerFreight, $deductions, 2);
        if (DecimalMath::compare($netMemo, '0.00', 2) < 0) {
            $netMemo = '0.00';
        }

        $goodsRows = [];
        foreach ($lr->goodsRows ?? [] as $idx => $gRow) {
            $goodsRows[] = [
                (string) ($idx + 1),
                BiltyGoodsHsn::appendToDescription(
                    filled($gRow->goods_description) ? (string) $gRow->goods_description : (string) ($gRow->goodsType->name ?? 'Goods'),
                    $gRow->hsn_code,
                ),
                DisplayNumberFormatter::quantity($gRow->package_count ?? 0),
                DisplayNumberFormatter::printWeightFromKg($gRow->actual_weight ?? 0),
                $maySeeFreight ? $this->inr($gRow->freight_amount ?? 0) : '—',
            ];
        }

        $summaryRows = $maySeeFreight ? [
            ['label' => 'Gross Freight', 'value' => $this->inr($customerFreight), 'bold' => false],
            ['label' => 'Less : Shortage', 'value' => $this->inr($shortageTotal), 'bold' => false],
            ['label' => 'Less : Damage', 'value' => $this->inr($damageTotal), 'bold' => false],
            ['label' => 'Net Memo Total', 'value' => $this->inr($netMemo), 'bold' => true],
        ] : [['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true]];

        $title = match (true) {
            $isPod => 'PROOF OF DELIVERY & MEMO',
            $isBrokerClassic => 'MEMO COPY',
            default => 'MEMO COPY',
        };

        $declaration = 'We hereby declare that we have not availed GST credit paid on input or capital goods used for providing services under GST rules 2017. GST service file under RCM & GST liabilities is of service recipient.';
        $notes = $this->cleanLines($delivery->remarks, $declaration);

        $billingCustomer = $lr->billingCustomer;
        $customerName = (string) ($billingCustomer?->name ?: '—');
        $customerCity = filled($billingCustomer?->city)
            ? (string) $billingCustomer->city
            : $this->shortPlaceLabel((string) ($billingCustomer?->address ?: ''));
        $customerLine = $customerCity !== '' && $customerCity !== '—'
            ? $customerName.', '.$customerCity
            : $customerName;
        $memoDate = ($delivery->memo_date ?? $delivery->delivery_date)?->format('d-m-Y') ?: '';
        $phone = trim((string) ($branch->contact_number ?: $company->mobile ?: ''));
        if ($phone === '') {
            $phone = '—';
        }

        $page = $isBrokerClassic
            ? [
                'layout_style' => 'broker_classic_memo',
                'classic_memo' => [
                    'company_name' => (string) $company->name,
                    'company_address' => trim(($branch->address ?? $company->registered_address ?? '').(filled($branch->city ?? $company->city ?? null) ? ', '.($branch->city ?? $company->city) : '')),
                    'phone' => $phone,
                    'memo_number' => $memoNumber,
                    'customer_line' => $customerLine,
                    'date' => $memoDate,
                    'charge_summary' => array_values(array_map(static fn (array $row): array => [
                        'charge_type' => $row['charge_type'],
                        'qty_mt' => DisplayNumberFormatter::printWeightFromMt($row['qty_mt']),
                        'amount' => $maySeeFreight ? number_format((float) $row['amount'], 2, '.', ',') : '—',
                    ], $chargeSummary)),
                    'detail_columns' => [
                        'Truck No', 'From Place', 'To Place', 'Consignment No', 'Date', 'Lane',
                        'Loading Weight', 'Unloading Weight', 'Rate', 'Damage', 'Shortage', 'Amt.', 'S.Tax', 'S.B.Cess',
                    ],
                    'detail_rows' => $detailRows,
                    'totals' => $maySeeFreight ? [
                        ['label' => 'Gross Total:', 'value' => $this->moneyPlain($customerFreight)],
                        ['label' => 'Less :Shortage', 'value' => $this->moneyPlain($shortageTotal)],
                        ['label' => 'Less: Damage', 'value' => $this->moneyPlain($damageTotal)],
                        ['label' => 'Net Total', 'value' => $this->moneyPlain($netMemo), 'bold' => true],
                        ['label' => 'Service Tax', 'value' => '0.00'],
                        ['label' => 'Swachh Bharat cess', 'value' => '0.00'],
                        ['label' => 'Total Value :', 'value' => $this->moneyPlain($netMemo), 'bold' => true],
                    ] : [
                        ['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true],
                    ],
                    'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($netMemo) : null,
                    'declaration' => $declaration,
                    'signatory' => 'For '.(string) $company->name,
                ],
            ]
            : [
                'header_banner' => $isPod
                    ? 'POD Ref: '.((string) ($delivery->pod_number ?? 'Pending'))
                        .' · Delivery: '.(($delivery->delivery_date ?? $delivery->memo_date)?->format('d-m-Y') ?: '—')
                        .' · Acknowledgement: Delivered in good condition'
                    : null,
                'meta_pairs' => [
                    ['label' => 'LR Number', 'value' => (string) ($lr->lr_number ?? '—')],
                    ['label' => 'LR Date', 'value' => $lr->lr_date?->format('d-m-Y') ?: '—'],
                    ['label' => 'Delivery Date', 'value' => $delivery->delivery_date?->format('d-m-Y') ?: '—'],
                    ['label' => 'POD Number', 'value' => (string) ($delivery->pod_number ?? '—')],
                    ['label' => 'Vehicle', 'value' => (string) ($hire->vehicle->registration_number ?? '—')],
                    ['label' => 'Transporter', 'value' => (string) ($hire->transporter->name ?? '—')],
                ],
                'party_boxes' => [
                    [
                        'heading' => 'Billing Customer',
                        'lines' => [
                            (string) ($lr->billingCustomer?->name ?: '—'),
                            (string) ($lr->billingCustomer?->address ?: ''),
                            ($lr->billingCustomer?->gstin ?: null) ? 'GSTIN: '.$lr->billingCustomer->gstin : '',
                        ],
                    ],
                    [
                        'heading' => 'Consignee / Delivery',
                        'lines' => [
                            (string) ($lr->consignee->name ?? '—'),
                            'Route: '.($lr->fromStation->name ?? $lr->from_text ?? '—').' → '.($lr->toStation->name ?? $lr->to_text ?? '—'),
                        ],
                    ],
                ],
                'tables' => [[
                    'heading' => $isPod ? 'POD Delivered Goods' : 'Delivered Consignment Goods',
                    'columns' => [
                        ['label' => '#', 'width' => 6, 'align' => 'left'],
                        ['label' => 'Goods', 'width' => 44, 'align' => 'left'],
                        ['label' => 'Pkgs', 'width' => 14, 'align' => 'right'],
                        ['label' => 'Weight', 'width' => 16, 'align' => 'right'],
                        ['label' => 'Freight', 'width' => 20, 'align' => 'right'],
                    ],
                    'rows' => $goodsRows,
                ]],
                'summary_rows' => $summaryRows,
                'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($netMemo) : null,
                'notes' => $notes,
                'footer_left' => $isPod ? 'Consignee POD Acknowledgement' : 'Consignee Acknowledgement',
                'footer_right' => 'For '.(string) $company->name,
            ];

        return $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: $title,
            documentNumber: $memoNumber,
            documentDate: ($delivery->memo_date ?? $delivery->delivery_date)?->format('d-m-Y') ?: '',
            statusBadge: $isPod
                ? (filled($delivery->pod_number) ? 'POD: '.$delivery->pod_number : 'POD PENDING')
                : (filled($delivery->pod_number) ? 'POD: '.$delivery->pod_number : 'MEMO ISSUED'),
            watermark: null,
            gstinOverride: null,
            pages: [$page],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBrokerInvoice(
        Company $company,
        Branch $branch,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
    ): array {
        $this->assertCapabilityRead($company, CompanyCapabilities::CUSTOMER_INVOICES);

        $invoice = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->with([
                'lines.lorryReceipt.vehicle',
                'lines.lorryReceipt.fromStation',
                'lines.lorryReceipt.toStation',
                'lines.lorryReceipt.goodsRows.goodsType',
                'billingCustomer',
                'payments',
                'charges',
            ])
            ->find($subjectId);

        if ($invoice === null) {
            throw new DocumentPrintException('subject_not_found', 'Broker Invoice not found in this company and branch.');
        }

        if ($actor !== null) {
            try {
                app(BrokerInvoiceService::class)->assertAuthorizedForInvoice($actor, $company, $branch, $invoice, 'print');
            } catch (BrokerAuthorizationException|BrokerDomainException $e) {
                throw new DocumentPrintException('unauthorized_permission', $e->getMessage());
            }
        }

        $template = $this->resolver->resolveWithPreview($company, $branch, PrintDocumentType::CustomerInvoice, $previewTemplateKey);
        $templateKey = (string) $template['template_key'];
        $variant = is_string($template['layout_variant'] ?? null) ? $template['layout_variant'] : null;
        $isBrokerClassic = $variant === 'broker_classic' || $templateKey === 'broker_classic';

        $snapshot = is_array($invoice->gst_rate_snapshot) ? $invoice->gst_rate_snapshot : [];
        $hideGstDetails = $this->gstPrintPolicy->hidesGstDetails($snapshot);
        $banner = $this->taxInvoicePresentation->printBanner(
            $company,
            $branch,
            isPreview: false,
            documentStatus: $invoice->status->value,
            gstRateSnapshot: $snapshot !== [] ? $snapshot : null,
        );

        $snapshotSupplierGstin = $hideGstDetails ? null : $this->gstPrintPolicy->snapshotSupplierGstin($snapshot);
        $snapshotSupplierName = filled($snapshot['supplier_name'] ?? null) ? (string) $snapshot['supplier_name'] : null;
        $snapshotSupplierPan = filled($snapshot['supplier_pan'] ?? null) ? (string) $snapshot['supplier_pan'] : null;
        $snapshotSupplierAddress = filled($snapshot['supplier_address'] ?? null) ? (string) $snapshot['supplier_address'] : null;
        $printGstinOverride = $hideGstDetails ? '' : ($snapshotSupplierGstin ?? '');

        if ($isBrokerClassic) {
            $classicRows = [];
            $classicLines = [];
            foreach ($invoice->lines->values() as $idx => $line) {
                $lr = $line->lorryReceipt;
                $from = $this->shortPlaceLabel((string) ($lr?->fromStation?->name ?? $lr?->from_text ?? '—'));
                $to = $this->shortPlaceLabel((string) ($lr?->toStation?->name ?? $lr?->to_text ?? '—'));
                $firstGoods = $lr?->goodsRows->first();
                if (filled($line->description)) {
                    $goods = (string) $line->description;
                } elseif ($firstGoods !== null) {
                    $goodsTypeName = $firstGoods->goodsType !== null ? $firstGoods->goodsType->name : null;
                    $goods = (string) ($firstGoods->goods_description ?? $goodsTypeName ?? 'Freight');
                } else {
                    $goods = 'Freight';
                }
                $weightKg = $lr !== null
                    ? DecimalMoney::sum($lr->goodsRows->pluck('charged_weight'), 3)
                    : DecimalMoney::zero(3);
                $rate = (float) ($firstGoods !== null ? ($firstGoods->freight_rate ?? 0) : 0);
                $freight = (float) ($line->line_total ?? 0);
                $vehicleNo = $lr?->vehicle !== null ? $lr->vehicle->registration_number : null;
                $classicRows[] = [
                    (string) ($idx + 1),
                    $this->invoiceLineCaption(
                        (string) ($lr?->lr_number ?? $line->description ?? '—'),
                        $line->client_reference_number,
                        $line->memo_number,
                    ),
                    $lr?->lr_date?->format('d-m-Y') ?: '—',
                    (string) ($vehicleNo ?? '—'),
                    $from,
                    $to,
                    $goods,
                    $maySeeFreight ? DisplayNumberFormatter::printWeightFromKg($weightKg) : '—',
                    $maySeeFreight ? $this->moneyPlain($rate) : '—',
                    $maySeeFreight ? $this->moneyPlain($freight) : '—',
                    $maySeeFreight ? $this->moneyPlain($freight) : '—',
                ];
                $classicLines[] = [
                    'sr' => $idx + 1,
                    'lr_number' => (string) ($lr?->lr_number ?? $line->description ?? '—'),
                    'client_reference_number' => filled($line->client_reference_number) ? (string) $line->client_reference_number : '',
                    'memo_number' => filled($line->memo_number) ? (string) $line->memo_number : '',
                    'date' => $lr?->lr_date?->format('d-m-Y') ?: '—',
                    'truck_no' => (string) ($vehicleNo ?? '—'),
                    'from' => $from,
                    'to' => $to,
                    'goods' => $goods,
                    'weight' => $maySeeFreight ? DisplayNumberFormatter::printWeightFromKg($weightKg) : '—',
                    'rate' => $maySeeFreight ? $this->moneyPlain($rate) : '—',
                    'freight' => $maySeeFreight ? $this->moneyPlain($freight) : '—',
                    'total' => $maySeeFreight ? $this->moneyPlain($freight) : '—',
                ];
            }

            $totals = [];
            if ($maySeeFreight) {
                $totals[] = ['label' => 'Sub Total', 'value' => $this->moneyPlain($invoice->taxable_total), 'bold' => true];
                if (! $hideGstDetails) {
                    if (DecimalMath::compare($this->moneyStr($snapshot['cgst_amount'] ?? '0.00'), '0.00', 2) > 0) {
                        $totals[] = ['label' => 'CGST', 'value' => $this->moneyPlain($snapshot['cgst_amount'])];
                    }
                    if (DecimalMath::compare($this->moneyStr($snapshot['sgst_amount'] ?? '0.00'), '0.00', 2) > 0) {
                        $totals[] = ['label' => 'SGST', 'value' => $this->moneyPlain($snapshot['sgst_amount'])];
                    }
                    if (DecimalMath::compare($this->moneyStr($snapshot['igst_amount'] ?? '0.00'), '0.00', 2) > 0) {
                        $totals[] = ['label' => 'IGST', 'value' => $this->moneyPlain($snapshot['igst_amount'])];
                    }
                    if (count($totals) === 1) {
                        $totals[] = ['label' => 'GST', 'value' => $this->moneyPlain($invoice->gst_amount)];
                    }
                }
                $totals[] = ['label' => 'Grand Total', 'value' => $this->moneyPlain($invoice->invoice_total), 'bold' => true];
            } else {
                $totals[] = ['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true];
            }

            $customer = $invoice->billingCustomer;
            $liability = strtolower((string) ($snapshot['tax_liability'] ?? 'rcm'));
            $isRcm = $liability === 'rcm' || $liability === 'reverse_charge';
            $bankLines = $this->defaultCompanyBankLines($company);
            $headerContact = $this->invoicePrintTerms->headerContactForInvoice($invoice, $company, $branch);
            $phone = $headerContact['phone'] ?? '';
            $email = $headerContact['email'] ?? '';
            $customerAddress = implode(', ', array_filter([
                filled($customer->address ?? null) ? (string) $customer->address : null,
                filled($customer->city ?? null) ? (string) $customer->city : null,
                filled($customer->state ?? null) ? (string) $customer->state : null,
            ]));

            $classicDocument = $this->assembleDocumentShell(
                company: $company,
                branch: $branch,
                freightVisible: $maySeeFreight,
                template: $template,
                title: 'TRANSPORTATION BILL',
                documentNumber: (string) ($invoice->manual_invoice_number ?: $invoice->invoice_number),
                documentDate: $invoice->invoice_date?->format('d-m-Y') ?: '',
                statusBadge: null,
                watermark: $invoice->status->value === 'cancelled' ? 'CANCELLED' : ($banner !== null ? 'SAMPLE' : null),
                gstinOverride: $printGstinOverride,
                pages: [[
                    'layout_style' => 'broker_classic_party_bill',
                    'classic_party_bill' => [
                        'company_name' => $snapshotSupplierName ?? (string) $company->name,
                        'company_address' => $snapshotSupplierAddress ?? PostalAddressFormatter::line(
                            $company->registered_address,
                            $company->city,
                            $company->state,
                            $company->pin,
                        ),
                        'phone' => $phone,
                        'email' => $email,
                        'branch_name' => (string) ($branch->name ?? ''),
                        'customer_name' => (string) ($customer->name ?? '—'),
                        'customer_address' => $customerAddress !== '' ? $customerAddress : '—',
                        'customer_gstin' => (string) ($customer->gstin ?? '—'),
                        'customer_pan' => (string) ($customer->pan ?? '—'),
                        'customer_state' => (string) ($customer->state ?? '—'),
                        'company_pan' => $snapshotSupplierPan ?? (string) ($company->pan ?? '—'),
                        'company_gstin' => $hideGstDetails ? '' : ($snapshotSupplierGstin ?? '—'),
                        'bill_no' => (string) ($invoice->manual_invoice_number ?: $invoice->invoice_number),
                        'invoice_number' => (string) $invoice->invoice_number,
                        'manual_invoice_number' => filled($invoice->manual_invoice_number) ? (string) $invoice->manual_invoice_number : null,
                        'bill_date' => $invoice->invoice_date?->format('d-m-Y') ?: '—',
                        'due_date' => $invoice->effectiveDueDate()?->format('d-m-Y') ?: '—',
                        'reverse_charge' => $hideGstDetails ? '' : ($isRcm ? 'Yes' : 'No'),
                        'sac_code' => (string) ($snapshot['sac_code'] ?? '996511'),
                        'hide_gst_details' => $hideGstDetails,
                        'detail_rows' => $classicRows,
                        'lines' => $classicLines,
                        'totals' => $totals,
                        'bank' => $this->defaultCompanyBank($company),
                        'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($invoice->invoice_total) : null,
                        'bank_details' => $bankLines,
                        'rcm_note' => $hideGstDetails
                            ? ''
                            : ($isRcm
                                ? 'GST payable under Reverse Charge Mechanism by recipient.'
                                : 'GST charged under Forward Charge as applicable.'),
                        'signatory' => 'For '.($snapshotSupplierName ?? (string) $company->name),
                        'invoice_terms' => $this->invoicePrintTerms->textForInvoice($invoice),
                    ],
                ]],
                companyNameOverride: $snapshotSupplierName,
                companyPanOverride: $snapshotSupplierPan,
                companyAddressOverride: $snapshotSupplierAddress,
            );
            $classicDocument['invoice_terms'] = $this->invoicePrintTerms->textForInvoice($invoice);
            $classicDocument['header_phone'] = $phone !== '' ? $phone : null;
            $classicDocument['header_email'] = $email !== '' ? $email : null;

            return $classicDocument;
        }

        // Standard customer invoice / Party Bill PDF — match print-config Standard TRANSPORTATION BILL.
        $customer = $invoice->billingCustomer;
        $isRcm = (($snapshot['tax_liability'] ?? 'rcm') === 'rcm');
        $bankLines = $this->defaultCompanyBankLines($company);
        $headerContact = $this->invoicePrintTerms->headerContactForInvoice($invoice, $company, $branch);
        $phone = $headerContact['phone'] ?? '';
        $email = $headerContact['email'] ?? '';
        $customerAddress = implode(', ', array_filter([
            filled($customer->address ?? null) ? (string) $customer->address : null,
            filled($customer->city ?? null) ? (string) $customer->city : null,
            filled($customer->state ?? null) ? (string) $customer->state : null,
        ]));

        $detailRows = [];
        $printLines = [];
        foreach ($invoice->lines->values() as $idx => $line) {
            $lr = $line->lorryReceipt;
            $chargedKg = $lr !== null
                ? DecimalMoney::sum($lr->goodsRows->pluck('charged_weight'), 3)
                : DecimalMoney::zero(3);
            $packageCount = $lr !== null
                ? DecimalMoney::sum($lr->goodsRows->pluck('package_count'), 3)
                : DecimalMoney::zero(3);
            if (bccomp($chargedKg, '0', 3) === 1) {
                $wtPkgs = DisplayNumberFormatter::printWeightFromKg($chargedKg);
            } elseif (bccomp($packageCount, '0', 3) === 1) {
                $wtPkgs = DisplayNumberFormatter::quantity($packageCount).' Pkgs';
            } else {
                $wtPkgs = '—';
            }

            $vehicleNo = $lr->vehicle !== null ? $lr->vehicle->registration_number : null;
            $detailRows[] = [
                (string) ($idx + 1),
                $this->invoiceLineCaption(
                    (string) ($lr->lr_number ?? $line->description ?? '—'),
                    $line->client_reference_number,
                    $line->memo_number,
                ),
                $lr->lr_date?->format('d-m-Y') ?: '—',
                (string) ($vehicleNo ?? '—'),
                $this->shortPlaceLabel((string) ($lr->toStation->name ?? $lr->to_text ?? '—')),
                (string) ($lr->client_invoice_number ?? '—'),
                $maySeeFreight ? $wtPkgs : '—',
                $maySeeFreight ? $this->inr($line->freight_amount ?? $line->line_total) : '—',
                $maySeeFreight ? $this->inr($line->charges_amount ?? 0) : '—',
                $maySeeFreight ? $this->inr($line->shortage_damage_amount ?? 0) : '—',
                $maySeeFreight ? $this->inr($line->line_total) : '—',
            ];
            $printLines[] = [
                'sr' => $idx + 1,
                'lr_number' => (string) ($lr->lr_number ?? $line->description ?? '—'),
                'client_reference_number' => filled($line->client_reference_number) ? (string) $line->client_reference_number : '',
                'memo_number' => filled($line->memo_number) ? (string) $line->memo_number : '',
                'lc_number' => filled($line->lc_number) ? (string) $line->lc_number : '',
                'lc_date' => $line->lc_date?->format('d-m-Y') ?: '',
                'date' => $lr?->lr_date?->format('d-m-Y') ?: '—',
                'truck_no' => (string) ($vehicleNo ?? '—'),
                'destination' => (string) ($lr?->toStation?->name ?? $lr?->to_text ?? '—'),
                'party_inv' => (string) ($lr?->client_invoice_number ?? '—'),
                'wt_pkgs' => $maySeeFreight ? $wtPkgs : '—',
                'freight' => $maySeeFreight ? $this->inr($line->freight_amount ?? $line->line_total) : '—',
                'charges' => $maySeeFreight ? $this->inr($line->charges_amount ?? 0) : '—',
                'shrt_dmg' => $maySeeFreight ? $this->inr($line->shortage_damage_amount ?? 0) : '—',
                'amount' => $maySeeFreight ? $this->inr($line->line_total) : '—',
            ];
        }

        $tdsTotal = $this->moneyStr($invoice->customer_tds_amount);
        $totals = $maySeeFreight
            ? $this->standardInvoiceSummaryRows($invoice, $hideGstDetails, $tdsTotal)
            : [
                ['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true],
            ];
        $settlements = [];
        foreach ($invoice->payments as $payment) {
            $settlements[] = [
                'date' => $payment->payment_date?->format('d-m-Y') ?: '—',
                'received' => $maySeeFreight ? $this->inr($payment->amount_received) : '—',
                'tds' => $maySeeFreight && DecimalMath::compare($this->moneyStr($payment->tds_amount), '0.00', 2) > 0
                    ? $this->inr($payment->tds_amount)
                    : null,
            ];
        }

        $standardDocument = $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: 'TRANSPORTATION BILL',
            documentNumber: (string) ($invoice->manual_invoice_number ?: $invoice->invoice_number),
            documentDate: $invoice->invoice_date?->format('d-m-Y') ?: '',
            statusBadge: null,
            watermark: $invoice->status->value === 'cancelled' ? 'CANCELLED' : ($banner !== null ? 'SAMPLE' : null),
            gstinOverride: $printGstinOverride,
            pages: [[
                'layout_style' => 'standard_transportation_bill',
                'standard_party_bill' => [
                    'company_name' => $snapshotSupplierName ?? (string) $company->name,
                    'company_address' => $snapshotSupplierAddress ?? PostalAddressFormatter::line(
                        $company->registered_address,
                        $company->city,
                        $company->state,
                        $company->pin,
                    ),
                    'phone' => $phone,
                    'email' => $email,
                    'branch_name' => (string) ($branch->name ?? ''),
                    'customer_name' => (string) ($customer->name ?? '—'),
                    'customer_address' => $customerAddress !== '' ? $customerAddress : '—',
                    'customer_gstin' => (string) ($customer->gstin ?? '—'),
                    'customer_pan' => (string) ($customer->pan ?? '—'),
                    'company_pan' => $snapshotSupplierPan ?? (string) ($company->pan ?? '—'),
                    'company_gstin' => $hideGstDetails ? '' : ($snapshotSupplierGstin ?? '—'),
                    'bill_no' => $this->invoiceBillNumber($invoice),
                    'invoice_number' => (string) $invoice->invoice_number,
                    'manual_invoice_number' => filled($invoice->manual_invoice_number) ? (string) $invoice->manual_invoice_number : null,
                    'bill_date' => $invoice->invoice_date?->format('d-m-Y') ?: '—',
                    'due_date' => $invoice->effectiveDueDate()?->format('d-m-Y') ?: '—',
                    'reverse_charge' => $hideGstDetails ? '' : $this->invoiceReverseChargeLabel($snapshot['tax_liability'] ?? null),
                    'sac_code' => (string) ($snapshot['sac_code'] ?? '996511'),
                    'hide_gst_details' => $hideGstDetails,
                    'document_heading' => $this->gstPrintPolicy->documentHeading($hideGstDetails),
                    'detail_rows' => $detailRows,
                    'lines' => $printLines,
                    'totals' => $totals,
                    'settlements' => $settlements,
                    'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($invoice->invoice_total) : null,
                    'bank_details' => $bankLines,
                    'bank' => $this->defaultCompanyBank($company),
                    'declaration' => $hideGstDetails ? '' : $this->invoiceDeclaration($snapshot['tax_liability'] ?? null),
                    'signatory' => 'For '.($snapshotSupplierName ?? (string) $company->name).' · Authorised Signatory',
                    'invoice_terms' => $this->invoicePrintTerms->textForInvoice($invoice),
                ],
            ]],
            companyNameOverride: $snapshotSupplierName,
            companyPanOverride: $snapshotSupplierPan,
            companyAddressOverride: $snapshotSupplierAddress,
        );
        $standardDocument['invoice_terms'] = $this->invoicePrintTerms->textForInvoice($invoice);
        $standardDocument['header_phone'] = $phone !== '' ? $phone : null;
        $standardDocument['header_email'] = $email !== '' ? $email : null;

        return $standardDocument;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPaymentReceipt(
        Company $company,
        Branch $branch,
        string $subjectType,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
    ): array {
        $brokerPayment = null;

        if ($subjectType === 'broker_invoice_payment' || $subjectType === 'payment_receipt') {
            $brokerPayment = BrokerInvoicePayment::query()
                ->where('company_id', $company->id)
                ->with('brokerInvoice.billingCustomer')
                ->whereHas('brokerInvoice', fn ($q) => $q->where('branch_id', $branch->id))
                ->find($subjectId);
        }

        if ($brokerPayment === null) {
            throw new DocumentPrintException('subject_not_found', 'Payment Receipt not found in this company and branch.');
        }

        $inv = $brokerPayment->brokerInvoice;
        $inv?->loadMissing(['lines.lorryReceipt']);
        $isOwnFleet = $inv !== null && $inv->lines->contains(
            static fn ($line): bool => $line->lorryReceipt->workflow_context->value === 'own_fleet',
        );
        $isPartload = $inv !== null && $inv->lines->contains(
            static fn ($line): bool => $line->lorryReceipt->workflow_context->value === 'partload',
        );
        if ($isOwnFleet) {
            $this->assertCapabilityRead($company, CompanyCapabilities::OWNFLEET_INVOICES);
            $this->assertActorPermission($actor, $company, $branch, PermissionCodes::INVOICE_VIEW);
            $sourceLabel = 'Own Fleet';
        } elseif ($isPartload) {
            $this->assertCapabilityRead($company, CompanyCapabilities::PARTLOAD_INVOICES);
            $this->assertActorPermission($actor, $company, $branch, PermissionCodes::INVOICE_VIEW);
            $sourceLabel = 'Partload';
        } else {
            $this->assertCapabilityRead($company, CompanyCapabilities::BROKER_INVOICES);
            $this->assertActorPermission($actor, $company, $branch, PermissionCodes::BROKER_INVOICE_VIEW);
            $sourceLabel = 'Broker';
        }
        $receiptNo = (string) ($brokerPayment->receipt_number ?: 'BRK-REC-'.strtoupper(substr($brokerPayment->id, 0, 8)));
        $dateStr = $brokerPayment->payment_date?->format('d-m-Y') ?: '';
        $mode = (string) ($brokerPayment->payment_mode ?? '—');
        $ref = (string) ($brokerPayment->reference_number ?? '—');
        $received = $this->moneyStr($brokerPayment->amount_received);
        $tds = $this->moneyStr($brokerPayment->tds_amount);
        $deduction = $this->moneyStr($brokerPayment->deduction_amount);
        $settled = DecimalMath::add($received, DecimalMath::add($tds, $deduction, 2), 2);
        $invoiceNo = (string) ($inv->invoice_number ?? '—');
        $customerName = (string) ($inv->billingCustomer->name ?? '—');
        $balanceDue = $this->moneyStr($inv->balance_due ?? '0.00');
        $remark = $brokerPayment->remark;

        $template = $this->resolver->resolveWithPreview($company, $branch, PrintDocumentType::PaymentReceipt, $previewTemplateKey);

        return $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: 'PAYMENT RECEIPT',
            documentNumber: $receiptNo,
            documentDate: $dateStr,
            statusBadge: strtoupper($sourceLabel),
            watermark: null,
            gstinOverride: null,
            pages: [[
                'meta_pairs' => [
                    ['label' => 'Invoice No', 'value' => $invoiceNo],
                    ['label' => 'Payment Mode', 'value' => strtoupper($mode)],
                    ['label' => 'Reference', 'value' => $ref],
                ],
                'party_boxes' => [[
                    'heading' => 'Received With Thanks From',
                    'lines' => [
                        $customerName,
                        'Against Invoice: '.$invoiceNo,
                    ],
                ]],
                'tables' => [[
                    'heading' => 'Settlement Breakdown',
                    'columns' => [
                        ['label' => 'Component', 'width' => 65, 'align' => 'left'],
                        ['label' => 'Amount', 'width' => 35, 'align' => 'right'],
                    ],
                    'rows' => [
                        ['Amount Received', $maySeeFreight ? $this->inr($received) : 'Restricted'],
                        ['TDS Deducted', $maySeeFreight ? $this->inr($tds) : 'Restricted'],
                        ['Other Deductions / Rebates', $maySeeFreight ? $this->inr($deduction) : 'Restricted'],
                    ],
                ]],
                'summary_rows' => $maySeeFreight ? [
                    ['label' => 'Total Settled', 'value' => $this->inr($settled), 'bold' => true],
                    ['label' => 'Remaining Invoice Balance', 'value' => $this->inr($balanceDue), 'bold' => false],
                ] : [['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true]],
                'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($received) : null,
                'notes' => $this->cleanLines($remark),
                'footer_left' => 'Receipt subject to realization of cheque/NEFT.',
                'footer_right' => 'For '.(string) $company->name,
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDriverSettlement(
        Company $company,
        Branch $branch,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
    ): array {
        // Confidential internal operational settlement — require authenticated actor context.
        if ($actor === null) {
            throw new DocumentPrintException('unauthorized_permission', 'Driver settlement documents require an authenticated authorized user.');
        }

        $this->assertCapabilityRead($company, CompanyCapabilities::OWNFLEET_TRIPS);
        $this->assertActorPermission($actor, $company, $branch, PermissionCodes::TRIP_VIEW);

        $trip = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->with([
                'expenses.category',
                'expenses.paymentMode',
                'lorryReceipt.fromStation',
                'lorryReceipt.toStation',
                'vehicle',
                'driver',
                'primaryDriver',
            ])
            ->find($subjectId);

        if ($trip === null) {
            throw new DocumentPrintException('subject_not_found', 'OwnFleet Trip not found for Driver Settlement.');
        }

        $template = $this->resolver->resolveWithPreview($company, $branch, PrintDocumentType::DriverSettlement, $previewTemplateKey);
        $advances = app(DriverAdvanceService::class)->summaryForBranch($company, $branch, $actor, tripId: $trip->id, maySeeFreight: $maySeeFreight);

        $advTotal = '0.00';
        $settleTotal = '0.00';
        $recoverTotal = '0.00';
        if ($maySeeFreight) {
            foreach ($advances['entries'] as $entry) {
                $amt = $this->moneyStr($entry['amount'] ?? '0.00');
                if (($entry['entry_type'] ?? '') === 'advance') {
                    $advTotal = DecimalMath::add($advTotal, $amt, 2);
                } elseif (($entry['entry_type'] ?? '') === 'settlement') {
                    $settleTotal = DecimalMath::add($settleTotal, $amt, 2);
                } else {
                    $recoverTotal = DecimalMath::add($recoverTotal, $amt, 2);
                }
            }
        }

        $expenseTotal = '0.00';
        $rows = [];
        foreach ($trip->expenses as $exp) {
            $amt = $this->moneyStr($exp->amount);
            $expenseTotal = DecimalMath::add($expenseTotal, $amt, 2);
            $rows[] = [
                $exp->expense_date->format('d-m-Y'),
                (string) ($exp->category->name ?? ($exp->is_diesel ? 'Diesel' : 'Trip Expense')),
                (string) ($exp->paymentMode->name ?? '—'),
                $maySeeFreight ? $this->inr($amt) : 'Restricted',
            ];
        }

        $netDriverBalance = DecimalMath::sub($advTotal, DecimalMath::add($settleTotal, $recoverTotal, 2), 2);
        $driverName = (string) ($trip->primaryDriver->name ?? $trip->driver->name ?? '—');
        $lr = $trip->lorryReceipt;
        $route = $lr !== null
            ? ($lr->fromStation->name ?? $lr->from_text ?? '—').' → '.($lr->toStation->name ?? $lr->to_text ?? '—')
            : '—';

        return $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: 'DRIVER TRIP SETTLEMENT',
            documentNumber: 'TRIP-'.strtoupper(substr($trip->id, 0, 8)),
            documentDate: ($trip->start_at ?? $trip->created_at)?->setTimezone($this->companyTimezone($company))->format('d-m-Y') ?? '',
            statusBadge: strtoupper((string) $trip->status->value),
            watermark: $trip->status->value === 'cancelled' ? 'CANCELLED' : null,
            gstinOverride: null,
            pages: [[
                'meta_pairs' => [
                    ['label' => 'Driver', 'value' => $driverName],
                    ['label' => 'Vehicle', 'value' => (string) ($trip->vehicle->registration_number ?? '—')],
                    ['label' => 'LR Number', 'value' => (string) ($lr->lr_number ?? '—')],
                    ['label' => 'Route', 'value' => $route],
                ],
                'tables' => [[
                    'heading' => 'Trip Expenses',
                    'columns' => [
                        ['label' => 'Date', 'width' => 18, 'align' => 'left'],
                        ['label' => 'Category', 'width' => 38, 'align' => 'left'],
                        ['label' => 'Mode', 'width' => 22, 'align' => 'left'],
                        ['label' => 'Amount', 'width' => 22, 'align' => 'right'],
                    ],
                    'rows' => $rows,
                ]],
                'summary_rows' => $maySeeFreight ? [
                    ['label' => 'Total Trip Expenses', 'value' => $this->inr($expenseTotal), 'bold' => false],
                    ['label' => 'Driver Advances Given', 'value' => $this->inr($advTotal), 'bold' => false],
                    ['label' => 'Driver Settled / Recovered', 'value' => $this->inr(DecimalMath::add($settleTotal, $recoverTotal, 2)), 'bold' => false],
                    ['label' => 'Net Driver Balance', 'value' => $this->inr($netDriverBalance), 'bold' => true],
                ] : [['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true]],
                'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format(ltrim($netDriverBalance, '-')) : null,
                'notes' => [],
                'footer_left' => 'Driver Signature',
                'footer_right' => 'Authorized Fleet Manager · '.(string) $company->name,
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPartloadChallan(
        Company $company,
        Branch $branch,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
    ): array {
        $this->assertCapabilityRead($company, CompanyCapabilities::PARTLOAD_CHALLANS);
        $this->assertActorPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW);

        $challan = PartloadChallan::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->with(['fromStation', 'toStation', 'vehicle', 'driver', 'toAccountParty', 'deliveryAtParty', 'lines.lorryReceipt.consignee', 'lines.toStation'])
            ->find($subjectId);

        if ($challan === null) {
            throw new DocumentPrintException('subject_not_found', 'Partload Challan not found in this company and branch.');
        }

        $challan->loadMissing(['lines.lorryReceipt.goodsRows.goodsType']);
        $challanPreparedBy = $challan->created_by_user_id ? (string) (User::query()->whereKey($challan->created_by_user_id)->value('name') ?? '—') : '—';
        $template = $this->resolver->resolveWithPreview($company, $branch, PrintDocumentType::Challan, $previewTemplateKey);
        $rows = [];
        $totalBookingFreight = DecimalMoney::zero();
        foreach ($challan->lines as $idx => $line) {
            $totalBookingFreight = bcadd($totalBookingFreight, DecimalMoney::normalize($line->freight_amount ?? 0, 2), 2);
            $itemNames = $line->lorryReceipt?->goodsRows
                ?->map(fn ($r) => $r->goods_description ?: $r->goodsType?->name)
                ->filter()
                ->unique()
                ->implode(', ');

            $rows[] = [
                (string) ($idx + 1),
                (string) ($line->lorryReceipt->lr_number ?? '—'),
                (string) ($line->lorryReceipt?->reference_by ?: '—'),
                DisplayNumberFormatter::quantity($line->packages),
                filled($itemNames) ? $itemNames : '—',
                (string) ($line->toStation->name ?? '—'),
                (string) ($line->lorryReceipt->consignee->name ?? '—'),
                DisplayNumberFormatter::printWeightFromKg($line->weight_kg),
                $maySeeFreight ? $this->inr($line->freight_amount) : '—',
            ];
        }

        $crossingFreight = DecimalMoney::normalize($challan->crossing_freight ?? 0, 2);
        $leftTotal = bcadd($totalBookingFreight, $crossingFreight, 2);
        $rightTotal = DecimalMoney::sum([
            $challan->labour_charge ?? 0,
            $challan->kat ?? 0,
            $challan->home_delivery_charge ?? 0,
            $challan->truck_freight ?? 0,
        ], 2);
        $netVal = DecimalMoney::normalize($challan->total_amount ?? 0, 2);
        $drCr = bccomp($netVal, '0', 2) >= 0 ? 'Dr' : 'Cr';

        return $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: 'CHALLAN',
            documentNumber: (string) $challan->challan_number,
            documentDate: $challan->challan_date?->format('d-M-Y') ?: '—',
            statusBadge: strtoupper((string) $challan->status->value),
            watermark: $challan->status->value === 'cancelled' ? 'CANCELLED' : null,
            gstinOverride: null,
            pages: [[
                'meta_pairs' => [
                    ['label' => 'Challan No', 'value' => (string) $challan->challan_number],
                    ['label' => 'Date', 'value' => $challan->challan_date?->format('d-M-Y') ?: '—'],
                    ['label' => 'Truck No', 'value' => (string) ($challan->vehicle->registration_number ?? '—')],
                    ['label' => 'Driver', 'value' => (string) ($challan->driver->name ?? '—')],
                    ['label' => 'From', 'value' => (string) ($challan->fromStation->name ?? '—')],
                    ['label' => 'To', 'value' => (string) ($challan->toStation->name ?? '—')],
                ],
                'tables' => [[
                    'heading' => 'Loaded Bilties',
                    'columns' => [
                        ['label' => 'S.N.', 'width' => 5, 'align' => 'left'],
                        ['label' => 'GR/Bilty No.', 'width' => 11, 'align' => 'left'],
                        ['label' => 'Pvt. Marka', 'width' => 10, 'align' => 'left'],
                        ['label' => 'Nugs', 'width' => 7, 'align' => 'right'],
                        ['label' => 'Item Name', 'width' => 15, 'align' => 'left'],
                        ['label' => 'To Station', 'width' => 13, 'align' => 'left'],
                        ['label' => 'Consignee Name', 'width' => 18, 'align' => 'left'],
                        ['label' => 'Weight', 'width' => 10, 'align' => 'right'],
                        ['label' => 'Freight', 'width' => 11, 'align' => 'right'],
                    ],
                    'rows' => $rows,
                ]],
                'summary_rows' => $maySeeFreight ? [
                    ['label' => 'Total Booking Freight', 'value' => $this->inr($totalBookingFreight), 'bold' => false],
                    ['label' => 'Total Crossing Freight', 'value' => $this->inr($crossingFreight), 'bold' => false],
                    ['label' => 'Total (Booking + Crossing)', 'value' => $this->inr($leftTotal), 'bold' => true],
                    ['label' => 'GST Tax', 'value' => $this->inr($challan->gst_amount), 'bold' => false],
                    ['label' => 'Cash Paid (Cartage/Dalali/PF)', 'value' => $this->inr($challan->cartage_dalali_pf), 'bold' => false],
                    ['label' => 'Paid Bilty', 'value' => $this->inr($challan->paid_amount), 'bold' => false],
                    ['label' => 'Labour', 'value' => $this->inr($challan->labour_charge), 'bold' => false],
                    ['label' => 'Kat', 'value' => $this->inr($challan->kat), 'bold' => false],
                    ['label' => 'Home Delivery', 'value' => $this->inr($challan->home_delivery_charge), 'bold' => false],
                    ['label' => 'Truck Freight', 'value' => $this->inr($challan->truck_freight), 'bold' => false],
                    ['label' => 'Total (Truck + Charges)', 'value' => $this->inr($rightTotal), 'bold' => true],
                    ['label' => 'Cash Receive', 'value' => $this->inr($challan->cash_received), 'bold' => false],
                    ['label' => 'Cash Paid', 'value' => $this->inr($challan->cash_payment), 'bold' => false],
                    ['label' => 'Total Amount (Rs.)', 'value' => $this->absoluteDecimal($netVal).' '.$drCr.' To '.($challan->toAccountParty->name ?? '—'), 'bold' => true],
                ] : [['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true]],
                'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($this->absoluteDecimal($netVal, false)) : null,
                'notes' => $this->cleanLines(
                    'Delivery At: '.($challan->deliveryAtParty?->name ?: ($challan->toStation?->name ?: '—')),
                    'Remark: '.($challan->remark ?: '—'),
                ),
                'footer_left' => 'Signature of Driver or Truck Owner · Loaded By',
                'footer_right' => 'Prepared By: '.$challanPreparedBy.' · For '.(string) $company->name,
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPartloadMainChallan(
        Company $company,
        Branch $branch,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
    ): array {
        $this->assertCapabilityRead($company, CompanyCapabilities::PARTLOAD_MAIN_CHALLANS);
        $this->assertActorPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW);

        $main = PartloadMainChallan::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->with(['fromStation', 'toStation', 'vehicle', 'driver', 'lines.challan.fromStation', 'lines.challan.toStation'])
            ->find($subjectId);

        if ($main === null) {
            throw new DocumentPrintException('subject_not_found', 'Partload Main Challan not found in this company and branch.');
        }

        $main->loadMissing(['toAccountParty']);
        $mainPreparedBy = $main->created_by_user_id ? (string) (User::query()->whereKey($main->created_by_user_id)->value('name') ?? '—') : '—';
        $template = $this->resolver->resolveWithPreview($company, $branch, PrintDocumentType::MainChallan, $previewTemplateKey);

        $rows = [];
        $totalBookingFreight = DecimalMoney::zero();
        foreach ($main->lines as $idx => $line) {
            $ch = $line->challan;
            $paidFrt = DecimalMoney::normalize($ch->paid_amount ?? 0, 2);
            $toPayFrt = DecimalMoney::normalize($ch->to_pay_amount ?? 0, 2);
            $crossing = DecimalMoney::normalize($ch->crossing_freight ?? 0, 2);
            $labour = DecimalMoney::normalize($ch->labour_charge ?? 0, 2);
            $kat = DecimalMoney::normalize($ch->kat ?? 0, 2);
            $hd = DecimalMoney::normalize($ch->home_delivery_charge ?? 0, 2);
            $labCro = bcadd($labour, $crossing, 2);
            $katHd = bcadd($kat, $hd, 2);
            $balFrt = bcsub(bcadd($toPayFrt, $crossing, 2), bcadd($labour, bcadd($kat, $hd, 2), 2), 2);
            $totalBookingFreight = bcadd($totalBookingFreight, bcadd($paidFrt, $toPayFrt, 2), 2);

            $rows[] = [
                (string) ($idx + 1),
                (string) ($ch->challan_number ?? '—'),
                (string) ($ch->toStation->name ?? '—'),
                DisplayNumberFormatter::quantity($ch->total_packages ?? 0),
                DisplayNumberFormatter::printWeightFromKg($ch->total_weight_kg ?? 0),
                $maySeeFreight ? $this->inr($paidFrt) : '—',
                $maySeeFreight ? $this->inr($toPayFrt) : '—',
                $maySeeFreight ? $labCro : '—',
                $maySeeFreight ? $katHd : '—',
                $maySeeFreight ? $this->inr($balFrt) : '—',
            ];
        }

        $effectiveCrossing = DecimalMoney::normalize($main->crossing_freight, 2);
        $leftTotal = bcadd($totalBookingFreight, $effectiveCrossing, 2);
        $rightTotal = DecimalMoney::sum([
            $main->labour_charge ?? 0,
            $main->kat ?? 0,
            $main->home_delivery_charge ?? 0,
            $main->truck_freight ?? 0,
        ], 2);
        $netVal = DecimalMoney::normalize($main->total_amount ?? 0, 2);
        $drCr = bccomp($netVal, '0', 2) >= 0 ? 'Dr' : 'Cr';

        return $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: 'MAIN CHALLAN',
            documentNumber: (string) $main->main_challan_number,
            documentDate: $main->main_challan_date?->format('d-M-Y') ?: '—',
            statusBadge: strtoupper((string) $main->status->value),
            watermark: $main->status->value === 'cancelled' ? 'CANCELLED' : null,
            gstinOverride: null,
            pages: [[
                'meta_pairs' => [
                    ['label' => 'Main Challan No', 'value' => (string) $main->main_challan_number],
                    ['label' => 'Date', 'value' => $main->main_challan_date?->format('d-M-Y') ?: '—'],
                    ['label' => 'Truck No', 'value' => (string) ($main->vehicle->registration_number ?? '—')],
                    ['label' => 'Driver', 'value' => (string) ($main->driver->name ?? '—')],
                    ['label' => 'From', 'value' => (string) ($main->fromStation->name ?? '—')],
                    ['label' => 'To', 'value' => (string) ($main->toStation->name ?? '—')],
                ],
                'tables' => [[
                    'heading' => 'Included Loading Challans',
                    'columns' => [
                        ['label' => 'S.N.', 'width' => 5, 'align' => 'left'],
                        ['label' => 'Challan No.', 'width' => 12, 'align' => 'left'],
                        ['label' => 'To Station', 'width' => 14, 'align' => 'left'],
                        ['label' => 'Nugs', 'width' => 7, 'align' => 'right'],
                        ['label' => 'Weight', 'width' => 10, 'align' => 'right'],
                        ['label' => 'Paid Frt', 'width' => 11, 'align' => 'right'],
                        ['label' => 'To Pay Frt', 'width' => 11, 'align' => 'right'],
                        ['label' => 'Lab/Cro', 'width' => 9, 'align' => 'right'],
                        ['label' => 'Kat/HD', 'width' => 9, 'align' => 'right'],
                        ['label' => 'Balance Frt', 'width' => 12, 'align' => 'right'],
                    ],
                    'rows' => $rows,
                ]],
                'summary_rows' => $maySeeFreight ? [
                    ['label' => 'Total Booking Freight', 'value' => $this->inr($totalBookingFreight), 'bold' => false],
                    ['label' => 'Total Crossing Freight', 'value' => $this->inr($effectiveCrossing), 'bold' => false],
                    ['label' => 'Total (Booking + Crossing)', 'value' => $this->inr($leftTotal), 'bold' => true],
                    ['label' => 'GST Tax', 'value' => $this->inr($main->gst_amount), 'bold' => false],
                    ['label' => 'Cash Paid (Cartage/Dalali/PF)', 'value' => $this->inr($main->cartage_dalali_pf), 'bold' => false],
                    ['label' => 'Paid Bilty', 'value' => $this->inr($main->paid_amount), 'bold' => false],
                    ['label' => 'Labour', 'value' => $this->inr($main->labour_charge), 'bold' => false],
                    ['label' => 'Kat', 'value' => $this->inr($main->kat), 'bold' => false],
                    ['label' => 'Home Delivery', 'value' => $this->inr($main->home_delivery_charge), 'bold' => false],
                    ['label' => 'Truck Freight', 'value' => $this->inr($main->truck_freight), 'bold' => false],
                    ['label' => 'Total (Truck + Charges)', 'value' => $this->inr($rightTotal), 'bold' => true],
                    ['label' => 'Cash Receive', 'value' => $this->inr($main->cash_received), 'bold' => false],
                    ['label' => 'Cash Paid', 'value' => $this->inr($main->cash_paid), 'bold' => false],
                    ['label' => 'Total Amount (Rs.)', 'value' => $this->absoluteDecimal($netVal).' '.$drCr.' To '.($main->toAccountParty->name ?? '—'), 'bold' => true],
                ] : [['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true]],
                'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($this->absoluteDecimal($netVal, false)) : null,
                'notes' => $this->cleanLines('Remark: '.($main->remark ?: '—')),
                'footer_left' => 'Signature of Driver or Truck Owner · Loaded By',
                'footer_right' => 'Prepared By: '.$mainPreparedBy.' · For '.(string) $company->name,
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPartloadDeliveryReceipt(
        Company $company,
        Branch $branch,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
    ): array {
        $this->assertCapabilityRead($company, CompanyCapabilities::PARTLOAD_DELIVERY_RECEIPTS);
        $this->assertActorPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_VIEW);

        $dr = PartloadDeliveryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->with(['consignee', 'dueFromParty', 'lorryReceipt.consignor', 'lorryReceipt.fromStation', 'lorryReceipt.toStation', 'lorryReceipt.goodsRows.goodsType'])
            ->find($subjectId);

        if ($dr === null) {
            throw new DocumentPrintException('subject_not_found', 'Partload Delivery Receipt not found in this company and branch.');
        }

        $dr->loadMissing(['inwardLine.inwardRegister']);
        $template = $this->resolver->resolveWithPreview($company, $branch, PrintDocumentType::DeliveryReceipt, $previewTemplateKey);
        $lr = $dr->lorryReceipt;
        $inward = $dr->inwardLine;
        $grNumber = $lr !== null && $lr->lr_number !== '' ? $lr->lr_number : '—';
        $fromStation = $lr?->fromStation?->name ?: '—';
        $toStation = $lr?->toStation?->name ?: '—';
        $consignorName = $lr?->consignor?->name ?: '—';
        $bookedBasis = $lr?->freight_payment_term?->label();
        if (($bookedBasis === null || $bookedBasis === '') && $inward !== null && $inward->basis_of_booking !== null && $inward->basis_of_booking !== '') {
            $bookedBasis = $inward->basis_of_booking;
        }
        $basisOfBooking = strtoupper($bookedBasis ?? match ($dr->payment_mode) {
            PartloadDeliveryPaymentMode::Due => 'TO PAY',
            PartloadDeliveryPaymentMode::Cash, PartloadDeliveryPaymentMode::Bank => 'PAID',
        });
        $receiptFinal = DecimalMoney::normalize($dr->final_amount ?? 0, 2);
        $receiptCartage = DecimalMoney::normalize($dr->cartage_charge ?? 0, 2);
        $receiptTotalExclCarriage = bccomp($receiptFinal, $receiptCartage, 2) > 0
            ? bcsub($receiptFinal, $receiptCartage, 2)
            : DecimalMoney::zero();
        $preparedBy = $dr->created_by_user_id ? (string) (User::query()->whereKey($dr->created_by_user_id)->value('name') ?? '—') : '—';

        if ($maySeeFreight) {
            $chargeRows = [
                ['Basis of Booking', $basisOfBooking],
                ['Freight', $this->inr($dr->freight)],
                ['Handling Charge', $this->inr($dr->handling_charge)],
                ['Delivery Charge', $this->inr($dr->delivery_charge)],
                ['Stationery Charge', $this->inr($dr->stationery_charge)],
                ['Demurrage', $this->inr($dr->demurrage)],
                ['Other Charge', $this->inr($dr->other_charge)],
                ['Less', $this->inr($dr->less_amount)],
            ];
            if (bccomp(DecimalMoney::normalize($dr->gst_amount, 2), '0', 2) > 0) {
                $chargeRows[] = ['GST ('.DisplayNumberFormatter::percent($dr->gst_rate).'%)', $this->inr($dr->gst_amount)];
            }
        } else {
            $chargeRows = [['Delivery Financial Details', 'Restricted']];
        }

        return $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: 'DELIVERY RECEIPT / GATE PASS',
            documentNumber: (string) $dr->dr_number,
            documentDate: $dr->dr_date?->format('d/m/Y') ?: '—',
            statusBadge: $basisOfBooking,
            watermark: $dr->status === 'cancelled' ? 'CANCELLED' : null,
            gstinOverride: null,
            pages: [[
                'meta_pairs' => [
                    ['label' => 'G.R. No', 'value' => $grNumber],
                    ['label' => 'Route', 'value' => $fromStation.' → '.$toStation],
                    ['label' => 'Payment Mode', 'value' => (string) $dr->payment_mode->label()],
                    ['label' => 'Haste Name', 'value' => (string) ($dr->haste ?: ($inward?->private_marka ?: '—'))],
                ],
                'party_boxes' => [[
                    'heading' => 'Delivered To (Consignee)',
                    'lines' => [
                        (string) ($dr->consignee->name ?? '—'),
                        'Consignor: '.$consignorName,
                        $dr->dueFromParty ? 'Due From: '.$dr->dueFromParty->name : '',
                    ],
                ]],
                'tables' => [[
                    'heading' => 'Delivery Charge Particulars',
                    'columns' => [
                        ['label' => 'Particulars', 'width' => 68, 'align' => 'left'],
                        ['label' => 'Amount', 'width' => 32, 'align' => 'right'],
                    ],
                    'rows' => $chargeRows,
                ]],
                'summary_rows' => $maySeeFreight ? [
                    ['label' => 'Delivery Receipt Total', 'value' => $this->inr($receiptTotalExclCarriage), 'bold' => true],
                    ['label' => 'Carriage Charge (Gate Pass)', 'value' => $this->inr($dr->cartage_charge), 'bold' => false],
                    ['label' => 'Gate Pass Grand Total', 'value' => $this->inr($dr->final_amount), 'bold' => true],
                ] : [['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true]],
                'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($dr->final_amount) : null,
                'notes' => $this->cleanLines($dr->remark),
                'footer_left' => 'Consignee Gate Pass Signature',
                'footer_right' => 'Prepared By: '.$preparedBy.' · For '.(string) $company->name,
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAccountingVoucher(
        Company $company,
        Branch $branch,
        string $subjectId,
        ?User $actor,
        bool $maySeeFreight,
        ?string $previewTemplateKey,
    ): array {
        // Confidential internal accounting voucher — require authenticated actor context.
        if ($actor === null) {
            throw new DocumentPrintException('unauthorized_permission', 'Accounting vouchers require an authenticated authorized user.');
        }

        $this->assertCapabilityRead($company, CompanyCapabilities::ACCOUNTING);
        $this->assertActorPermission($actor, $company, $branch, PermissionCodes::BRANCH_ACCOUNTING_VIEW);

        $voucher = AccountingVoucher::query()
            ->where('company_id', $company->id)
            ->where(function ($q) use ($branch): void {
                $q->where('branch_id', $branch->id)->orWhereNull('branch_id');
            })
            ->with(['lines.ledger', 'postedBy'])
            ->find($subjectId);

        if ($voucher === null) {
            throw new DocumentPrintException('subject_not_found', 'Accounting Voucher not found in this company and branch.');
        }

        $template = $this->resolver->resolveWithPreview($company, $branch, PrintDocumentType::AccountingVoucher, $previewTemplateKey);
        $rows = [];
        foreach ($voucher->lines as $idx => $line) {
            $rows[] = [
                (string) ($idx + 1),
                (string) ($line->ledger->name ?? 'Ledger'),
                (string) ($line->narration ?? ''),
                $maySeeFreight ? $this->inr($line->debit_amount) : 'Restricted',
                $maySeeFreight ? $this->inr($line->credit_amount) : 'Restricted',
            ];
        }

        return $this->assembleDocumentShell(
            company: $company,
            branch: $branch,
            freightVisible: $maySeeFreight,
            template: $template,
            title: strtoupper($voucher->voucher_type->label()).' VOUCHER',
            documentNumber: (string) $voucher->voucher_number,
            documentDate: $voucher->voucher_date->format('d-m-Y'),
            statusBadge: strtoupper((string) $voucher->status->value),
            watermark: $voucher->status->value === 'reversed' ? 'REVERSED' : null,
            gstinOverride: null,
            pages: [[
                'meta_pairs' => [
                    ['label' => 'Voucher Type', 'value' => $voucher->voucher_type->label()],
                    ['label' => 'Posted By', 'value' => (string) ($voucher->postedBy->name ?? 'System')],
                    ['label' => 'Status', 'value' => strtoupper((string) $voucher->status->value)],
                ],
                'tables' => [[
                    'heading' => 'General Ledger Entries',
                    'columns' => [
                        ['label' => '#', 'width' => 6, 'align' => 'left'],
                        ['label' => 'Account / Ledger', 'width' => 30, 'align' => 'left'],
                        ['label' => 'Line Narration', 'width' => 30, 'align' => 'left'],
                        ['label' => 'Debit', 'width' => 17, 'align' => 'right'],
                        ['label' => 'Credit', 'width' => 17, 'align' => 'right'],
                    ],
                    'rows' => $rows,
                ]],
                'summary_rows' => $maySeeFreight ? [
                    ['label' => 'Total Debit', 'value' => $this->inr($voucher->total_debit), 'bold' => true],
                    ['label' => 'Total Credit', 'value' => $this->inr($voucher->total_credit), 'bold' => true],
                ] : [['label' => 'Financial Figures', 'value' => 'Restricted', 'bold' => true]],
                'amount_in_words' => $maySeeFreight ? IndianAmountInWords::format($voucher->total_debit) : null,
                'notes' => $this->cleanLines($voucher->narration),
                'footer_left' => 'Prepared / Checked By',
                'footer_right' => 'Authorized Accounts Signatory · '.(string) $company->name,
            ]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSubscriptionInvoice(
        Company $company,
        string $subjectId,
        ?User $actor,
        bool $allowInternalUnapproved,
    ): array {
        $isAuthorizedInternalBilling = $actor !== null
            && $actor->isInternal()
            && (
                $this->authorizer->allowsInternal($actor, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_VIEW)
                || $this->authorizer->allowsInternal($actor, PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE)
            );
        if ($actor !== null
            && ! $isAuthorizedInternalBilling
            && (int) $actor->id !== (int) $company->owner_user_id) {
            throw new DocumentPrintException('unauthorized_permission', 'Only the Company Owner or authorized billing staff may access subscription invoices.');
        }

        $invoice = SubscriptionInvoice::query()
            ->where('company_id', $company->id)
            ->find($subjectId);

        if ($invoice === null) {
            throw new DocumentPrintException('subject_not_found', 'Subscription Invoice not found for this company.');
        }

        if (! $invoice->isApprovedForCustomer() && ! $allowInternalUnapproved) {
            throw new DocumentPrintException('unapproved_invoice', 'Subscription invoice is pending approval and cannot be generated as a tax invoice.');
        }

        $presentation = app(SubscriptionInvoiceDocumentService::class)->presentation($invoice);
        $sup = is_array($presentation['supplier'] ?? null) ? $presentation['supplier'] : [];
        $inv = is_array($presentation['invoice'] ?? null) ? $presentation['invoice'] : [];
        $totals = is_array($presentation['totals'] ?? null) ? $presentation['totals'] : [];
        $layout = is_array($presentation['layout'] ?? null) ? $presentation['layout'] : [];
        $layoutSupplier = is_array($layout['supplier'] ?? null) ? $layout['supplier'] : [];
        $layoutCustomer = is_array($layout['customer'] ?? null) ? $layout['customer'] : [];

        $rows = [];
        foreach ($layout['items'] ?? [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $description = implode("\n", array_filter([
                (string) ($item['title'] ?? ''),
                (string) ($item['subtitle'] ?? ''),
                ($item['includes'] ?? []) !== [] ? 'Includes: '.implode(', ', $item['includes']) : null,
            ]));
            $rows[] = [
                $description !== '' ? $description : 'TruckBill Subscription',
                (string) ($item['quantity'] ?? '1'),
                (string) ($item['price'] ?? $this->inr('0.00')),
                (string) ($item['amount'] ?? $this->inr('0.00')),
            ];
        }

        $summaryRows = [];
        foreach ($layout['totals'] ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $summaryRows[] = [
                'label' => rtrim((string) ($row['label'] ?? ''), ':'),
                'value' => (string) ($row['amount'] ?? ''),
                'bold' => (bool) ($row['emphasis'] ?? false),
            ];
        }
        $logoBytes = $this->resolveSubscriptionSupplierLogoBytes($sup);
        $supAddress = implode(', ', array_filter([
            $sup['registered_address'] ?? null,
            $sup['city'] ?? null,
            $sup['state_name'] ?? null,
            $sup['pin_code'] ?? null,
        ]));
        $notes = array_values(array_filter([
            $layout['validity'] ?? null,
            $layout['credit_note_reason'] ?? null,
            $layout['notes_terms'] ?? null,
            is_array($layout['bank'] ?? null) ? 'Bank Details :' : null,
            is_array($layout['bank'] ?? null) ? ($layout['bank']['legal_name_pan'] ?? null) : null,
            is_array($layout['bank'] ?? null) ? ($layout['bank']['account_line'] ?? null) : null,
        ]));

        return [
            'document_type' => 'subscription_invoice',
            'template_key' => 'subscription_tax_invoice',
            'template_name' => (string) ($presentation['document_title'] ?? 'Tax Invoice'),
            'layout_variant' => 'legacy_modern',
            'paper_size' => 'A4',
            'orientation' => 'portrait',
            'resolution' => 'approved_snapshot',
            'title' => (string) ($layout['heading'] ?? 'TAX INVOICE'),
            'document_number' => (string) ($layout['invoice_number'] ?? $inv['invoice_number'] ?? $invoice->id),
            'document_date' => (string) ($inv['invoice_date'] ?? ''),
            'status_badge' => strtoupper((string) ($inv['status'] ?? 'issued')),
            'watermark' => ! ($presentation['is_approved'] ?? false)
                ? 'PENDING APPROVAL'
                : ($invoice->document_type === 'credit_note' ? 'CREDIT NOTE' : null),
            'company' => [
                'name' => (string) ($layoutSupplier['legal_name'] ?? $sup['legal_name'] ?? 'TruckBill Platform'),
                'address' => $supAddress,
                'gstin' => (string) ($sup['gstin'] ?? ''),
                'pan' => (string) ($sup['pan'] ?? ''),
                'contact' => (string) ($layoutSupplier['phone'] ?? $sup['contact_number'] ?? ''),
                'logo_bytes' => $logoBytes,
                'signature_bytes' => null,
            ],
            'pages' => [[
                'header_banner' => $presentation['banner'] ?? null,
                'meta_pairs' => [
                    ['label' => 'Invoice Number', 'value' => (string) ($layout['invoice_number'] ?? '—')],
                    ['label' => 'Invoice Date', 'value' => (string) ($layout['invoice_date'] ?? '—')],
                    ['label' => 'SAC Code', 'value' => (string) ($layout['sac_code'] ?? '998315')],
                ],
                'party_boxes' => [[
                    'heading' => 'BILL TO',
                    'lines' => array_values(array_filter([
                        (string) ($layoutCustomer['name_line'] ?? $company->name),
                        $layoutCustomer['contact_person'] ?? null,
                        ...((array) ($layoutCustomer['address_lines'] ?? [])),
                        $layoutCustomer['phone'] ?? null,
                        $layoutCustomer['email'] ?? null,
                    ])),
                ]],
                'tables' => [[
                    'heading' => 'Items',
                    'columns' => [
                        ['label' => 'Items', 'width' => 52, 'align' => 'left'],
                        ['label' => 'Quantity', 'width' => 14, 'align' => 'right'],
                        ['label' => 'Price', 'width' => 17, 'align' => 'right'],
                        ['label' => 'Amount', 'width' => 17, 'align' => 'right'],
                    ],
                    'rows' => $rows,
                ]],
                'summary_rows' => $summaryRows,
                'amount_in_words' => IndianAmountInWords::format($totals['amount'] ?? '0.00'),
                'notes' => $notes,
                'footer_left' => (string) ($layout['footer_label'] ?? 'Tax Invoice'),
                'footer_right' => (string) ($layoutSupplier['legal_name'] ?? $sup['legal_name'] ?? 'TruckBill Platform'),
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $template
     * @param  list<array<string, mixed>>  $pages
     * @return array<string, mixed>
     */
    private function assembleDocumentShell(
        Company $company,
        Branch $branch,
        array $template,
        string $title,
        string $documentNumber,
        string $documentDate,
        ?string $statusBadge,
        ?string $watermark,
        ?string $gstinOverride,
        array $pages,
        ?string $companyNameOverride = null,
        ?string $companyPanOverride = null,
        ?string $companyAddressOverride = null,
        bool $freightVisible = true,
    ): array {
        $companyAddress = $companyAddressOverride ?? PostalAddressFormatter::line(
            $company->registered_address,
            $company->city,
            $company->state,
            $company->pin,
        );

        return [
            'document_type' => $template['document_type'],
            'template_key' => $template['template_key'],
            'template_name' => $template['template_name'],
            'layout_variant' => $template['layout_variant'],
            'paper_size' => $template['paper_size'],
            'orientation' => $template['orientation'],
            'resolution' => $template['resolution'],
            'freight_visible' => $freightVisible,
            'title' => $title,
            'document_number' => $documentNumber,
            'document_date' => $documentDate,
            'status_badge' => $statusBadge,
            'watermark' => $watermark,
            'company' => [
                'name' => $companyNameOverride ?? (string) $company->name,
                'address' => $companyAddress,
                'city' => (string) ($company->city ?? ''),
                'state' => (string) ($company->state ?? ''),
                'pin' => (string) ($company->pin ?? ''),
                'branch_line' => 'Branch: '.$branch->name.($branch->address ? ' · '.$branch->address : ''),
                'gstin' => $gstinOverride ?? (string) ($company->gstin ?? ''),
                'pan' => $companyPanOverride ?? (string) ($company->pan ?? ''),
                'contact' => (string) ($branch->contact_number ?: ($company->mobile ?? '')),
                'mobile' => (string) ($branch->contact_number ?: ($company->mobile ?? '')),
                'logo_bytes' => (($template['options']['show_company_logo'] ?? true) || (($template['template_key'] ?? null) === 'partload_bilingual' && ($template['options']['show_logo_watermark'] ?? true)))
                    ? $this->loadCompanyImageBytes(
                        $company->id,
                        (! $branch->use_company_logo && $branch->logo_file_id !== null)
                            ? $branch->logo_file_id
                            : $company->logo_file_id,
                    )
                    : null,
                'signature_bytes' => $this->loadCompanyImageBytes($company->id, $company->signature_file_id),
            ],
            'options' => $template['options'] ?? [
                'show_invocation' => true,
                'show_logo_watermark' => true,
                'show_company_logo' => true,
            ],
            'pages' => $pages,
        ];
    }

    /**
     * @return list<string>
     */
    private function defaultCompanyBankLines(Company $company): array
    {
        $bank = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('account_kind', 'bank')
            ->where('is_active', true)
            ->orderByDesc('id')
            ->first(['name', 'account_holder_name', 'bank_name', 'account_number', 'ifsc']);

        if ($bank === null) {
            return [];
        }

        return array_values(array_filter([
            'A/c Name: '.($bank->account_holder_name ?: $bank->name),
            $bank->bank_name ? 'Bank: '.$bank->bank_name : null,
            $bank->account_number ? 'A/c No: '.$bank->account_number : null,
            $bank->ifsc ? 'IFSC: '.$bank->ifsc : null,
        ]));
    }

    private function loadCompanyImageBytes(string $companyId, ?string $storedFileId): ?string
    {
        if (! filled($storedFileId)) {
            return null;
        }

        $file = StoredFile::query()->whereKey((string) $storedFileId)->first();
        if ($file === null || $file->company_id !== $companyId || ! $this->isPrintImageMime($file->mime_type)) {
            return null;
        }

        $loaded = $this->files->readCompanyFileBytes($file, $companyId);

        return $loaded['contents'] ?? null;
    }

    private function isPrintImageMime(mixed $mime): bool
    {
        return in_array((string) $mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'], true);
    }

    /**
     * @param  array<string, mixed>  $supplier
     */
    private function resolveSubscriptionSupplierLogoBytes(array $supplier): ?string
    {
        $snapDisk = $supplier['logo_snapshot_disk'] ?? null;
        $snapPath = $supplier['logo_snapshot_path'] ?? null;
        if (is_string($snapDisk) && is_string($snapPath) && $snapPath !== '' && Storage::disk($snapDisk)->exists($snapPath)) {
            $raw = Storage::disk($snapDisk)->get($snapPath);
            if ($raw !== null) {
                return $raw;
            }
        }

        if (filled($supplier['logo_stored_file_id'] ?? null)) {
            $file = StoredFile::query()->whereKey((string) $supplier['logo_stored_file_id'])->first();
            if ($file !== null) {
                $loaded = $this->files->readPlatformFileBytes($file);
                if ($loaded !== null) {
                    return $loaded['contents'];
                }
            }
        }

        return null;
    }

    private function assertCapabilityRead(Company $company, string $capability): void
    {
        if (! $this->capabilities->allowsRead($company, $capability)) {
            throw new DocumentPrintException('entitlement_denied', $this->capabilities->denyMessage($company, $capability));
        }
    }

    private function assertActorPermission(?User $actor, Company $company, Branch $branch, string $permissionCode): void
    {
        if ($actor === null) {
            return;
        }

        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, $permissionCode, $company, $branch)) {
            throw new DocumentPrintException('unauthorized_permission', 'Not authorized to render or download this document.');
        }
    }

    private function maySeeFreight(User $actor, Company $company, Branch $branch): bool
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return true;
        }

        return $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
    }

    private function companyTimezone(Company $company): string
    {
        return filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata';
    }

    private function absoluteDecimal(string $decimal, bool $grouped = true): string
    {
        $absolute = str_starts_with($decimal, '-') ? substr($decimal, 1) : $decimal;
        if (! $grouped) {
            return $absolute;
        }

        [$whole, $fraction] = array_pad(explode('.', $absolute, 2), 2, '00');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0');
        $groupedWhole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) ?? $whole;

        return $groupedWhole.'.'.$fraction;
    }

    private function moneyStr(mixed $value): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return '0.00';
        }

        return DecimalMath::of((string) $value, 2);
    }

    private function inr(mixed $value): string
    {
        return DisplayNumberFormatter::amount($value);
    }

    private function invoiceBillNumber(BrokerInvoice $invoice): string
    {
        $number = (string) $invoice->invoice_number;
        if (filled($invoice->manual_invoice_number)) {
            $number .= ' ('.$invoice->manual_invoice_number.')';
        }

        return $number;
    }

    private function invoiceReverseChargeLabel(mixed $taxLiability): string
    {
        $liability = is_string($taxLiability) ? strtolower(trim($taxLiability)) : '';
        if ($liability === '') {
            return 'Yes (RCM)';
        }

        return in_array($liability, ['rcm', 'reverse_charge'], true) ? 'Yes' : 'No';
    }

    private function invoiceDeclaration(mixed $taxLiability): string
    {
        $liability = is_string($taxLiability) ? strtolower(trim($taxLiability)) : '';
        $reverse = $liability === '' || in_array($liability, ['rcm', 'reverse_charge'], true);

        return 'Declaration: Services classified under SAC 996511 (Goods Transport Agency). '
            .($reverse
                ? 'GST under Reverse Charge Mechanism is payable by the recipient.'
                : 'GST charged under Forward Charge as applicable.');
    }

    /**
     * @return array{bank_name: string, account_name: string, account_number: string, ifsc: string}|null
     */
    private function defaultCompanyBank(Company $company): ?array
    {
        $bank = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('account_kind', 'bank')
            ->where('is_active', true)
            ->orderByDesc('id')
            ->first(['name', 'account_holder_name', 'bank_name', 'account_number', 'ifsc']);

        if ($bank === null) {
            return null;
        }

        return [
            'bank_name' => (string) ($bank->bank_name ?: $bank->account_holder_name ?: $bank->name ?: ''),
            'account_name' => (string) ($bank->account_holder_name ?: $bank->name ?: $company->name),
            'account_number' => (string) ($bank->account_number ?: ''),
            'ifsc' => (string) ($bank->ifsc ?: ''),
        ];
    }

    private function invoiceLineCaption(string $lrNumber, mixed $clientReferenceNumber, mixed $memoNumber): string
    {
        $label = InvoicePrintBiltyLabel::format(
            $lrNumber,
            is_string($clientReferenceNumber) ? $clientReferenceNumber : null,
        );
        $memo = is_string($memoNumber) ? trim($memoNumber) : '';

        return $memo === '' ? $label : $label."\nMemo: ".$memo;
    }

    /**
     * @return list<array{label: string, value: string, bold?: bool}>
     */
    private function standardInvoiceSummaryRows(BrokerInvoice $invoice, bool $hideGstDetails, string $tdsTotal): array
    {
        $rows = [];
        $footing = app(CustomerInvoiceTaxFooting::class)->build($invoice, $invoice->charges, $hideGstDetails);
        foreach ($footing['rows'] as $row) {
            $label = $row['label'];
            if (filled($row['rate'])) {
                $label .= ' ('.$this->invoicePercent((string) $row['rate']).')';
            }
            $rows[] = [
                'label' => $label,
                'value' => $this->inr($row['amount']),
                'bold' => $row['kind'] === 'grand_total',
            ];
        }
        $rows[] = [
            'label' => 'Received / Customer TDS',
            'value' => $this->inr($invoice->amount_received).' / '.$this->inr($tdsTotal),
        ];
        $rows[] = [
            'label' => 'Balance Due',
            'value' => $this->inr($invoice->balance_due),
            'bold' => true,
        ];

        return $rows;
    }

    private function invoicePercent(string $rate): string
    {
        $formatted = rtrim(rtrim(number_format((float) $rate, 2, '.', ''), '0'), '.');

        return $formatted.'%';
    }

    /**
     * @return array{label: string, value: string}|null
     */
    private function ownFleetDeclaredValuePair(LorryReceipt $lr): ?array
    {
        if ($lr->workflow_context !== LrWorkflowContext::OwnFleet) {
            return null;
        }

        $declaredValue = app(OwnFleetBiltyDeclaredValue::class)->formatted($lr);

        return $declaredValue === null
            ? null
            : ['label' => 'Declared Value', 'value' => $declaredValue];
    }

    private function moneyPlain(mixed $value): string
    {
        return number_format((float) $this->moneyStr($value), 2, '.', ',');
    }

    private function shortPlaceLabel(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '—';
        }

        foreach ([',', '·', '|', ' - ', ' / '] as $separator) {
            if (str_contains($value, $separator)) {
                $value = trim(explode($separator, $value, 2)[0]);
                break;
            }
        }

        return $value !== '' ? $value : '—';
    }

    /**
     * @return list<string>
     */
    private function cleanLines(mixed ...$lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if ($line === null) {
                continue;
            }
            $str = trim((string) $line);
            if ($str !== '') {
                $out[] = $str;
            }
        }

        return $out;
    }

    private function gstPayableByNote(LorryReceipt $lr, Company $company, Branch $branch): ?string
    {
        $resolved = app(BiltyGstPayableBy::class)->resolve($lr, $company, $branch);
        if (! $resolved['applicable'] || $resolved['print_display'] === '') {
            return null;
        }

        return 'GST Payable By: '.$resolved['print_display'];
    }
}
