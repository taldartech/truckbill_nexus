<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadInvoice;
use App\Models\PartloadMainChallan;
use App\Models\TransporterVoucher;
use App\Models\TripInvoice;
use App\Support\Formatting\DisplayNumberFormatter;
use App\Support\Formatting\IndianAmountInWords;

/**
 * Resolves the authoritative Print Template (branch override -> company default -> system default)
 * and builds deterministic PDF-1.4 attachments for operational documents without external libraries.
 */
final class DocumentPrintAttachmentService
{
    public function __construct(
        private readonly PrintTemplateResolver $resolver = new PrintTemplateResolver(
            new PrintTemplateRegistry,
            new PrintTemplateEntitlement(new CompanyCapabilityResolver),
        ),
    ) {}

    /**
     * @return array{
     *     branch_id: string,
     *     subject_type: string,
     *     subject_id: string,
     *     document_type: string,
     *     template_key: string,
     *     template_name: string,
     *     layout_variant: string|null,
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
        $docType = $this->documentTypeForSubject($subjectType);
        if ($docType === null) {
            return null;
        }

        $resolved = $this->resolver->resolve($company, $branch, $docType);
        $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '-', strtolower($fallbackLabel ?: $subjectType.'-'.$subjectId));
        $slug = trim((string) $slug, '-') ?: 'document';

        return [
            'branch_id' => $branch->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'document_type' => $resolved['document_type'],
            'template_key' => $resolved['template_key'],
            'template_name' => $resolved['template_name'],
            'layout_variant' => $resolved['layout_variant'],
            'resolution' => $resolved['resolution'],
            'filename' => "{$slug}-{$resolved['template_key']}.pdf",
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{filename: string, bytes: string, template_key: string, resolution: string}|null
     */
    public function buildPdfForDelivery(string $companyId, array $payload): ?array
    {
        $subjectType = (string) ($payload['attachment_subject_type'] ?? '');
        $subjectId = (string) ($payload['attachment_subject_id'] ?? '');
        $branchId = (string) ($payload['attachment_branch_id'] ?? '');
        if ($subjectType === '' || $subjectId === '' || $branchId === '') {
            return null;
        }

        $company = Company::query()->find($companyId);
        $branch = Branch::query()->where('company_id', $companyId)->find($branchId);
        if ($company === null || $branch === null) {
            return null;
        }

        $meta = $this->resolveMetadata(
            $company,
            $branch,
            $subjectType,
            $subjectId,
            isset($payload['subject']) ? (string) $payload['subject'] : null,
        );
        if ($meta === null) {
            return null;
        }

        $lines = $this->summaryLines($company, $branch, $subjectType, $subjectId, $meta);

        return [
            'filename' => (string) ($payload['attachment_filename'] ?? $meta['filename']),
            'bytes' => $this->renderMinimalPdf($lines),
            'template_key' => $meta['template_key'],
            'resolution' => $meta['resolution'],
        ];
    }

    public function documentTypeForSubject(string $subjectType): ?PrintDocumentType
    {
        return match ($subjectType) {
            'lorry_receipt', 'bilty', 'partload_bilty' => PrintDocumentType::Bilty,
            'lorry_hire' => PrintDocumentType::LorryHire,
            'transporter_voucher' => PrintDocumentType::VoucherPayment,
            'broker_delivery', 'memo', 'memo_pod' => PrintDocumentType::MemoPod,
            'broker_invoice', 'partload_invoice' => PrintDocumentType::CustomerInvoice,
            'trip_invoice' => PrintDocumentType::TripInvoice,
            'payment_receipt' => PrintDocumentType::PaymentReceipt,
            'partload_challan' => PrintDocumentType::Challan,
            'partload_main_challan' => PrintDocumentType::MainChallan,
            'partload_delivery_receipt' => PrintDocumentType::DeliveryReceipt,
            default => null,
        };
    }

    /**
     * @param  array{document_type: string, template_key: string, template_name: string, layout_variant: string|null, resolution: string}  $meta
     * @return list<string>
     */
    private function summaryLines(
        Company $company,
        Branch $branch,
        string $subjectType,
        string $subjectId,
        array $meta,
    ): array {
        $lines = [
            'TRUCKBILL OPERATIONAL DOCUMENT',
            'Company: '.$company->name.' | Branch: '.$branch->name,
            'GSTIN: '.($company->gstin ?: 'Unregistered').' | Template: '.$meta['template_name'].' ['.$meta['template_key'].']',
            'Resolution: '.$meta['resolution'].($meta['layout_variant'] ? ' | Variant: '.$meta['layout_variant'] : ''),
            str_repeat('-', 72),
        ];

        $docLines = match ($subjectType) {
            'lorry_receipt', 'bilty', 'partload_bilty' => $this->lrLines($company, $subjectId),
            'lorry_hire' => $this->hireLines($company, $subjectId),
            'transporter_voucher' => $this->voucherLines($company, $subjectId),
            'broker_invoice' => $this->brokerInvoiceLines($company, $subjectId),
            'trip_invoice' => $this->tripInvoiceLines($company, $subjectId),
            'partload_invoice' => $this->partloadInvoiceLines($company, $subjectId),
            'partload_challan' => $this->challanLines($company, $subjectId),
            'partload_main_challan' => $this->mainChallanLines($company, $subjectId),
            'partload_delivery_receipt' => $this->deliveryReceiptLines($company, $subjectId),
            default => ['Document Ref: '.$subjectId],
        };

        return [...$lines, ...$docLines, str_repeat('-', 72), 'Digitally Managed by TruckBill'];
    }

    /** @return list<string> */
    private function lrLines(Company $company, string $id): array
    {
        $lr = LorryReceipt::query()->where('company_id', $company->id)->with(['consignor', 'consignee', 'fromStation', 'toStation', 'vehicle'])->find($id);
        if ($lr === null) {
            return ['Lorry Receipt: '.$id];
        }

        return [
            'Document: Bilty / Lorry Receipt '.$lr->lr_number,
            'Date: '.($lr->lr_date?->format('d-m-Y') ?? '-'),
            'Route: '.($lr->fromStation->name ?? $lr->from_text ?? '-').' -> '.($lr->toStation->name ?? $lr->to_text ?? '-'),
            'Consignor: '.($lr->consignor->name ?? '-').' | Consignee: '.($lr->consignee->name ?? '-'),
            'Vehicle: '.($lr->vehicle->registration_number ?? '-'),
            'Freight Total: '.DisplayNumberFormatter::amount($lr->freight_total),
        ];
    }

    /** @return list<string> */
    private function hireLines(Company $company, string $id): array
    {
        $hire = LorryHire::query()->where('company_id', $company->id)->with(['lorryReceipt', 'transporter', 'vehicle'])->find($id);
        if ($hire === null) {
            return ['Lorry Hire: '.$id];
        }

        return [
            'Document: Lorry Hire '.$hire->hire_number.' (LR: '.($hire->lorryReceipt->lr_number ?? '-').')',
            'Payee: '.($hire->transporter->name ?? '-').' | Vehicle: '.($hire->vehicle->registration_number ?? '-'),
            'Transporter Freight: '.DisplayNumberFormatter::amount($hire->freight_total),
            'TDS: '.DisplayNumberFormatter::amount($hire->tds_amount).' | Outstanding: '.DisplayNumberFormatter::amount($hire->outstanding_amount),
        ];
    }

    /** @return list<string> */
    private function voucherLines(Company $company, string $id): array
    {
        $v = TransporterVoucher::query()->where('company_id', $company->id)->with(['lorryHire.transporter', 'transporter'])->find($id);
        if ($v === null) {
            return ['Transporter Voucher: '.$id];
        }

        return [
            'Document: Voucher Payment '.$v->voucher_number.' | Date: '.($v->voucher_date?->format('d-m-Y') ?? '-'),
            'Payee: '.($v->transporter->name ?? $v->lorryHire->transporter->name ?? '-'),
            'Amount: '.DisplayNumberFormatter::amount($v->amount).' ('.(IndianAmountInWords::format($v->amount) ?? '').')',
            'Hire Ref: '.($v->lorryHire->hire_number ?? '-').' | Mode: '.($v->payment_mode?->label() ?? '-'),
        ];
    }

    /** @return list<string> */
    private function brokerInvoiceLines(Company $company, string $id): array
    {
        $inv = BrokerInvoice::query()->where('company_id', $company->id)->with(['billingCustomer'])->find($id);
        if ($inv === null) {
            return ['Customer Invoice: '.$id];
        }

        return [
            'Document: Customer Invoice '.$inv->invoice_number.' | Date: '.($inv->invoice_date?->format('d-m-Y') ?? '-'),
            'Bill To: '.($inv->billingCustomer->name ?? '-').' | GSTIN: '.($inv->billingCustomer->gstin ?? '-'),
            'Taxable: '.DisplayNumberFormatter::amount($inv->taxable_total).' | GST: '.DisplayNumberFormatter::amount($inv->gst_amount),
            'Invoice Total: '.DisplayNumberFormatter::amount($inv->invoice_total).' | Balance Due: '.DisplayNumberFormatter::amount($inv->balance_due),
            'Words: '.(IndianAmountInWords::format($inv->invoice_total) ?? '-'),
        ];
    }

    /** @return list<string> */
    private function tripInvoiceLines(Company $company, string $id): array
    {
        $inv = TripInvoice::query()->where('company_id', $company->id)->with(['billingCustomer'])->find($id);
        if ($inv === null) {
            return ['Trip Invoice: '.$id];
        }

        return [
            'Document: OwnFleet Trip Invoice '.$inv->invoice_number.' | Date: '.$inv->invoice_date->format('d-m-Y'),
            'Bill To: '.($inv->billingCustomer->name ?? '-'),
            'Taxable: '.DisplayNumberFormatter::amount($inv->taxable_total).' | GST: '.DisplayNumberFormatter::amount($inv->gst_amount),
            'Total: '.DisplayNumberFormatter::amount($inv->invoice_total).' | Balance Due: '.DisplayNumberFormatter::amount($inv->balance_due),
        ];
    }

    /** @return list<string> */
    private function partloadInvoiceLines(Company $company, string $id): array
    {
        $inv = PartloadInvoice::query()->where('company_id', $company->id)->with(['billingCustomer'])->find($id);
        if ($inv === null) {
            return ['Partload Invoice: '.$id];
        }

        return [
            'Document: Partload Invoice '.$inv->invoice_number.' | Date: '.$inv->invoice_date->format('d-m-Y'),
            'Bill To: '.($inv->billingCustomer->name ?? '-'),
            'Taxable: '.DisplayNumberFormatter::amount($inv->taxable_total).' | GST: '.DisplayNumberFormatter::amount($inv->gst_amount),
            'Total: '.DisplayNumberFormatter::amount($inv->invoice_total).' | Balance Due: '.DisplayNumberFormatter::amount($inv->balance_due),
        ];
    }

    /** @return list<string> */
    private function challanLines(Company $company, string $id): array
    {
        $c = PartloadChallan::query()->where('company_id', $company->id)->find($id);
        if ($c === null) {
            return ['Partload Challan: '.$id];
        }

        return [
            'Document: Partload Challan '.$c->challan_number.' | Date: '.($c->challan_date?->format('d-m-Y') ?? '-'),
            'Total Amount: '.DisplayNumberFormatter::amount($c->total_amount),
        ];
    }

    /** @return list<string> */
    private function mainChallanLines(Company $company, string $id): array
    {
        $mc = PartloadMainChallan::query()->where('company_id', $company->id)->find($id);
        if ($mc === null) {
            return ['Partload Main Challan: '.$id];
        }

        return [
            'Document: Partload Main Challan '.$mc->main_challan_number.' | Date: '.($mc->main_challan_date?->format('d-m-Y') ?? '-'),
            'Total Amount: '.DisplayNumberFormatter::amount($mc->total_amount),
        ];
    }

    /** @return list<string> */
    private function deliveryReceiptLines(Company $company, string $id): array
    {
        $dr = PartloadDeliveryReceipt::query()->where('company_id', $company->id)->find($id);
        if ($dr === null) {
            return ['Delivery Receipt: '.$id];
        }

        return [
            'Document: Delivery Receipt '.$dr->dr_number.' | Date: '.($dr->dr_date?->format('d-m-Y') ?? '-'),
            'Final Amount: '.DisplayNumberFormatter::amount($dr->final_amount),
        ];
    }

    /**
     * Generates a standards-compliant single-page PDF 1.4 document with clean Helvetica lines.
     *
     * @param  list<string>  $lines
     */
    private function renderMinimalPdf(array $lines): string
    {
        $streamLines = ["BT\n/F1 11 Tf\n48 790 Td\n16 TL\n"];
        foreach ($lines as $index => $raw) {
            $ascii = preg_replace('/[^\x20-\x7E]/', '', str_replace('₹', 'INR ', $raw)) ?? '';
            $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii);
            $streamLines[] = ($index === 0 ? "({$escaped}) Tj\n" : "T* ({$escaped}) Tj\n");
        }
        $streamLines[] = "ET\n";
        $stream = implode('', $streamLines);

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            5 => '<< /Length '.strlen($stream)." >>\nstream\n{$stream}endstream",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }
}
