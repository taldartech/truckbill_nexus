@extends('print.template.layout')

@push('styles')
<style>
    .cmp-sheet { padding: 8px; color: #111827; font-size: 10.5px; }
    .cmp-frame { border: 1.5px solid #2FB36F; border-radius: 6px; padding: 8px; box-shadow: inset 0 0 0 1px #d1fae5; }
    .cmp-band { display: flex; justify-content: space-between; align-items: center; gap: 10px; background: linear-gradient(to right, #2FB36F, #2D8CFF); color: #fff; border-radius: 4px; padding: 8px 10px; margin-bottom: 8px; }
    .cmp-band-main { display: flex; align-items: center; gap: 8px; min-width: 0; }
    .cmp-kicker { font-size: 10px; font-weight: 600; text-transform: uppercase; }
    .cmp-name { font-size: 14px; font-weight: 700; }
    .cmp-band p { margin: 1px 0; font-size: 9.5px; color: #eaf8ff; overflow-wrap: break-word; }
    .cmp-head { text-align: right; white-space: nowrap; font-size: 10px; }
    .cmp-party { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; border: 1px solid #a7f3d0; background: #f0fdf4; padding: 6px; margin-bottom: 8px; font-size: 10px; }
    .cmp-right { text-align: right; }
    .cmp-lines { width: 100%; border-collapse: collapse; margin-bottom: 8px; font-size: 8.5px; table-layout: fixed; }
    .cmp-lines th, .cmp-lines td { border: 1px solid #334155; padding: 3px; vertical-align: middle; }
    .cmp-lines th { background: #ecfdf5; font-weight: 700; white-space: nowrap; font-size: 7.5px; }
    .cmp-lines thead { display: table-header-group; }
    .cmp-lines tr { break-inside: avoid; page-break-inside: avoid; }
    .inv-center { text-align: center; }
    .inv-nowrap { white-space: nowrap; }
    .inv-wrap { overflow-wrap: break-word; }
    .inv-money { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .inv-strong { font-weight: 700; }
    .inv-sub { display: block; font-size: 7.5px; font-weight: 400; color: #475569; }
    .cmp-foot { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; align-items: stretch; }
    .inv-summary { width: 100%; border-collapse: collapse; border: 1px solid #334155; font-size: 10px; }
    .inv-summary td { padding: 4px 6px; border-bottom: 1px solid #cbd5e1; }
    .inv-terms { margin-top: 8px; font-size: 8px; line-height: 1.35; }
    .inv-terms-title { font-weight: 700; margin: 0; }
    .inv-terms-body { margin: 2px 0 0; white-space: pre-wrap; }
    .cmp-sign { margin-top: 8px; display: flex; justify-content: space-between; align-items: flex-end; }
    .inv-sign-block { min-width: 170px; max-width: 48%; text-align: right; font-weight: 700; font-size: 10px; }
    .inv-sign-line { border-top: 1px solid #334155; padding-top: 4px; }
    .inv-sign img { display: block; margin: 0 0 4px auto; max-height: 36px; object-fit: contain; }
    .inv-sign-space { height: 24px; }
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
    $documentHeading = $hideGstDetails ? 'INVOICE (COMPACT)' : 'TAX INVOICE (COMPACT)';
    $showMoney = (bool) ($with_freight ?? true);
    $invoiceNumber = $isReal ? (string) ($bill['invoice_number'] ?? ($document['document_number'] ?? '')) : 'INV-2026-0105';
    $billDate = $isReal ? (string) ($bill['bill_date'] ?? ($document['document_date'] ?? '')) : '09-12-2026';
    $partyName = $isReal ? (string) ($bill['customer_name'] ?? '—') : 'Apex Manufacturing Pvt Ltd';
    $partyAddress = $isReal ? (string) ($bill['customer_address'] ?? '—') : 'MIDC Chakan, Pune, Maharashtra';
    $customerGstin = trim((string) ($bill['customer_gstin'] ?? ''));
    $customerPan = trim((string) ($bill['customer_pan'] ?? ''));
    if (! $isReal) {
        $customerGstin = '27AAACA1234B1Z2';
        $customerPan = 'AAACA1234B';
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
<div class="sheet cmp-sheet">
    <div class="cmp-frame">
        <div class="cmp-band">
            <div class="cmp-band-main">
                @include('print.template.partials.company-logo', ['maxHeight' => '36px', 'maxWidth' => '64px'])
                <div>
                    <div class="cmp-kicker">{{ $documentHeading }}</div>
                    <div class="cmp-name">{{ $company['name'] }}</div>
                    <p>Branch: {{ $branchName !== '' ? $branchName : 'Main Branch' }}</p>
                    @if ($identityBits !== [])
                        <p>{{ implode(' · ', $identityBits) }}</p>
                    @endif
                    @if ($headerEmail !== '')
                        <p>Email: {{ $headerEmail }}</p>
                    @endif
                </div>
            </div>
            <div class="cmp-head">
                <p style="font-weight:700;">{{ $invoiceNumber }}</p>
                <p>Date: {{ $billDate }}</p>
                @if (! $hideGstDetails)
                    <p>SAC: {{ $bill['sac_code'] ?? '996511' }}</p>
                @endif
            </div>
        </div>

        <div class="cmp-party">
            <div>
                <strong>Bill To:</strong> {{ $partyName }}<br>
                <span style="overflow-wrap:break-word;">{{ $partyAddress }}</span>
            </div>
            <div class="cmp-right">
                @if ($customerGstin !== '' && $customerGstin !== '—')
                    <span>GSTIN: {{ $customerGstin }}</span><br>
                @endif
                @if ($customerPan !== '' && $customerPan !== '—')
                    <span>PAN: {{ $customerPan }}</span>
                @endif
                @if (! $hideGstDetails)
                    <br><span>RCM: {{ $bill['reverse_charge'] ?? 'No' }}</span>
                @endif
            </div>
        </div>

        <table class="cmp-lines">
            <colgroup>
                <col style="width:4%"><col style="width:15%"><col style="width:11%"><col style="width:12%">
                <col style="width:10%"><col style="width:8%"><col style="width:8%"><col style="width:9%">
                <col style="width:6%"><col style="width:7%"><col style="width:10%">
            </colgroup>
            <thead>
                <tr>
                    <th>Sr.</th><th>GR / Memo</th><th>Date</th><th>Truck</th><th>Destination</th><th>Party Inv.</th>
                    <th class="inv-money">Wt/Pkgs</th><th class="inv-money">Freight</th><th class="inv-money">Chg</th>
                    <th class="inv-money">Shrt/Dmg</th><th class="inv-money">Total (₹)</th>
                </tr>
            </thead>
            <tbody>
                @include('print.template.partials.invoice-item-rows')
            </tbody>
        </table>

        <div class="cmp-foot">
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
                    <div style="margin-top:6px; font-size:9px;">{{ $declaration }}</div>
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

        <div class="cmp-sign">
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
@endsection
