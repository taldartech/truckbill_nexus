<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleet\Trip\OwnFleetBiltyGoodsDescription;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Domains\Print\Pdf\HeadlessChromePdfRenderer;
use App\Domains\Print\Pdf\UnifiedPdfRenderer;
use App\Domains\Subscription\Billing\SubscriptionInvoiceDocumentService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Tax\CustomerInvoiceGstPrintPolicy;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadMainChallan;
use App\Models\SubscriptionInvoice;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Support\Formatting\DisplayNumberFormatter;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\PostalAddressFormatter;
use Illuminate\Support\Facades\Log;

/**
 * Unified authoritative document attachment & PDF generation facade shared across
 * Browser PDF downloads, Email attachments, and WhatsApp attachments.
 */
final class DocumentPrintAttachmentService
{
    private PrintTemplateResolver $resolver;

    private DocumentPrintDataProvider $dataProvider;

    private UnifiedPdfRenderer $renderer;

    public function __construct(
        ?PrintTemplateResolver $resolver = null,
        ?DocumentPrintDataProvider $dataProvider = null,
        ?UnifiedPdfRenderer $renderer = null,
        private readonly SubscriptionInvoiceDocumentService $subscriptionInvoices = new SubscriptionInvoiceDocumentService,
    ) {
        $this->resolver = $resolver ?? new PrintTemplateResolver(
            new PrintTemplateRegistry,
            new PrintTemplateEntitlement(new CompanyCapabilityResolver),
        );
        $this->dataProvider = $dataProvider ?? new DocumentPrintDataProvider($this->resolver);
        $this->renderer = $renderer ?? new UnifiedPdfRenderer;
    }

    /**
     * @return array{
     *     branch_id: string,
     *     subject_type: string,
     *     subject_id: string,
     *     document_type: string,
     *     template_key: string,
     *     template_name: string,
     *     layout_variant: string|null,
     *     paper_size: string,
     *     orientation: string,
     *     resolution: string,
     *     filename: string
     * }|null
     */
    public function resolveMetadata(
        Company $company,
        Branch $branch,
        string $subjectType,
        string $subjectId,
        ?string $fallbackLabel = null,
    ): ?array {
        $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '-', strtolower($fallbackLabel ?: $subjectType.'-'.$subjectId));
        $slug = trim((string) $slug, '-') ?: 'document';

        if ($subjectType === 'subscription_invoice') {
            return [
                'branch_id' => $branch->id,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'document_type' => 'subscription_invoice',
                'template_key' => 'subscription_tax_invoice',
                'template_name' => 'Tax Invoice',
                'layout_variant' => 'legacy_modern',
                'paper_size' => 'A4',
                'orientation' => 'portrait',
                'resolution' => 'approved_snapshot',
                'filename' => $this->subscriptionInvoicePdfFilename((string) ($fallbackLabel ?: $subjectId)),
            ];
        }

        $docType = $this->documentTypeForSubject($subjectType);
        if ($docType === null) {
            return null;
        }

        $resolved = $this->resolver->resolve($company, $branch, $docType);

        return [
            'branch_id' => $branch->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'document_type' => $resolved['document_type'],
            'template_key' => $resolved['template_key'],
            'template_name' => $resolved['template_name'],
            'layout_variant' => $resolved['layout_variant'],
            'paper_size' => $resolved['paper_size'],
            'orientation' => $resolved['orientation'],
            'resolution' => $resolved['resolution'],
            'filename' => "{$slug}-{$resolved['template_key']}.pdf",
        ];
    }

    /**
     * Render a PDF attachment for a queued communication delivery.
     * Throws DocumentPrintException when an attachment was requested but the subject
     * cannot be resolved or authorized — never fabricates blank fallback PDFs.
     *
     * @param  array<string, mixed>  $payload
     * @return array{filename: string, bytes: string, template_key: string, resolution: string, paper_size: string, orientation: string}|null
     */
    public function buildPdfForDelivery(string $companyId, array $payload): ?array
    {
        $subjectType = (string) ($payload['attachment_subject_type'] ?? '');
        $subjectId = (string) ($payload['attachment_subject_id'] ?? '');
        $branchId = (string) ($payload['attachment_branch_id'] ?? '');
        if ($subjectType === '' || $subjectId === '') {
            return null;
        }

        $company = Company::query()->find($companyId);
        if ($company === null) {
            throw new DocumentPrintException('unauthorized_tenant', 'Company workspace does not exist for attachment rendering.');
        }

        $branch = null;
        if ($subjectType !== 'subscription_invoice') {
            if ($branchId === '') {
                throw new DocumentPrintException('unauthorized_branch', 'Branch identifier is required for operational PDF attachments.');
            }

            $branch = Branch::query()->where('company_id', $company->id)->find($branchId);
            if ($branch === null) {
                throw new DocumentPrintException('unauthorized_branch', 'Branch does not belong to the sending company.');
            }
        }

        $actor = null;
        if (filled($payload['attachment_actor_user_id'] ?? null)) {
            $actor = User::query()->find((int) $payload['attachment_actor_user_id']);
        }

        $previewKey = isset($payload['attachment_preview_template']) && is_string($payload['attachment_preview_template'])
            ? $payload['attachment_preview_template']
            : null;
        $hideFreight = (bool) ($payload['attachment_hide_freight'] ?? false);

        $document = $this->dataProvider->build(
            company: $company,
            branch: $branch,
            subjectType: $subjectType,
            subjectId: $subjectId,
            actor: $actor,
            previewTemplateKey: $previewKey,
            forceHideFreight: $hideFreight,
            withFreight: $hideFreight ? false : null,
        );

        $html = $this->renderTemplateHtml($document, $company->id, (string) ($company->city ?? ''), (string) ($company->mobile ?? ''), $hideFreight ? false : null, $subjectType, $subjectId, $branch);
        $bytes = $this->pdfBytesForDocument($document, $html, $subjectType);
        $fallbackSlug = preg_replace('/[^a-zA-Z0-9_-]+/', '-', strtolower((string) ($payload['subject'] ?? $subjectType.'-'.$subjectId)));
        $fallbackSlug = trim((string) $fallbackSlug, '-') ?: 'document';
        $defaultFilename = $subjectType === 'subscription_invoice'
            ? $this->subscriptionInvoicePdfFilename((string) ($document['document_number'] ?? $payload['subject'] ?? $subjectId))
            : "{$fallbackSlug}-{$document['template_key']}.pdf";

        return [
            'filename' => (string) ($payload['attachment_filename'] ?? $defaultFilename),
            'bytes' => $bytes,
            'template_key' => (string) $document['template_key'],
            'resolution' => (string) $document['resolution'],
            'paper_size' => (string) $document['paper_size'],
            'orientation' => (string) $document['orientation'],
        ];
    }

    /**
     * Render a PDF for authenticated browser download using the exact same authoritative pipeline.
     *
     * @return array{filename: string, bytes: string, template_key: string, resolution: string, paper_size: string, orientation: string}
     */
    public function renderForDownload(
        Company $company,
        ?Branch $branch,
        string $subjectType,
        string $subjectId,
        User $actor,
        ?string $previewTemplateKey = null,
        bool $allowInternalUnapprovedSubscription = false,
        ?bool $withFreight = null,
    ): array {
        $document = $this->dataProvider->build(
            company: $company,
            branch: $branch,
            subjectType: $subjectType,
            subjectId: $subjectId,
            actor: $actor,
            previewTemplateKey: $previewTemplateKey,
            allowInternalUnapprovedSubscription: $allowInternalUnapprovedSubscription,
            withFreight: $withFreight,
        );

        $html = $this->renderTemplateHtml($document, $company->id, (string) ($company->city ?? ''), (string) ($company->mobile ?? ''), $withFreight, $subjectType, $subjectId, $branch);
        $bytes = $this->pdfBytesForDocument($document, $html, $subjectType);
        $rawNumber = (string) ($document['document_number'] ?: $subjectId);
        if ($subjectType === 'subscription_invoice') {
            $filename = $this->subscriptionInvoicePdfFilename($rawNumber);
        } else {
            $docNum = preg_replace('/[^a-zA-Z0-9_-]+/', '-', strtolower($rawNumber));
            $docNum = trim((string) $docNum, '-') ?: 'document';
            $filename = "{$docNum}-{$document['template_key']}.pdf";
        }

        return [
            'filename' => $filename,
            'bytes' => $bytes,
            'template_key' => (string) $document['template_key'],
            'resolution' => (string) $document['resolution'],
            'paper_size' => (string) $document['paper_size'],
            'orientation' => (string) $document['orientation'],
        ];
    }

    public function documentTypeForSubject(string $subjectType): ?PrintDocumentType
    {
        return $this->dataProvider->documentTypeForSubject($subjectType);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function renderTemplateHtml(array $document, string $companyId, string $companyCity = '', string $companyMobile = '', ?bool $withFreight = null, string $subjectType = '', string $subjectId = '', ?Branch $branch = null): ?string
    {
        $type = (string) ($document['document_type'] ?? '');
        $templateKey = (string) ($document['template_key'] ?? '');

        if ($type === 'subscription_invoice' && $subjectId !== '') {
            $invoice = SubscriptionInvoice::query()
                ->where('company_id', $companyId)
                ->find($subjectId);
            if ($invoice !== null && $invoice->isApprovedForCustomer()) {
                return $this->subscriptionInvoices->renderHtml($invoice);
            }

            return null;
        }

        $viewName = match ([$type, $templateKey]) {
            [PrintDocumentType::OwnfleetBilty->value, 'ownfleet_bilty'] => 'print.template.ownfleet-bilty',
            [PrintDocumentType::OwnfleetBilty->value, 'ownfleet_bilty_gst'] => 'print.template.ownfleet-bilty-gst',
            [PrintDocumentType::PartloadBilty->value, 'partload'] => 'print.template.partload-bilty',
            [PrintDocumentType::PartloadBilty->value, 'partload_bilingual'] => 'print.template.partload-bilingual',
            [PrintDocumentType::CustomerInvoice->value, 'standard'] => 'print.template.standard-invoice',
            [PrintDocumentType::Challan->value, 'partload_challan'] => 'print.template.partload-challan',
            [PrintDocumentType::MainChallan->value, 'partload_main_challan'] => 'print.template.partload-main-challan',
            [PrintDocumentType::DeliveryReceipt->value, 'partload_delivery_receipt'] => 'print.template.partload-delivery-receipt',
            [PrintDocumentType::VoucherPayment->value, 'standard'] => 'print.template.standard-voucher',
            default => null,
        };

        if ($viewName === null || ! view()->exists($viewName)) {
            return null;
        }

        $company = is_array($document['company'] ?? null) ? $document['company'] : [];
        $logoBytes = $company['logo_bytes'] ?? null;
        $logoDataUri = (is_string($logoBytes) && $logoBytes !== '')
            ? 'data:image/png;base64,'.base64_encode($logoBytes)
            : null;
        $signatureBytes = $company['signature_bytes'] ?? null;
        $signatureDataUri = (is_string($signatureBytes) && $signatureBytes !== '')
            ? 'data:image/png;base64,'.base64_encode($signatureBytes)
            : null;

        $pages = is_array($document['pages'] ?? null) ? $document['pages'] : [];
        $copies = array_map(
            fn (array $page): array => [
                'key' => (string) ($page['copy_key'] ?? 'copy'),
                'label' => (string) ($page['copy_label'] ?? 'Copy'),
                'show_money' => (bool) ($page['show_money'] ?? true),
            ],
            $pages,
        );

        $branches = Branch::query()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->orderByDesc('is_head_office')
            ->orderBy('name')
            ->limit(4)
            ->get(['name', 'address', 'contact_number'])
            ->map(fn (Branch $b): array => [
                'name' => $b->name,
                'address' => $b->address ?? '',
                'contact' => $b->contact_number ?? '',
            ])
            ->all();

        $includeFreight = $withFreight !== false && ($document['freight_visible'] ?? true) !== false;
        $invoiceHeaderPhone = $type === PrintDocumentType::CustomerInvoice->value
            ? (string) ($document['header_phone'] ?? '')
            : '';
        $invoiceHeaderEmail = $type === PrintDocumentType::CustomerInvoice->value
            ? (string) ($document['header_email'] ?? '')
            : '';

        $standardInvoiceData = null;
        if ($type === PrintDocumentType::CustomerInvoice->value && $templateKey === 'standard' && $subjectType === 'broker_invoice' && $subjectId !== '') {
            $standardInvoiceData = $this->buildStandardBrokerInvoiceData($companyId, $subjectId, $includeFreight);
        }

        $partloadChallanData = null;
        if ($type === PrintDocumentType::Challan->value && $templateKey === 'partload_challan' && $subjectType === 'partload_challan' && $subjectId !== '') {
            $partloadChallanData = $this->buildPartloadChallanData($companyId, $subjectId, $includeFreight);
        }

        $partloadMainChallanData = null;
        if ($type === PrintDocumentType::MainChallan->value && $templateKey === 'partload_main_challan' && $subjectType === 'partload_main_challan' && $subjectId !== '') {
            $partloadMainChallanData = $this->buildPartloadMainChallanData($companyId, $subjectId, $includeFreight);
        }

        $partloadDeliveryReceiptData = null;
        if ($type === PrintDocumentType::DeliveryReceipt->value && $templateKey === 'partload_delivery_receipt' && $subjectType === 'partload_delivery_receipt' && $subjectId !== '') {
            $partloadDeliveryReceiptData = $this->buildPartloadDeliveryReceiptData($companyId, $subjectId, $includeFreight);
        }

        $voucherData = null;
        if ($type === PrintDocumentType::VoucherPayment->value && $templateKey === 'standard' && $subjectType === 'transporter_voucher' && $subjectId !== '') {
            $voucherData = $this->buildTransporterVoucherData($companyId, $subjectId, (string) ($document['pages'][0]['amount_in_words'] ?? ''), $branch, $includeFreight);
        }

        $ownfleetData = null;
        if ($type === PrintDocumentType::OwnfleetBilty->value && in_array($templateKey, ['ownfleet_bilty', 'ownfleet_bilty_gst'], true) && $subjectType === 'lorry_receipt' && $subjectId !== '') {
            $ownfleetData = $this->buildOwnFleetBiltyData($companyId, $subjectId);
        }

        return view($viewName, [
            'document' => $document,
            'standardInvoice' => $standardInvoiceData,
            'challanData' => $partloadChallanData,
            'mainChallanData' => $partloadMainChallanData,
            'drData' => $partloadDeliveryReceiptData,
            'voucherData' => $voucherData,
            'ownfleetData' => $ownfleetData,
            'branches' => $branches,
            'branch_line' => (string) ($company['branch_line'] ?? ''),
            'title' => (string) ($document['document_number'] ?? $document['template_name'] ?? 'Document'),
            'paperSize' => (string) ($document['paper_size'] ?? 'A4'),
            'orientation' => (string) ($document['orientation'] ?? 'portrait'),
            'copies' => $copies,
            'show_company_logo' => (bool) ($document['options']['show_company_logo'] ?? true),
            'show_logo_watermark' => (bool) ($document['options']['show_logo_watermark'] ?? true),
            'with_freight' => $includeFreight,
            'invoiceTerms' => is_array($standardInvoiceData)
                ? ($standardInvoiceData['invoice_terms'] ?? null)
                : ($document['invoice_terms'] ?? null),
            'company' => [
                'name' => (string) ($company['name'] ?? ''),
                'gstin' => (string) ($company['gstin'] ?? ''),
                'pan' => (string) ($company['pan'] ?? ''),
                'address' => $type === PrintDocumentType::OwnfleetBilty->value && filled($branch?->address)
                    ? PostalAddressFormatter::line(
                        (string) $branch->address,
                        (string) ($company['city'] ?? $companyCity),
                        (string) ($company['state'] ?? ''),
                        (string) ($company['pin'] ?? ''),
                    )
                    : (string) ($company['address'] ?? ''),
                'city' => $companyCity,
                'mobile' => $type === PrintDocumentType::CustomerInvoice->value
                    ? $invoiceHeaderPhone
                    : ($type === PrintDocumentType::OwnfleetBilty->value && filled($branch?->contact_number)
                        ? (string) $branch->contact_number
                        : ($companyMobile !== '' ? $companyMobile : (string) ($company['contact'] ?? ''))),
                'email' => $type === PrintDocumentType::CustomerInvoice->value
                    ? $invoiceHeaderEmail
                    : (string) ($company['email'] ?? ''),
                'logo_data_uri' => $logoDataUri,
                'signature_data_uri' => $signatureDataUri,
            ],
        ])->render();
    }

    /**
     * Flat OwnFleet Trip Bilty fields aligned with the Inertia ownfleet_bilty print layout.
     *
     * @return array<string, mixed>|null
     */
    private function buildOwnFleetBiltyData(string $companyId, string $lrId): ?array
    {
        $lr = LorryReceipt::query()
            ->where('company_id', $companyId)
            ->with([
                'goodsRows.goodsType',
                'ewayBills',
                'consignor',
                'consignee',
                'billingCustomer' => fn ($query) => $query->withTrashed(),
                'fromStation',
                'toStation',
                'vehicle',
            ])
            ->find($lrId);

        if ($lr === null || $lr->workflow_context !== LrWorkflowContext::OwnFleet) {
            return null;
        }

        $ewb = $lr->ewayBills->first();
        $packageTotal = 0;
        $hasPackages = false;
        $weightKg = '0.000';
        $goodsLabels = [];
        foreach ($lr->goodsRows as $row) {
            if ($row->package_count !== null) {
                $packageTotal += (int) round((float) $row->package_count);
                $hasPackages = true;
            }
            $weightSource = $row->charged_weight ?? $row->actual_weight ?? 0;
            $weightKg = bcadd($weightKg, DecimalMoney::normalize($weightSource, 3), 3);
            $label = OwnFleetBiltyGoodsDescription::fromGoodsRow($row);
            $label = BiltyGoodsHsn::appendToDescription($label, $row->hsn_code);
            if ($label !== '') {
                $goodsLabels[] = $label;
            }
        }

        return [
            'lr_number' => (string) $lr->lr_number,
            'lr_date' => $lr->lr_date?->toDateString() ?: '',
            'client_invoice_number' => (string) ($lr->client_invoice_number ?? ''),
            'seal_number' => (string) ($lr->seal_number ?? ''),
            'consignor_name' => (string) ($lr->consignor->name ?? '—'),
            'consignor_address' => PostalAddressFormatter::line(
                $lr->consignor->address ?? null,
                $lr->consignor->city ?? null,
                $lr->consignor->state ?? null,
            ),
            'consignor_gstin' => (string) ($lr->consignor->gstin ?? ''),
            'consignee_name' => (string) ($lr->consignee->name ?? '—'),
            'consignee_address' => PostalAddressFormatter::line(
                $lr->consignee->address ?? null,
                $lr->consignee->city ?? null,
                $lr->consignee->state ?? null,
            ),
            'consignee_gstin' => (string) ($lr->consignee->gstin ?? ''),
            'billing_customer_name' => filled($lr->billingCustomer?->name)
                ? (string) $lr->billingCustomer->name
                : '—',
            'lc_number' => filled($lr->lc_number) ? (string) $lr->lc_number : '',
            'lc_date' => $lr->lc_date?->format('d-m-Y') ?: '',
            'vehicle_no' => (string) ($lr->vehicle->registration_number ?? '—'),
            'load_type' => $lr->freight_payment_term?->label() ?: 'Full Truck Load',
            'origin' => (string) ($lr->fromStation->name ?? ($lr->from_text ?? '—')),
            'destination' => (string) ($lr->toStation->name ?? ($lr->to_text ?? '—')),
            'goods_description' => $goodsLabels !== [] ? implode(', ', $goodsLabels) : '',
            'pickup_date' => $lr->lr_date?->toDateString() ?: '',
            'total_weight' => DisplayNumberFormatter::printWeightFromKg($weightKg),
            'packages' => $hasPackages ? (string) $packageTotal : '',
            'declared_value' => app(OwnFleetBiltyDeclaredValue::class)->formatted($lr) ?? '',
            'freight_total' => DisplayNumberFormatter::amount($lr->freight_total ?? 0),
            'ewb_number' => $ewb !== null ? (string) $ewb->ewb_number : '',
            'ewb_date' => $ewb?->ewb_date?->toDateString() ?: '',
            'ewb_valid_until' => $ewb?->valid_until?->format('d-M-Y') ?: '',
            'gst_number' => (string) ($lr->billingCustomer?->gstin ?: ''),
            'gst_payable_by' => $this->ownFleetGstPayableBy($companyId, $lr),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function ownFleetGstPayableBy(string $companyId, LorryReceipt $lr): ?array
    {
        $company = Company::query()->find($companyId);
        $branch = filled($lr->branch_id)
            ? Branch::query()->where('company_id', $companyId)->whereKey($lr->branch_id)->first()
            : null;
        if ($company === null || $branch === null) {
            return null;
        }

        return app(OwnFleetBiltyGstPayableBy::class)->resolve($lr, $company, $branch);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildStandardBrokerInvoiceData(string $companyId, string $invoiceId, bool $includeFreight = true): ?array
    {
        $invoice = BrokerInvoice::query()
            ->where('company_id', $companyId)
            ->with(['billingCustomer', 'lines.lorryReceipt.toStation', 'lines.lorryReceipt.vehicle', 'lines.lorryReceipt.goodsRows', 'payments'])
            ->find($invoiceId);
        if ($invoice === null) {
            return null;
        }

        $bank = BankCashAccount::query()
            ->where('company_id', $companyId)
            ->where('account_kind', 'bank')
            ->where('is_active', true)
            ->orderByDesc('id')
            ->first(['name', 'account_holder_name', 'bank_name', 'account_number', 'ifsc']);

        $tdsTotal = DecimalMoney::sum(
            $invoice->payments->whereNull('deleted_at')->pluck('tds_amount'),
            2,
        );
        $snapshot = is_array($invoice->gst_rate_snapshot) ? $invoice->gst_rate_snapshot : [];
        $hideGstDetails = (new CustomerInvoiceGstPrintPolicy)->hidesGstDetails($snapshot);

        $rows = [];
        foreach ($invoice->lines as $idx => $line) {
            $lr = $line->lorryReceipt;
            $chargedKg = '0.000';
            $packageCount = '0.000';
            if ($lr !== null) {
                $chargedKg = DecimalMoney::sum($lr->goodsRows->pluck('charged_weight'), 3);
                $packageCount = DecimalMoney::sum($lr->goodsRows->pluck('package_count'), 3);
            }
            if (bccomp($chargedKg, '0', 3) === 1) {
                $wt = DisplayNumberFormatter::printWeightFromKg($chargedKg);
            } elseif (bccomp($packageCount, '0', 3) === 1) {
                $wt = DisplayNumberFormatter::quantity($packageCount).' Pkgs';
            } else {
                $wt = '—';
            }
            $rows[] = [
                'sr' => $idx + 1,
                'gr_memo' => $lr?->lr_number ?: ($line->description ?: '—'),
                'client_reference_number' => filled($line->client_reference_number) ? (string) $line->client_reference_number : '',
                'date' => $lr?->lr_date?->format('d-m-Y') ?: '—',
                'truck_no' => $lr?->vehicle?->registration_number ?: '—',
                'destination' => $lr?->toStation?->name ?: ($lr?->to_text ?: '—'),
                'party_inv' => $lr?->client_invoice_number ?: '—',
                'lc_number' => filled($line->lc_number) ? (string) $line->lc_number : '',
                'lc_date' => $line->lc_date?->format('d-m-Y') ?: '',
                'wt_pkgs' => $wt,
                'freight' => $this->moneyText($line->freight_amount ?? $line->line_total ?? 0, $includeFreight),
                'charges' => $this->moneyText($line->charges_amount ?? 0, $includeFreight),
                'shrt_dmg' => $this->moneyText($line->shortage_damage_amount ?? 0, $includeFreight),
                'amount' => $this->moneyText($line->line_total ?? 0, $includeFreight),
            ];
        }

        return [
            'bank' => $bank ? [
                'bank_name' => $bank->bank_name,
                'account_name' => $bank->account_holder_name ?: $bank->name,
                'account_number' => $bank->account_number,
                'ifsc' => $bank->ifsc,
            ] : null,
            'rows' => $rows,
            'taxable_value' => $this->moneyText($invoice->taxable_total, $includeFreight),
            'total_gst' => $this->moneyText($invoice->gst_amount, $includeFreight),
            'grand_total' => $this->moneyText($invoice->invoice_total, $includeFreight),
            'received_tds' => $includeFreight
                ? $this->moneyText($invoice->amount_received, true).' / '.$this->moneyText($tdsTotal, true)
                : '—',
            'balance_due' => $this->moneyText($invoice->balance_due, $includeFreight),
            'reverse_charge' => strtolower((string) data_get($invoice->gst_rate_snapshot, 'tax_liability', '')) === 'rcm' ? 'Yes' : 'No',
            'hide_gst_details' => $hideGstDetails,
            'document_heading' => (new CustomerInvoiceGstPrintPolicy)->documentHeading($hideGstDetails),
            'invoice_terms' => (new InvoicePrintTerms)->textForInvoice($invoice),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildPartloadChallanData(string $companyId, string $challanId, bool $includeFreight = true): ?array
    {
        $challan = PartloadChallan::query()
            ->where('company_id', $companyId)
            ->with([
                'branch',
                'fromStation',
                'toStation',
                'vehicle',
                'driver',
                'toAccountParty',
                'deliveryAtParty',
                'lines.toStation',
                'lines.lorryReceipt.goodsRows.goodsType',
                'lines.lorryReceipt.consignee',
            ])
            ->find($challanId);
        if ($challan === null) {
            return null;
        }

        $fmtKg = static fn (mixed $kg): string => DisplayNumberFormatter::printWeightFromKg($kg);

        $lines = [];
        $totalBookingFreight = DecimalMoney::zero();
        foreach ($challan->lines as $idx => $line) {
            $lr = $line->lorryReceipt;
            $itemNames = '';
            if ($lr !== null) {
                $itemNames = $lr->goodsRows
                    ->map(fn ($r) => $r->goods_description ?: $r->goodsType?->name)
                    ->filter()
                    ->unique()
                    ->implode(', ');
            }
            $freight = DecimalMoney::normalize($line->freight_amount ?? 0, 2);
            $totalBookingFreight = bcadd($totalBookingFreight, $freight, 2);
            $lines[] = [
                'sn' => $idx + 1,
                'gr_no' => $lr?->lr_number ?: '—',
                'pvt_marka' => $lr?->reference_by ?: '—',
                'nugs' => rtrim(rtrim((string) $line->packages, '0'), '.') ?: '0',
                'item_name' => filled($itemNames) ? $itemNames : '—',
                'to_station' => $line->toStation?->name ?: '—',
                'consignee_name' => $lr?->consignee?->name ?: '—',
                'weight' => DisplayNumberFormatter::printWeightFromKg($line->weight_kg),
                'freight' => $this->moneyText($freight, $includeFreight),
            ];
        }

        $crossingFreight = DecimalMoney::normalize($challan->crossing_freight ?? 0, 2);
        $leftTotal = bcadd($totalBookingFreight, $crossingFreight, 2);
        $labour = DecimalMoney::normalize($challan->labour_charge ?? 0, 2);
        $kat = DecimalMoney::normalize($challan->kat ?? 0, 2);
        $homeDelivery = DecimalMoney::normalize($challan->home_delivery_charge ?? 0, 2);
        $truckFreight = DecimalMoney::normalize($challan->truck_freight ?? 0, 2);
        $rightTotal = DecimalMoney::sum([$labour, $kat, $homeDelivery, $truckFreight], 2);
        $preparedBy = $challan->created_by_user_id
            ? (User::query()->whereKey($challan->created_by_user_id)->value('name') ?? '')
            : '';

        $branchAddr = implode(', ', array_filter([
            $challan->branch?->address,
            $challan->branch?->city,
            $challan->branch?->state,
            $challan->branch?->pin,
        ]));

        return [
            'branch_line' => trim($branchAddr.($challan->branch?->contact_number ? ', Phone: '.$challan->branch->contact_number : ''), ', '),
            'challan_no' => $challan->challan_number,
            'date' => $challan->challan_date?->format('d-M-Y') ?: '—',
            'truck_no' => $challan->vehicle?->registration_number ?: '—',
            'driver' => $challan->driver?->name ?: '—',
            'from' => $challan->fromStation?->name ?: '—',
            'to' => $challan->toStation?->name ?: '—',
            'lines' => $lines,
            'total_packages' => rtrim(rtrim((string) $challan->total_packages, '0'), '.') ?: '0',
            'total_weight' => DisplayNumberFormatter::printWeightFromKg($challan->total_weight_kg),
            'total_booking_freight' => $this->moneyText($totalBookingFreight, $includeFreight),
            'total_crossing_freight' => $this->moneyText($crossingFreight, $includeFreight),
            'left_total' => $this->moneyText($leftTotal, $includeFreight),
            'gst_tax' => $this->moneyText($challan->gst_amount ?? 0, $includeFreight),
            'cartage_dalali_pf' => $this->moneyText($challan->cartage_dalali_pf ?? 0, $includeFreight),
            'paid_bilty' => $this->moneyText($challan->paid_amount ?? 0, $includeFreight),
            'labour' => $this->moneyText($labour, $includeFreight),
            'kat' => $this->moneyText($kat, $includeFreight),
            'home_delivery' => $this->moneyText($homeDelivery, $includeFreight),
            'truck_freight' => $this->moneyText($truckFreight, $includeFreight),
            'right_total' => $this->moneyText($rightTotal, $includeFreight),
            'cash_receive' => $this->moneyText($challan->cash_received ?? 0, $includeFreight),
            'cash_paid' => $this->moneyText($challan->cash_payment ?? 0, $includeFreight),
            'net_amount' => $includeFreight
                ? $this->plainAmount($challan->total_amount ?? 0).' Dr To '.($challan->toAccountParty?->name ?: '—')
                : '—',
            'delivery_at' => $challan->deliveryAtParty?->name
                ?: ($challan->toStation?->name ?: '—'),
            'remark' => $challan->remark ?: '—',
            'prepared_by' => $preparedBy,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildPartloadMainChallanData(string $companyId, string $mainChallanId, bool $includeFreight = true): ?array
    {
        $main = PartloadMainChallan::query()
            ->where('company_id', $companyId)
            ->with([
                'branch',
                'fromStation',
                'toStation',
                'vehicle',
                'driver',
                'toAccountParty',
                'lines.challan.toStation',
            ])
            ->find($mainChallanId);
        if ($main === null) {
            return null;
        }

        $trimNum = static fn (mixed $v): string => rtrim(rtrim((string) ($v ?? '0'), '0'), '.') ?: '0';
        $fmtKg = static fn (mixed $kg): string => DisplayNumberFormatter::printWeightFromKg($kg);

        $lines = [];
        $totalPaidFrt = DecimalMoney::zero();
        $totalToPayFrt = DecimalMoney::zero();
        $totalLabCro = DecimalMoney::zero();
        $totalKatHd = DecimalMoney::zero();
        $totalBalance = DecimalMoney::zero();

        foreach ($main->lines as $idx => $line) {
            $ch = $line->challan;
            $paid = DecimalMoney::normalize($ch->paid_amount ?? 0, 2);
            $toPay = DecimalMoney::normalize($ch->to_pay_amount ?? 0, 2);
            $labCro = bcadd(
                DecimalMoney::normalize($ch->labour_charge ?? 0, 2),
                DecimalMoney::normalize($ch->crossing_freight ?? 0, 2),
                2,
            );
            $katHd = bcadd(
                DecimalMoney::normalize($ch->kat ?? 0, 2),
                DecimalMoney::normalize($ch->home_delivery_charge ?? 0, 2),
                2,
            );
            $bal = DecimalMoney::normalize($ch->total_amount ?? 0, 2);

            $totalPaidFrt = bcadd($totalPaidFrt, $paid, 2);
            $totalToPayFrt = bcadd($totalToPayFrt, $toPay, 2);
            $totalLabCro = bcadd($totalLabCro, $labCro, 2);
            $totalKatHd = bcadd($totalKatHd, $katHd, 2);
            $totalBalance = bcadd($totalBalance, $bal, 2);

            $lines[] = [
                'sn' => $idx + 1,
                'challan_no' => $ch?->challan_number ?: '—',
                'to_station' => $ch?->toStation?->name ?: '—',
                'nugs' => $trimNum($ch->total_packages ?? 0),
                'weight' => DisplayNumberFormatter::printWeightFromKg($ch->total_weight_kg ?? 0),
                'paid_frt' => $this->moneyText($paid, $includeFreight),
                'to_pay_frt' => $this->moneyText($toPay, $includeFreight),
                'lab_cro' => $includeFreight ? $this->plainAmount($labCro) : '—',
                'kat_hd' => $includeFreight ? $this->plainAmount($katHd) : '—',
                'balance_freight' => $this->moneyText($bal, $includeFreight),
            ];
        }

        $bookingFreight = bcadd(
            DecimalMoney::normalize($main->to_pay_amount ?? 0, 2),
            DecimalMoney::normalize($main->paid_amount ?? 0, 2),
            2,
        );
        $crossingFreight = DecimalMoney::normalize($main->crossing_freight ?? 0, 2);
        $leftTotal = bcadd($bookingFreight, $crossingFreight, 2);
        $labour = DecimalMoney::normalize($main->labour_charge ?? 0, 2);
        $kat = DecimalMoney::normalize($main->kat ?? 0, 2);
        $homeDelivery = DecimalMoney::normalize($main->home_delivery_charge ?? 0, 2);
        $truckFreight = DecimalMoney::normalize($main->truck_freight ?? 0, 2);
        $rightTotal = DecimalMoney::sum([$labour, $kat, $homeDelivery, $truckFreight], 2);
        $preparedBy = $main->created_by_user_id
            ? (User::query()->whereKey($main->created_by_user_id)->value('name') ?? '')
            : '';

        $branchAddr = implode(', ', array_filter([
            $main->branch?->address,
            $main->branch?->city,
            $main->branch?->state,
            $main->branch?->pin,
        ]));

        return [
            'branch_line' => trim($branchAddr.($main->branch?->contact_number ? ', Phone: '.$main->branch->contact_number : ''), ', '),
            'main_challan_no' => $main->main_challan_number,
            'date' => $main->main_challan_date?->format('d-M-Y') ?: '—',
            'truck_no' => $main->vehicle?->registration_number ?: '—',
            'driver' => $main->driver?->name ?: '—',
            'from' => $main->fromStation?->name ?: '—',
            'to' => $main->toStation?->name ?: '—',
            'lines' => $lines,
            'total_packages' => $trimNum($main->total_packages),
            'total_weight' => DisplayNumberFormatter::printWeightFromKg($main->total_weight_kg),
            'total_paid_frt' => $this->moneyText($totalPaidFrt, $includeFreight),
            'total_to_pay_frt' => $this->moneyText($totalToPayFrt, $includeFreight),
            'total_lab_cro' => $includeFreight ? $this->plainAmount($totalLabCro) : '—',
            'total_kat_hd' => $includeFreight ? $this->plainAmount($totalKatHd) : '—',
            'total_balance' => $this->moneyText($totalBalance, $includeFreight),
            'total_booking_freight' => $this->moneyText($bookingFreight, $includeFreight),
            'total_crossing_freight' => $this->moneyText($crossingFreight, $includeFreight),
            'left_total' => $this->moneyText($leftTotal, $includeFreight),
            'gst_tax' => $this->moneyText($main->gst_amount ?? 0, $includeFreight),
            'cartage_dalali_pf' => $this->moneyText($main->cartage_dalali_pf ?? 0, $includeFreight),
            'paid_bilty' => $this->moneyText($main->paid_amount ?? 0, $includeFreight),
            'labour' => $this->moneyText($labour, $includeFreight),
            'kat' => $this->moneyText($kat, $includeFreight),
            'home_delivery' => $this->moneyText($homeDelivery, $includeFreight),
            'truck_freight' => $this->moneyText($truckFreight, $includeFreight),
            'right_total' => $this->moneyText($rightTotal, $includeFreight),
            'cash_receive' => $this->moneyText($main->cash_received ?? 0, $includeFreight),
            'cash_paid' => $this->moneyText($main->cash_paid ?? 0, $includeFreight),
            'net_amount' => $includeFreight
                ? $this->plainAmount($main->total_amount ?? 0).' Dr To '.($main->toAccountParty?->name ?: '—')
                : '—',
            'remark' => $main->remark ?: '—',
            'prepared_by' => $preparedBy,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildPartloadDeliveryReceiptData(string $companyId, string $drId, bool $includeFreight = true): ?array
    {
        $dr = PartloadDeliveryReceipt::query()
            ->where('company_id', $companyId)
            ->with([
                'branch',
                'consignee',
                'lorryReceipt.consignor',
                'lorryReceipt.consignee',
                'lorryReceipt.fromStation',
                'lorryReceipt.toStation',
                'lorryReceipt.goodsRows.goodsType',
                'inwardLine.inwardRegister',
            ])
            ->find($drId);
        if ($dr === null) {
            return null;
        }

        $lr = $dr->lorryReceipt;
        $inward = $dr->inwardLine;
        $goodsRow = null;
        $packages = DecimalMoney::zero(3);
        $weightKg = DecimalMoney::zero(3);
        if ($lr !== null) {
            $goodsRow = $lr->goodsRows->first();
            $packages = DecimalMoney::sum($lr->goodsRows->pluck('package_count'), 3);
            $weightKg = DecimalMoney::sum($lr->goodsRows->pluck('charged_weight'), 3);
        }
        $goodsName = $goodsRow?->goods_description
            ?: $goodsRow?->goodsType?->name
            ?: '—';
        if ($inward !== null) {
            if (bccomp($packages, '0', 3) !== 1) {
                $packages = DecimalMoney::normalize($inward->packages, 3);
            }
            if (bccomp($weightKg, '0', 3) !== 1) {
                $weightKg = DecimalMoney::normalize($inward->weight_kg, 3);
            }
        }
        $weightStr = DisplayNumberFormatter::printWeightFromKg($weightKg);
        $basis = strtoupper((string) (
            $lr?->freight_payment_term?->label()
            ?: ($inward !== null ? $inward->basis_of_booking : null)
            ?? $dr->payment_mode->label()
        ));
        $preparedBy = $dr->created_by_user_id
            ? (User::query()->whereKey($dr->created_by_user_id)->value('name') ?? '')
            : '';

        return [
            'dr_number' => $dr->dr_number,
            'dr_date' => $dr->dr_date?->format('d/m/Y') ?: '—',
            'branch_address' => implode(', ', array_filter([
                $dr->branch?->address,
                $dr->branch?->city,
                $dr->branch?->state,
                $dr->branch?->pin,
            ])),
            'branch_mobile' => $dr->branch->contact_number ?? '',
            'consignee' => $dr->consignee?->name ?: ($lr?->consignee?->name ?: '—'),
            'consignor' => $lr?->consignor?->name ?: '—',
            'haste' => $dr->haste ?: ($inward?->private_marka ?: '—'),
            'gr_no' => $lr?->lr_number ?: '—',
            'from' => $lr?->fromStation?->name ?: '—',
            'goods_name' => $goodsName,
            'pvt_mark' => $lr?->reference_by ?: ($inward?->private_marka ?: '—'),
            'office_name' => $dr->branch?->name ?: '—',
            'lr_date' => $lr?->lr_date?->format('d/m/Y') ?: '—',
            'rec_date' => $inward?->inwardRegister?->inward_date?->format('d/m/Y') ?: ($dr->dr_date?->format('d/m/Y') ?: '—'),
            'nugs' => rtrim(rtrim((string) $packages, '0'), '.') ?: '0',
            'weight' => $weightStr,
            'basis' => $basis,
            'freight' => $includeFreight ? $this->plainAmount($dr->freight) : '—',
            'handling' => $includeFreight ? $this->plainAmount($dr->handling_charge) : '—',
            'delivery' => $includeFreight ? $this->plainAmount($dr->delivery_charge) : '—',
            'stationery' => $includeFreight ? $this->plainAmount($dr->stationery_charge) : '—',
            'demurrage' => $includeFreight ? $this->plainAmount($dr->demurrage) : '—',
            'other' => $includeFreight ? $this->plainAmount($dr->other_charge) : '—',
            'less' => $includeFreight ? $this->plainAmount($dr->less_amount) : '—',
            'gst_rate' => $this->plainAmount($dr->gst_rate),
            'gst_amount' => $includeFreight ? $this->plainAmount($dr->gst_amount) : '—',
            'total' => $includeFreight ? $this->plainAmount($dr->final_amount) : '—',
            'prepared_by' => strtoupper($preparedBy),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildTransporterVoucherData(string $companyId, string $voucherId, string $amountInWords = '', ?Branch $branch = null, bool $includeFreight = true): ?array
    {
        $voucher = TransporterVoucher::query()
            ->where('company_id', $companyId)
            ->with([
                'lorryHire.lorryReceipt.fromStation',
                'lorryHire.lorryReceipt.toStation',
                'lorryHire.lorryReceipt.vehicle',
                'lorryHire.transporter',
                'lorryHire.vehicle',
                'transporter',
                'bankCashAccount',
            ])
            ->find($voucherId);
        if ($voucher === null) {
            return null;
        }

        $branch ??= $voucher->branch_id ? Branch::query()->find($voucher->branch_id) : null;
        $hire = $voucher->lorryHire;
        $lr = $hire?->lorryReceipt;
        $fromLabel = $lr?->fromStation?->name ?: ($lr?->from_text ?: '');
        $toLabel = $lr?->toStation?->name ?: ($lr?->to_text ?: '');
        $route = trim($fromLabel.' -> '.$toLabel, ' ->');
        $truck = $hire?->vehicle?->registration_number ?: ($lr?->vehicle?->registration_number ?: '—');
        $payee = $voucher->transporter?->name ?: ($hire?->transporter?->name ?: '—');

        return [
            'branch_name' => $branch->name ?? '',
            'branch_mobile' => $branch->contact_number ?? '',
            'branch_address' => $branch->address ?? '',
            'voucher_number' => $voucher->voucher_number,
            'voucher_date' => $voucher->voucher_date?->format('d-m-Y') ?: '—',
            'status' => $voucher->status->label(),
            'lorry_hire' => $hire?->hire_number ?: '—',
            'lr_number' => $lr?->lr_number ?: '—',
            'payee' => $payee,
            'truck_driver' => $truck,
            'route' => $route !== '' ? $route : '—',
            'payment_type' => $voucher->payment_type->label(),
            'payment_mode' => $voucher->payment_mode?->label() ?: '—',
            'bank_cash_account' => $voucher->bankCashAccount?->name ?: '—',
            'amount_paid' => $this->moneyText($voucher->amount, $includeFreight),
            'amount_in_words' => $includeFreight ? $amountInWords : '',
            'remark' => $voucher->remark ?: '—',
        ];
    }

    private function moneyText(mixed $value, bool $includeFreight): string
    {
        if (! $includeFreight) {
            return '—';
        }

        return '₹'.$this->plainAmount($value);
    }

    private function plainAmount(mixed $value): string
    {
        $normalized = DecimalMoney::normalize($value, 2);
        $negative = str_starts_with($normalized, '-');
        $absolute = $negative ? substr($normalized, 1) : $normalized;
        [$whole, $fraction] = array_pad(explode('.', $absolute, 2), 2, '00');
        $fraction = str_pad(substr($fraction, 0, 2), 2, '0');
        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) ?? $whole;

        return ($negative ? '-' : '').$grouped.'.'.$fraction;
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function pdfBytesForDocument(array $document, ?string $html, string $subjectType): string
    {
        $chrome = new HeadlessChromePdfRenderer;
        $bytes = $html !== null ? $chrome->renderHtml($html) : null;

        if ($subjectType === 'subscription_invoice') {
            if (is_string($bytes) && str_starts_with($bytes, '%PDF')) {
                return $bytes;
            }

            $reason = $chrome->lastFailureReason()
                ?? ($html === null
                    ? 'Approved subscription invoice HTML was not available for PDF rendering.'
                    : 'Headless Chrome returned no PDF.');

            Log::error('Subscription invoice PDF rendering failed.', [
                'reason' => $reason,
            ]);

            throw new DocumentPrintException(
                'pdf_renderer_unavailable',
                'The subscription invoice PDF could not be generated. Please try again later or contact support.',
            );
        }

        if ($bytes === null) {
            return $this->renderer->render($document);
        }

        return $bytes;
    }

    private function subscriptionInvoicePdfFilename(string $invoiceNumber): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $invoiceNumber);

        return (trim((string) $safe, '-') ?: 'subscription-invoice').'.pdf';
    }
}
