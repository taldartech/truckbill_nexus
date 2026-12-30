<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Pdf\UnifiedPdfRenderer;
use App\Models\Company;
use App\Support\Files\PrivateFileService;
use App\Support\Files\StoredFile;
use App\Support\Formatting\DisplayNumberFormatter;
use InvalidArgumentException;

/**
 * Renders in-memory sample document previews for the Owner Print Configuration UI
 * using UnifiedPdfRenderer — zero transaction queries or database mutations.
 */
final class DocumentSamplePreviewService
{
    public function __construct(
        private readonly PrintTemplateRegistry $registry,
        private readonly PrintTemplateResolver $resolver,
        private readonly UnifiedPdfRenderer $renderer,
    ) {}

    /**
     * Render exact HTML preview for cloned Broker/OwnFleet templates (matching source Blade layouts 1:1),
     * or null to fall back to PDF preview for standard Nexus templates.
     *
     * @param  list<array{key: string, enabled: bool, show_freight?: bool}>|null  $copies
     */
    public function renderSampleHtml(
        ?Company $company,
        string $documentType,
        string $templateKey,
        string $paperSize,
        string $orientation,
        ?array $copies = null,
        ?string $copyKey = null,
        ?bool $withFreight = null,
        ?bool $showCompanyLogo = null,
        ?bool $showLogoWatermark = null,
        ?bool $invoiceTermsEnabled = null,
        ?string $invoiceTerms = null,
        mixed $invoicePrintPhone = null,
        mixed $invoicePrintEmail = null,
    ): ?string {
        $type = $this->registry->normalizeType($documentType);
        $document = $this->registry->document($type);
        if ($document['is_report']) {
            throw new InvalidArgumentException('Reports cannot be previewed in Print Configuration.');
        }

        $template = $this->registry->templateDefinition($type, $templateKey);
        if ($template === null) {
            throw new InvalidArgumentException('Unknown template selection.');
        }

        $viewName = match ([$type, $template['key']]) {
            [PrintDocumentType::LorryHire->value, 'broker_challan_hindi'] => 'print.template.broker-challan-hindi',
            [PrintDocumentType::LorryHire->value, 'broker_challan_english'] => 'print.template.broker-challan-english',
            [PrintDocumentType::OwnfleetBilty->value, 'ownfleet_bilty'] => 'print.template.ownfleet-bilty',
            [PrintDocumentType::OwnfleetBilty->value, 'ownfleet_bilty_gst'] => 'print.template.ownfleet-bilty-gst',
            [PrintDocumentType::BrokerBilty->value, 'broker_classic'] => 'print.template.broker-classic-lr',
            [PrintDocumentType::PartloadBilty->value, 'partload'] => 'print.template.partload-bilty',
            [PrintDocumentType::PartloadBilty->value, 'partload_bilingual'] => 'print.template.partload-bilingual',
            [PrintDocumentType::CustomerInvoice->value, 'standard'] => 'print.template.standard-invoice',
            [PrintDocumentType::CustomerInvoice->value, 'emerald'] => 'print.template.standard-invoice',
            [PrintDocumentType::CustomerInvoice->value, 'partload'] => 'print.template.standard-invoice',
            [PrintDocumentType::CustomerInvoice->value, 'broker_classic'] => 'print.template.broker-classic-invoice',
            [PrintDocumentType::CustomerInvoice->value, 'legacy_modern'] => 'print.template.legacy-modern-invoice',
            [PrintDocumentType::CustomerInvoice->value, 'legacy_compact'] => 'print.template.legacy-compact-invoice',
            [PrintDocumentType::VoucherPayment->value, 'standard'] => 'print.template.standard-voucher',
            [PrintDocumentType::MemoPod->value, 'broker_classic'] => 'print.template.broker-classic-memo',
            [PrintDocumentType::Challan->value, 'partload_challan'] => 'print.template.partload-challan',
            [PrintDocumentType::MainChallan->value, 'partload_main_challan'] => 'print.template.partload-main-challan',
            [PrintDocumentType::DeliveryReceipt->value, 'partload_delivery_receipt'] => 'print.template.partload-delivery-receipt',
            default => null,
        };

        if ($viewName === null) {
            return null;
        }

        $paper = strtoupper(trim($paperSize));
        if (! in_array($paper, $template['supported_paper_sizes'], true)) {
            throw new InvalidArgumentException("Paper size [{$paper}] is not supported by the selected template.");
        }

        $orient = strtolower(trim($orientation));
        if (! in_array($orient, $template['supported_orientations'], true)) {
            throw new InvalidArgumentException("Orientation [{$orient}] is not supported by the selected template.");
        }

        $resolved = $company !== null
            ? $this->resolver->resolveWithPreview(
                company: $company,
                branch: null,
                documentType: $type,
                previewKey: $templateKey,
                previewPaperSize: $paper,
                previewOrientation: $orient,
                previewCopies: $copies,
            )
            : $this->resolveWithoutCompany($document, $template, $paper, $orient, $copies);

        $enabledCopies = $resolved['enabled_copies'];
        if ($document['supports_copy_config'] && $copyKey !== null && $copyKey !== '') {
            $filtered = array_values(array_filter(
                $enabledCopies,
                fn (array $copy): bool => $copy['key'] === $copyKey,
            ));
            if ($filtered === []) {
                throw new InvalidArgumentException("Selected copy [{$copyKey}] is not enabled.");
            }
            $enabledCopies = $filtered;
        }

        $printWithFreight = $document['supports_freight_visibility']
            ? ($withFreight ?? true)
            : true;

        $copyRows = array_map(
            fn (array $copy): array => [
                'key' => $copy['key'],
                'label' => $copy['label'],
                'show_money' => ! $resolved['supports_freight_visibility'] || ((bool) $copy['show_freight'] && $printWithFreight),
            ],
            $enabledCopies,
        );

        $effectiveShowCompanyLogo = $showCompanyLogo
            ?? (bool) ($resolved['options']['show_company_logo'] ?? true);
        $effectiveShowLogoWatermark = $showLogoWatermark
            ?? (bool) ($resolved['options']['show_logo_watermark'] ?? true);
        $logoDataUri = ($effectiveShowCompanyLogo || $effectiveShowLogoWatermark)
            ? $this->resolveCompanyLogoDataUri($company)
            : null;
        $companyIdentity = $this->sampleCompanyIdentity($company);
        if ($this->isInvoiceDocumentType($type)) {
            $headerContact = $this->invoicePreviewContact($company, $type, $invoicePrintPhone, $invoicePrintEmail);
            $companyIdentity['mobile'] = (string) ($headerContact['phone'] ?? '');
            $companyIdentity['email'] = (string) ($headerContact['email'] ?? '');
        }

        return view($viewName, [
            'title' => $template['name'],
            'paperSize' => $resolved['paper_size'],
            'orientation' => $resolved['orientation'],
            'copies' => $copyRows,
            'show_company_logo' => $effectiveShowCompanyLogo,
            'show_logo_watermark' => $effectiveShowLogoWatermark,
            'with_freight' => $printWithFreight,
            'company' => [
                ...$companyIdentity,
                'logo_data_uri' => $logoDataUri,
            ],
            'invoiceTerms' => $company !== null && $this->isInvoiceDocumentType($type)
                ? (new InvoicePrintTerms)->textForCompanyPreview($company, $invoiceTermsEnabled, $invoiceTerms)
                : null,
        ])->render();
    }

    /**
     * @param  list<array{key: string, enabled: bool, show_freight?: bool}>|null  $copies
     * @return array{
     *     bytes: string,
     *     filename: string,
     *     paper_size: string,
     *     orientation: string,
     *     template_key: string,
     *     template_name: string
     * }
     */
    public function renderSamplePdf(
        ?Company $company,
        string $documentType,
        string $templateKey,
        string $paperSize,
        string $orientation,
        ?array $copies = null,
        ?string $copyKey = null,
        ?bool $withFreight = null,
        ?bool $showCompanyLogo = null,
        ?bool $showLogoWatermark = null,
        ?bool $invoiceTermsEnabled = null,
        ?string $invoiceTerms = null,
        mixed $invoicePrintPhone = null,
        mixed $invoicePrintEmail = null,
    ): array {
        $type = $this->registry->normalizeType($documentType);
        $document = $this->registry->document($type);
        if ($document['is_report']) {
            throw new InvalidArgumentException('Reports cannot be previewed in Print Configuration.');
        }

        $template = $this->registry->templateDefinition($type, $templateKey);
        if ($template === null) {
            throw new InvalidArgumentException('Unknown template selection.');
        }

        $paper = strtoupper(trim($paperSize));
        if (! in_array($paper, $template['supported_paper_sizes'], true)) {
            throw new InvalidArgumentException("Paper size [{$paper}] is not supported by the selected template.");
        }

        $orient = strtolower(trim($orientation));
        if (! in_array($orient, $template['supported_orientations'], true)) {
            throw new InvalidArgumentException("Orientation [{$orient}] is not supported by the selected template.");
        }

        $resolved = $company !== null
        ? $this->resolver->resolveWithPreview(
            company: $company,
            branch: null,
            documentType: $type,
            previewKey: $templateKey,
            previewPaperSize: $paper,
            previewOrientation: $orient,
            previewCopies: $copies,
        )
        : $this->resolveWithoutCompany($document, $template, $paper, $orient, $copies);

        $enabledCopies = $resolved['enabled_copies'];
        if ($document['supports_copy_config'] && $copyKey !== null && $copyKey !== '') {
            $filtered = array_values(array_filter(
                $enabledCopies,
                fn (array $copy): bool => $copy['key'] === $copyKey,
            ));
            if ($filtered === []) {
                throw new InvalidArgumentException("Selected copy [{$copyKey}] is not enabled.");
            }
            $enabledCopies = $filtered;
        }

        $printWithFreight = $document['supports_freight_visibility']
            ? ($withFreight ?? true)
            : true;
        $effectiveShowCompanyLogo = $showCompanyLogo
            ?? (bool) ($resolved['options']['show_company_logo'] ?? true);
        $payload = $this->buildSamplePayload(
            company: $company,
            document: $document,
            resolved: $resolved,
            copiesToRender: $enabledCopies,
            printWithFreight: $printWithFreight,
            showCompanyLogo: $effectiveShowCompanyLogo,
        );
        if ($this->isInvoiceDocumentType($type)) {
            $previewTerms = $company !== null
                ? (new InvoicePrintTerms)->textForCompanyPreview($company, $invoiceTermsEnabled, $invoiceTerms)
                : null;
            $previewContact = $this->invoicePreviewContact($company, $type, $invoicePrintPhone, $invoicePrintEmail);
            $payload['invoice_terms'] = $previewTerms;
            $payload['header_phone'] = $previewContact['phone'];
            $payload['header_email'] = $previewContact['email'];
            $payload['company']['mobile'] = (string) ($previewContact['phone'] ?? '');
            $payload['company']['contact'] = $payload['company']['mobile'];
            $payload['company']['email'] = (string) ($previewContact['email'] ?? '');
            foreach ($payload['pages'] as $pageIndex => $page) {
                if (! is_array($page)) {
                    continue;
                }
                if (isset($page['standard_party_bill']) && is_array($page['standard_party_bill'])) {
                    $payload['pages'][$pageIndex]['standard_party_bill']['invoice_terms'] = $previewTerms;
                    $payload['pages'][$pageIndex]['standard_party_bill']['phone'] = $previewContact['phone'] ?? '';
                    $payload['pages'][$pageIndex]['standard_party_bill']['email'] = $previewContact['email'] ?? '';
                }
                if (isset($page['classic_party_bill']) && is_array($page['classic_party_bill'])) {
                    $payload['pages'][$pageIndex]['classic_party_bill']['invoice_terms'] = $previewTerms;
                    $payload['pages'][$pageIndex]['classic_party_bill']['phone'] = $previewContact['phone'] ?? '';
                    $payload['pages'][$pageIndex]['classic_party_bill']['email'] = $previewContact['email'] ?? '';
                }
            }
        }

        $bytes = $this->renderer->render($payload);

        return [
            'bytes' => $bytes,
            'filename' => "sample-{$type}-{$template['key']}.pdf",
            'paper_size' => $resolved['paper_size'],
            'orientation' => $resolved['orientation'],
            'template_key' => $resolved['template_key'],
            'template_name' => $resolved['template_name'],
        ];
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $template
     * @param  list<array{key: string, enabled: bool, show_freight?: bool}>|null  $copies
     * @return array<string, mixed>
     */
    private function resolveWithoutCompany(
        array $document,
        array $template,
        string $paperSize,
        string $orientation,
        ?array $copies,
    ): array {
        $submittedByKey = [];
        if (is_array($copies)) {
            foreach ($copies as $row) {
                $submittedByKey[$row['key']] = $row;
            }
        }

        $mergedCopies = [];
        foreach ($document['copy_types'] as $def) {
            $submitted = $submittedByKey[$def['key']] ?? null;
            $enabled = $def['mandatory']
                ? true
                : ($submitted !== null ? $submitted['enabled'] : $def['default_enabled']);
            $showFreight = $submitted !== null && array_key_exists('show_freight', $submitted)
                ? (bool) $submitted['show_freight']
                : $def['default_show_freight'];

            $mergedCopies[] = [
                'key' => $def['key'],
                'label' => $def['label'],
                'mandatory' => $def['mandatory'],
                'enabled' => $enabled,
                'show_freight' => $showFreight,
            ];
        }

        $enabledCopies = array_values(array_filter($mergedCopies, fn (array $c): bool => $c['enabled']));
        if ($enabledCopies === [] && $mergedCopies !== []) {
            $mergedCopies[0]['enabled'] = true;
            $enabledCopies = [$mergedCopies[0]];
        }

        return [
            'document_type' => $document['type'],
            'template_key' => $template['key'],
            'template_name' => $template['name'],
            'layout_variant' => $template['layout_variant'],
            'paper_size' => $paperSize,
            'orientation' => $orientation,
            'supports_freight_visibility' => $document['supports_freight_visibility'],
            'options' => [
                'show_invocation' => true,
                'show_logo_watermark' => true,
                'show_company_logo' => true,
            ],
            'copies' => $mergedCopies,
            'enabled_copies' => $enabledCopies,
        ];
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $resolved
     * @param  list<array{key: string, label: string, mandatory: bool, enabled: bool, show_freight: bool}>  $copiesToRender
     * @return array<string, mixed>
     */
    private function buildSamplePayload(
        ?Company $company,
        array $document,
        array $resolved,
        array $copiesToRender,
        bool $printWithFreight,
        bool $showCompanyLogo = true,
    ): array {
        $type = $document['type'];
        $identity = $this->sampleCompanyIdentity($company);
        $companyName = $identity['name'];
        $companyGstin = $identity['gstin'];
        $companyAddress = $identity['address'];
        $companyMobile = $identity['mobile'];

        $sampleDocMeta = $this->sampleDocumentMeta($type, $resolved['template_key']);
        $pages = [];

        foreach ($copiesToRender as $copy) {
            // Owner's "No" configuration strictly clamps freight visibility regardless of print-time selection.
            $showMoney = ! $resolved['supports_freight_visibility']
                || ((bool) $copy['show_freight'] && $printWithFreight);

            $pages[] = $this->buildSampleSection(
                type: $type,
                templateKey: (string) $resolved['template_key'],
                copy: $copy,
                showMoney: $showMoney,
                companyName: $companyName,
            );
        }

        return [
            'document_type' => $type,
            'template_key' => $resolved['template_key'],
            'layout_variant' => $resolved['layout_variant'],
            'paper_size' => $resolved['paper_size'],
            'orientation' => $resolved['orientation'],
            'title' => $sampleDocMeta['title'],
            'document_number' => $sampleDocMeta['number'],
            'document_date' => '09-12-2026',
            'watermark' => 'SAMPLE PREVIEW',
            'company' => [
                'name' => $companyName,
                'gstin' => $companyGstin,
                'address' => $companyAddress,
                'mobile' => $companyMobile,
                'branch_name' => 'Head Office',
                'logo_bytes' => $showCompanyLogo ? $this->resolveCompanyLogoBytes($company) : null,
            ],
            'pages' => $pages,
        ];
    }

    /**
     * @return array{title: string, number: string}
     */
    private function sampleDocumentMeta(string $type, string $templateKey = ''): array
    {
        if ($templateKey === 'broker_challan_hindi') {
            return ['title' => '(भाड़ा-चालान) LORRY HIRE CHALLAN', 'number' => 'CH-2026-0018'];
        }
        if ($templateKey === 'broker_challan_english') {
            return ['title' => 'FREIGHT CHALLAN — FORM B', 'number' => 'CH-2026-0018'];
        }
        if ($templateKey === 'ownfleet_bilty' || $templateKey === 'ownfleet_bilty_gst') {
            return ['title' => 'LORRY RECEIPT (LR)', 'number' => 'LR-2026-0042'];
        }
        if ($templateKey === 'ownfleet_modern') {
            return ['title' => 'TAX INVOICE (TRIP)', 'number' => 'TINV-2026-0027'];
        }
        if ($templateKey === 'broker_classic' && $type === PrintDocumentType::CustomerInvoice->value) {
            return ['title' => 'TAX INVOICE / PARTY BILL', 'number' => 'INV-2026-0105'];
        }
        if ($templateKey === 'broker_classic' && $type === PrintDocumentType::MemoPod->value) {
            return ['title' => 'MEMO COPY', 'number' => 'MEMO-2026-0034'];
        }

        return match ($type) {
            PrintDocumentType::BrokerBilty->value => ['title' => 'BROKER LORRY RECEIPT / BILTY', 'number' => 'LR-2026-0042'],
            PrintDocumentType::OwnfleetBilty->value => ['title' => 'CONSIGNMENT NOTE / BILTY', 'number' => 'LR-2026-0042'],
            PrintDocumentType::PartloadBilty->value => ['title' => 'PARTLOAD BILTY', 'number' => 'PB-2026-0042'],
            PrintDocumentType::LorryHire->value => ['title' => 'LORRY HIRE AGREEMENT', 'number' => 'LH-2026-0018'],
            PrintDocumentType::VoucherPayment->value => ['title' => 'TRANSPORTER VOUCHER', 'number' => 'TV-2026-0091'],
            PrintDocumentType::MemoPod->value => ['title' => 'HIRE MEMO / POD', 'number' => 'MEMO-2026-0034'],
            PrintDocumentType::CustomerInvoice->value => ['title' => 'TAX INVOICE', 'number' => 'INV-2026-0105'],
            PrintDocumentType::PaymentReceipt->value => ['title' => 'PAYMENT RECEIPT', 'number' => 'RCPT-2026-0083'],
            PrintDocumentType::Challan->value => ['title' => 'PARTLOAD CHALLAN', 'number' => 'CH-2026-0061'],
            PrintDocumentType::MainChallan->value => ['title' => 'MAIN CHALLAN MANIFEST', 'number' => 'MCH-2026-0014'],
            PrintDocumentType::DeliveryReceipt->value => ['title' => 'DELIVERY RECEIPT', 'number' => 'DR-2026-0052'],
            PrintDocumentType::DriverSettlement->value => ['title' => 'DRIVER SETTLEMENT', 'number' => 'DS-2026-0019'],
            PrintDocumentType::AccountingVoucher->value => ['title' => 'ACCOUNTING VOUCHER', 'number' => 'JV-2026-0112'],
            default => ['title' => 'OPERATIONAL DOCUMENT', 'number' => 'DOC-2026-0001'],
        };
    }

    /**
     * @param  array{key: string, label: string}  $copy
     * @return array<string, mixed>
     */
    private function buildSampleSection(string $type, string $templateKey, array $copy, bool $showMoney, string $companyName): array
    {
        if ($templateKey === 'broker_challan_hindi') {
            return [
                'copy_label' => null,
                'header_banner' => null,
                'meta_pairs' => [
                    ['label' => 'ट्रक नं. (Truck No.)', 'value' => 'MH-12-AB-4567'],
                    ['label' => 'ड्राईवर श्री (Driver)', 'value' => 'Ramesh Kumar'],
                    ['label' => 'ट्रक मालिक का नाम', 'value' => 'Sharma Roadlines'],
                    ['label' => 'कहाँ से → कहाँ को', 'value' => 'Mumbai → Pune'],
                ],
                'party_boxes' => [
                    ['heading' => 'भेजने वाले का नाम (Consignor)', 'lines' => ['Apex Manufacturing Pvt Ltd', 'MIDC Chakan, Pune']],
                    ['heading' => 'पाने वाले का नाम (Consignee)', 'lines' => ['Horizon Logistics Hub', 'Bhiwandi, Thane']],
                ],
                'tables' => [
                    [
                        'columns' => [
                            ['label' => 'बिल्टी नं.', 'width' => 16, 'align' => 'left'],
                            ['label' => 'विवरण (Goods)', 'width' => 30, 'align' => 'left'],
                            ['label' => 'कट्टे', 'width' => 10, 'align' => 'right'],
                            ['label' => 'वजन', 'width' => 14, 'align' => 'right'],
                            ['label' => 'रेट', 'width' => 14, 'align' => 'right'],
                            ['label' => 'कुल रकम', 'width' => 16, 'align' => 'right'],
                        ],
                        'rows' => [
                            ['LR-2026-0042', 'Industrial Machinery Parts', '20', DisplayNumberFormatter::printWeightFromKg(10000), $showMoney ? '₹ 1,850.00' : '—', $showMoney ? '₹ 18,500.00' : '—'],
                        ],
                    ],
                ],
                'summary_rows' => $showMoney
                    ? [
                        ['label' => 'कुल भाड़ा (Total Hire)', 'value' => '₹ 18,500.00'],
                        ['label' => 'अग्रिम / रोकड़ (Advance)', 'value' => '₹ 5,000.00'],
                        ['label' => 'शेष देय (Balance Payable)', 'value' => '₹ 13,500.00', 'bold' => true],
                    ]
                    : [],
                'amount_in_words' => $showMoney ? 'Rupees Thirteen Thousand Five Hundred Only' : null,
                'notes' => [
                    'R.C. PAN / TDS FORM: जमा □   बाकी □',
                ],
                'footer_left' => 'हस्ताक्षर ड्राईवर / मालिक',
                'footer_right' => "वास्ते {$companyName}",
            ];
        }

        $freightCell = $showMoney ? '₹ 18,500.00' : '—';
        $rateCell = $showMoney ? '₹ 1,850.00' : '—';
        $totalCell = $showMoney ? '₹ 19,500.00' : 'Hidden';
        $sampleWeight = $this->sampleBiltyWeight();

        if ($templateKey === 'ownfleet_bilty' || $templateKey === 'ownfleet_bilty_gst') {
            return [
                'copy_label' => $copy['label'],
                'header_banner' => $showMoney ? null : 'Freight amounts hidden.',
                'meta_pairs' => [
                    ['label' => 'Vehicle No.', 'value' => 'MH-12-AB-4567'],
                    ['label' => 'Origin → Destination', 'value' => 'Mumbai → Pune'],
                    ['label' => 'Payment Term', 'value' => 'Paid'],
                    ['label' => 'E-Way Bill No.', 'value' => '331009876543 (Exp 15-12-2026)'],
                ],
                'party_boxes' => [
                    ['heading' => 'CONSIGNOR (FROM)', 'lines' => ['Apex Manufacturing Pvt Ltd', 'MIDC Chakan, Pune', 'GSTIN: 27AAACA1234B1Z2']],
                    ['heading' => 'CONSIGNEE (TO)', 'lines' => ['Horizon Logistics Hub', 'Bhiwandi, Thane', 'GSTIN: 27AABCH5678C1Z9']],
                ],
                'tables' => [
                    [
                        'columns' => [
                            ['label' => '#', 'width' => 6, 'align' => 'left'],
                            ['label' => 'Goods Description', 'width' => 42, 'align' => 'left'],
                            ['label' => 'Packages', 'width' => 12, 'align' => 'right'],
                            ['label' => 'Weight', 'width' => 14, 'align' => 'right'],
                            ['label' => 'Freight Charges', 'width' => 26, 'align' => 'right'],
                        ],
                        'rows' => [
                            ['1', 'Industrial Machinery Parts (Boxes)', '20', $sampleWeight, $showMoney ? '₹ 18,500.00' : '( TO BE BILLED )'],
                        ],
                    ],
                ],
                'summary_rows' => $showMoney
                    ? [['label' => 'Total Freight', 'value' => '₹ 18,500.00', 'bold' => true]]
                    : [],
                'amount_in_words' => $showMoney ? 'Rupees Eighteen Thousand Five Hundred Only' : null,
                'notes' => ['Goods carried at owner\'s risk unless insured separately.'],
                'footer_left' => 'Consignor Signature · Consignee Signature',
                'footer_right' => "For {$companyName}",
            ];
        }

        $metaPairs = [
            ['label' => 'Route', 'value' => 'Mumbai -> Pune'],
            ['label' => 'Vehicle', 'value' => 'MH-12-AB-4567'],
            ['label' => 'Payment Term', 'value' => 'Paid'],
            ['label' => 'E-Way Bill', 'value' => '331009876543'],
        ];
        if ($type === PrintDocumentType::OwnfleetBilty->value) {
            $metaPairs[] = ['label' => 'Declared Value', 'value' => '₹2,50,000.00'];
        }

        $partyBoxes = [
            ['heading' => 'Consignor / Party', 'lines' => ['Apex Manufacturing Pvt Ltd', 'MIDC Chakan, Pune', 'GSTIN: 27AAACA1234B1Z2']],
            ['heading' => 'Consignee / Recipient', 'lines' => ['Horizon Logistics Hub', 'Bhiwandi, Thane', 'GSTIN: 27AABCH5678C1Z9']],
        ];

        $tables = [
            [
                'columns' => [
                    ['label' => '#', 'width' => 6, 'align' => 'left'],
                    ['label' => 'Particulars / Description', 'width' => 42, 'align' => 'left'],
                    ['label' => 'Packages', 'width' => 12, 'align' => 'right'],
                    ['label' => 'Weight', 'width' => 12, 'align' => 'right'],
                    ['label' => 'Rate', 'width' => 14, 'align' => 'right'],
                    ['label' => 'Amount', 'width' => 14, 'align' => 'right'],
                ],
                'rows' => [
                    $type === PrintDocumentType::PartloadBilty->value
                        ? ['1', 'Industrial Machinery Parts (Boxes)', '20', $sampleWeight, $sampleWeight, $rateCell, $freightCell]
                        : ['1', 'Industrial Machinery Parts (Boxes)', '20', $sampleWeight, $rateCell, $freightCell],
                ],
            ],
        ];

        $summaryRows = $showMoney
            ? [
                ['label' => 'Freight Subtotal', 'value' => '₹ 18,500.00'],
                ['label' => 'Loading / Misc Charges', 'value' => '₹ 1,000.00'],
                ['label' => 'Grand Total', 'value' => $totalCell, 'bold' => true],
            ]
            : [];

        return [
            'copy_label' => $copy['label'],
            'header_banner' => $showMoney ? null : 'Freight amounts hidden.',
            'meta_pairs' => $metaPairs,
            'party_boxes' => $partyBoxes,
            'tables' => $tables,
            'summary_rows' => $summaryRows,
            'amount_in_words' => $showMoney ? 'Rupees Nineteen Thousand Five Hundred Only' : null,
            'notes' => [
                'Goods carried at owner\'s risk unless insured separately.',
            ],
            'footer_left' => 'E. & O.E. Subject to local jurisdiction.',
            'footer_right' => "For {$companyName}",
        ];
    }

    private function sampleBiltyWeight(): string
    {
        return DisplayNumberFormatter::printWeightFromKg(10000);
    }

    /**
     * @return array{name: string, gstin: string, pan: string, address: string, mobile: string, email: string}
     */
    private function sampleCompanyIdentity(?Company $company): array
    {
        if ($company === null) {
            return [
                'name' => 'Sample Transport Co.',
                'gstin' => '27AABCS1429B1Z5',
                'pan' => 'AABCS1429B',
                'address' => 'Plot 42, Transport Nagar, Mumbai - 400001',
                'mobile' => '+91 98200 12345',
                'email' => '',
            ];
        }

        return [
            'name' => $company->name,
            'gstin' => $company->gstin ?? '27AABCS1429B1Z5',
            'pan' => $company->pan ?? 'AABCS1429B',
            'address' => $company->registered_address ?? 'Plot 42, Transport Nagar, Mumbai - 400001',
            'mobile' => $company->mobile ?? '+91 98200 12345',
            'email' => (string) ($company->email ?? ''),
        ];
    }

    private function resolveCompanyLogoBytes(?Company $company): ?string
    {
        return $this->loadCompanyLogo($company)['contents'] ?? null;
    }

    private function resolveCompanyLogoDataUri(?Company $company): ?string
    {
        $loaded = $this->loadCompanyLogo($company);
        if ($loaded === null) {
            return null;
        }

        return 'data:'.$loaded['mime'].';base64,'.base64_encode($loaded['contents']);
    }

    /**
     * @return array{mime: string, contents: string}|null
     */
    private function loadCompanyLogo(?Company $company): ?array
    {
        if ($company === null || $company->logo_file_id === null) {
            return null;
        }

        $file = StoredFile::query()->find($company->logo_file_id);
        if ($file === null || $file->company_id !== $company->id || ! in_array((string) $file->mime_type, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'], true)) {
            return null;
        }

        return app(PrivateFileService::class)->readCompanyFileBytes($file, $company->id);
    }

    /**
     * @return array{phone: string|null, email: string|null}
     */
    private function invoicePreviewContact(?Company $company, string $type, mixed $phone, mixed $email): array
    {
        if ($company === null || ! $this->isInvoiceDocumentType($type)) {
            return ['phone' => null, 'email' => null];
        }

        return (new InvoicePrintTerms)->headerContactForCompanyPreview($company, null, $phone, $email);
    }

    private function isInvoiceDocumentType(string $type): bool
    {
        return in_array($type, [
            PrintDocumentType::CustomerInvoice->value,
            PrintDocumentType::TripInvoice->value,
        ], true);
    }
}
