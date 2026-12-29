@extends('print.template.layout')

@push('styles')
<style>
    .mod-sheet { padding: 10px; color: #0f172a; font-size: 11px; }
    .mod-frame { border: 1px solid #94a3b8; border-radius: 4px; overflow: hidden; }
    .mod-band { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; background: #2FB36F; color: #fff; padding: 12px 14px; border-bottom: 2px solid #23965C; }
    .mod-band-main { display: flex; align-items: flex-start; gap: 10px; min-width: 0; }
    .mod-name { font-size: 16px; font-weight: 800; text-transform: uppercase; }
    .mod-band p { margin: 1px 0; font-size: 10px; overflow-wrap: break-word; }
    .mod-head { text-align: right; white-space: nowrap; }
    .mod-head-title { font-size: 20px; font-weight: 800; letter-spacing: 0.6px; line-height: 1; }
    .mod-body { padding: 12px; }
    .mod-party { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; border: 1px solid #cbd5e1; border-radius: 4px; padding: 10px; }
    .mod-chip { display: inline-block; border: 1px solid #cceedd; background: #E9F7F0; color: #23965C; font-size: 9px; font-weight: 700; text-transform: uppercase; padding: 2px 8px; border-radius: 3px; }
    .mod-right { text-align: right; font-size: 10.5px; }
    .mod-lines { width: 100%; border-collapse: collapse; margin-top: 12px; font-size: 9px; table-layout: fixed; }
    .mod-lines th, .mod-lines td { border: 1px solid #334155; padding: 4px 3px; vertical-align: middle; }
    .mod-lines th { background: #E9F7F0; color: #175c38; font-weight: 700; white-space: nowrap; font-size: 8px; }
    .mod-lines thead { display: table-header-group; }
    .mod-lines tr { break-inside: avoid; page-break-inside: avoid; }
    .inv-center { text-align: center; }
    .inv-nowrap { white-space: nowrap; }
    .inv-wrap { overflow-wrap: break-word; }
    .inv-money { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .inv-strong { font-weight: 700; }
    .inv-sub { display: block; font-size: 8px; font-weight: 400; color: #475569; }
    .mod-foot { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-top: 10px; border-top: 1px solid #cbd5e1; padding-top: 8px; align-items: stretch; }
    .inv-summary { width: 100%; border-collapse: collapse; border: 1px solid #334155; font-size: 10.5px; }
    .inv-summary td { padding: 5px 8px; border-bottom: 1px solid #cbd5e1; }
    .inv-terms { margin-top: 8px; font-size: 8.5px; line-height: 1.35; }
    .inv-terms-title { font-weight: 700; margin: 0; }
    .inv-terms-body { margin: 2px 0 0; white-space: pre-wrap; }
    .mod-sign { margin-top: 10px; display: flex; justify-content: space-between; align-items: flex-end; }
    .inv-sign-block { min-width: 180px; max-width: 48%; text-align: right; font-weight: 700; font-size: 10.5px; }
    .inv-sign-line { border-top: 1px solid #334155; padding-top: 4px; }
    .inv-sign img { display: block; margin: 0 0 4px auto; max-height: 42px; object-fit: contain; }
    .inv-sign-space { height: 28px; }
    @media print {
        body { padding: 0; background: #fff; }
        .sheet { margin: 0; box-shadow: none; width: auto; min-height: 0; padding: 0; }
    }
</style>
@endpush

@section('content')
@php
    $isReal = isset($document);
    $page = $document['pages'][0] ?? null;
    $bill = is_array($page['standard_party_bill'] ?? null) ? $page['standard_party_bill'] : [];
    $hideGstDetails = (bool) ($bill['hide_gst_details'] ?? false);
    $documentHeading = $bill['document_heading'] ?? ($hideGstDetails ? 'INVOICE' : 'TAX INVOICE');
    $showMoney = (bool) ($with_freight ?? true);
    $invoiceNumber = $isReal ? (string) ($bill['invoice_number'] ?? ($document['document_number'] ?? '')) : 'INV-2026-0105';
    $billNo = $isReal ? (string) ($bill['bill_no'] ?? $invoiceNumber) : 'INV-2026-0105';
    $billDate = $isReal ? (string) ($bill['bill_date'] ?? ($document['document_date'] ?? '')) : '09-12-2026';
    $dueDate = $isReal ? (string) ($bill['due_date'] ?? '—') : '24-12-2026';
    $partyName = $isReal ? (string) ($bill['customer_name'] ?? '—') : 'Apex Manufacturing Pvt Ltd';
    $partyAddress = $isReal ? (string) ($bill['customer_address'] ?? '—') : 'MIDC Chakan, Pune, Maharashtra';
    $customerGstin = trim((string) ($bill['customer_gstin'] ?? ''));
    $customerPan = trim((string) ($bill['customer_pan'] ?? ''));
    if (! $isReal) {
        $customerGstin = '27AAACA1234B1Z2';
        $customerPan = 'AAACA1234B';
    }
    $identityParts = [];
    if ($customerGstin !== '' && $customerGstin !== '—') {
        $identityParts[] = 'GSTIN: '.$customerGstin;
    }
    if ($customerPan !== '' && $customerPan !== '—') {
        $identityParts[] = 'PAN: '.$customerPan;
    }
    $companyAddress = trim((string) ($bill['company_address'] ?? ($company['address'] ?? '')));
    $branchName = trim((string) ($bill['branch_name'] ?? ''));
    $headerPhone = trim((string) (($bill['phone'] ?? '') !== '' ? $bill['phone'] : ($document['header_phone'] ?? ($company['mobile'] ?? ''))));
    $headerEmail = trim((string) (($bill['email'] ?? '') !== '' ? $bill['email'] : ($document['header_email'] ?? ($company['email'] ?? ''))));
    $lines = is_array($bill['lines'] ?? null) ? $bill['lines'] : [];
    $summaryRows = is_array($bill['totals'] ?? null) ? $bill['totals'] : [];
    $bank = is_array($bill['bank'] ?? null) ? $bill['bank'] : null;
    $amountInWords = $showMoney ? trim((string) ($bill['amount_in_words'] ?? '')) : '';
    $declaration = $hideGstDetails ? '' : trim((string) ($bill['declaration'] ?? ''));
    $terms = trim((string) ($bill['invoice_terms'] ?? ($invoiceTerms ?? ($document['invoice_terms'] ?? ''))));
    $sampleMoney = $showMoney ? '₹18,500.00' : '—';
    $sampleZero = $showMoney ? '₹0.00' : '—';
    $identityBits = [];
    if (! $hideGstDetails) {
        $identityBits[] = 'GSTIN: '.(($company['gstin'] ?? '') !== '' ? $company['gstin'] : '—');
    }
    if (($company['pan'] ?? '') !== '') {
        $identityBits[] = 'PAN: '.$company['pan'];
    }
    if ($headerPhone !== '') {
        $identityBits[] = 'Mob: '.$headerPhone;
    }
@endphp
<div class="sheet mod-sheet">
    <div class="mod-frame">
        <div class="mod-band">
            <div class="mod-band-main">
                @include('print.template.partials.company-logo', ['maxHeight' => '46px', 'maxWidth' => '80px'])
                <div>
                    <div class="mod-name">{{ $company['name'] }}</div>
                    @if ($companyAddress !== '')
                        <p>{{ $companyAddress }}</p>
                    @endif
                    <p>Branch: {{ $branchName !== '' ? $branchName : 'Main Branch' }}</p>
                    @if ($identityBits !== [])
                        <p>{{ implode(' · ', $identityBits) }}</p>
                    @endif
                    @if ($headerEmail !== '')
                        <p>Email: {{ $headerEmail }}</p>
                    @endif
                </div>
            </div>
            <div class="mod-head">
                <div class="mod-head-title">{{ $documentHeading }}</div>
                <p style="font-weight:700; font-size:12px;">{{ $invoiceNumber }}</p>
                <p>Date: {{ $billDate }}</p>
            </div>
        </div>
        <div class="mod-body">
            <div class="mod-party">
                <div>
                    <span class="mod-chip">Billing Details</span>
                    <div style="margin-top:4px; font-weight:700; font-size:12px;">{{ $partyName }}</div>
                    <div style="font-size:10px; overflow-wrap:break-word;">{{ $partyAddress }}</div>
                    @if ($identityParts !== [])
                        <div style="font-size:10px;">{{ implode(' · ', $identityParts) }}</div>
                    @endif
                </div>
                <div class="mod-right">
                    <p><strong>Bill No.:</strong> {{ $billNo }}</p>
                    <p><strong>Bill Date:</strong> {{ $billDate }}</p>
                    <p><strong>Due Date:</strong> {{ $dueDate }}</p>
                    @if (! $hideGstDetails)
                        <p><strong>SAC Code:</strong> {{ $bill['sac_code'] ?? '996511' }}</p>
                        <p><strong>Reverse Charge:</strong> {{ $bill['reverse_charge'] ?? 'No' }}</p>
                    @endif
                </div>
            </div>

            <table class="mod-lines">
                <colgroup>
                    <col style="width:4%"><col style="width:15%"><col style="width:11%"><col style="width:12%">
                    <col style="width:10%"><col style="width:8%"><col style="width:8%"><col style="width:9%">
                    <col style="width:6%"><col style="width:7%"><col style="width:10%">
                </colgroup>
                <thead>
                    <tr>
                        <th>Sr.</th><th>GR / Memo</th><th>Date</th><th>Truck No.</th><th>Destination</th><th>Party Inv.</th>
                        <th class="inv-money">Wt / Pkgs</th><th class="inv-money">Freight</th><th class="inv-money">Charges</th>
                        <th class="inv-money">Shrt/Dmg</th><th class="inv-money">Amount (₹)</th>
                    </tr>
                </thead>
                <tbody>
                    @include('print.template.partials.invoice-item-rows')
                </tbody>
            </table>

            <div class="mod-foot">
                <div>
                    <div style="font-weight:700; text-transform:uppercase; font-size:10px;">Bank Details</div>
                    @if ($bank !== null)
                        <div>Bank: {{ ($bank['bank_name'] ?? '') !== '' ? $bank['bank_name'] : '—' }}</div>
                        <div>A/C Holder: {{ ($bank['account_name'] ?? '') !== '' ? $bank['account_name'] : $company['name'] }}</div>
                        <div>A/C No: {{ ($bank['account_number'] ?? '') !== '' ? $bank['account_number'] : '—' }} · IFSC: {{ ($bank['ifsc'] ?? '') !== '' ? $bank['ifsc'] : '—' }}</div>
                    @elseif (! $isReal)
                        <div>Bank: HDFC Bank</div>
                        <div>A/C Holder: {{ $company['name'] }}</div>
                        <div>A/C No: 50200012345678 · IFSC: HDFC0000123</div>
                    @else
                        <div>Payable to {{ $company['name'] }} ({{ $branchName !== '' ? $branchName : 'Main Branch' }})</div>
                    @endif
                    @if ($amountInWords !== '')
                        <div style="margin-top:4px; font-weight:700;">Amount in Words: {{ $amountInWords }}</div>
                    @elseif (! $isReal)
                        <div style="margin-top:4px; font-weight:700;">Amount in Words: Rupees Eighteen Thousand Five Hundred Only</div>
                    @endif
                    @if ($declaration !== '')
                        <div style="margin-top:6px; font-size:9.5px;">{{ $declaration }}</div>
                    @endif
                </div>
                @include('print.template.partials.invoice-tax-summary')
            </div>

            @if ($terms !== '')
                <div class="inv-terms">
                    <p class="inv-terms-title">Terms &amp; Conditions</p>
                    <p class="inv-terms-body">{{ $terms }}</p>
                </div>
            @endif

            <div class="mod-sign">
                @include('print.template.partials.truckbill-brand')
                <div class="inv-sign-block">
                    @if (! empty($company['signature_data_uri']))
                        <img src="{{ $company['signature_data_uri'] }}" alt="Authorized signature">
                    @else
                        <div class="inv-sign-space"></div>
                    @endif
                    <div class="inv-sign-line">For {{ $company['name'] }} · Authorised Signatory</div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
