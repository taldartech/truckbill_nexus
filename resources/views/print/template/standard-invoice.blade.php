@extends('print.template.layout')

@push('styles')
<style>
    .inv-sheet { padding: 8px; color: #0f172a; font-size: 11px; }
    .inv-frame { border: 1px solid #334155; padding: 4px; }
    .inv-inner { border: 2px solid #0f172a; padding: 12px; }
    .inv-title { text-align: center; font-size: 15px; font-weight: 800; letter-spacing: 1.2px; padding-bottom: 8px; border-bottom: 1.5px solid #0f172a; }
    .inv-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; padding: 10px 0; border-bottom: 1.5px solid #0f172a; }
    .inv-header-main { display: flex; align-items: flex-start; gap: 12px; min-width: 0; }
    .inv-company { font-size: 15px; font-weight: 800; text-transform: uppercase; }
    .inv-muted { font-size: 10.5px; color: #334155; overflow-wrap: break-word; }
    .inv-heading { text-align: right; font-size: 12px; font-weight: 800; white-space: nowrap; }
    .inv-party { display: grid; grid-template-columns: 1fr 1fr; border: 1px solid #334155; margin-top: 10px; align-items: stretch; }
    .inv-party-left { padding: 8px 10px; border-right: 1px solid #334155; }
    .inv-party-label { font-size: 9.5px; font-weight: 700; color: #475569; }
    .inv-party-name { font-size: 12px; font-weight: 700; margin-top: 2px; }
    .inv-meta { display: flex; flex-direction: column; height: 100%; font-size: 10.5px; }
    .inv-meta-row { display: flex; flex: 1; align-items: center; border-bottom: 1px solid #cbd5e1; min-height: 22px; }
    .inv-meta-row:last-child { border-bottom: 0; }
    .inv-meta-label { width: 42%; align-self: stretch; display: flex; align-items: center; padding: 4px 8px; border-right: 1px solid #cbd5e1; font-weight: 700; background: #f8fafc; }
    .inv-meta-value { flex: 1; padding: 4px 8px; }
    .inv-lines { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 9px; table-layout: fixed; }
    .inv-lines th, .inv-lines td { border: 1px solid #334155; padding: 4px 3px; vertical-align: middle; }
    .inv-lines th { background: #f8fafc; font-weight: 700; white-space: nowrap; }
    .inv-lines thead { display: table-header-group; }
    .inv-lines tr { break-inside: avoid; page-break-inside: avoid; }
    .inv-center { text-align: center; }
    .inv-nowrap { white-space: nowrap; }
    .inv-wrap { overflow-wrap: break-word; }
    .inv-money { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .inv-strong { font-weight: 700; }
    .inv-sub { display: block; font-size: 8px; font-weight: 400; color: #475569; white-space: normal; }
    .inv-foot { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 10px; align-items: stretch; }
    .inv-bank, .inv-summary { border: 1px solid #334155; }
    .inv-bank { padding: 8px 10px; font-size: 10px; line-height: 1.45; }
    .inv-summary { width: 100%; border-collapse: collapse; font-size: 10.5px; }
    .inv-summary td { padding: 5px 8px; border-bottom: 1px solid #cbd5e1; vertical-align: middle; }
    .inv-summary tr:last-child td { border-bottom: 0; }
    .inv-terms { margin-top: 8px; font-size: 8.5px; line-height: 1.35; }
    .inv-terms-title { font-weight: 700; margin: 0; }
    .inv-terms-body { margin: 2px 0 0; white-space: pre-wrap; }
    .inv-sign { margin-top: 16px; display: flex; justify-content: flex-end; }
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
    $billNo = $isReal ? (string) ($bill['bill_no'] ?? ($document['document_number'] ?? '')) : 'INV-2026-0105';
    $billDate = $isReal ? (string) ($bill['bill_date'] ?? ($document['document_date'] ?? '')) : '09-12-2026';
    $partyName = $isReal ? (string) ($bill['customer_name'] ?? '') : 'Apex Manufacturing Pvt Ltd';
    $partyAddress = $isReal ? (string) ($bill['customer_address'] ?? '') : 'MIDC Chakan, Pune, Maharashtra';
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
    $branchClean = 'Branch: '.($branchName !== '' ? $branchName : 'Main Branch');
    if (! $isReal && ! empty($branch_line)) {
        $previewBranch = preg_replace('/\s*·\s*.*$/', '', $branch_line);
        if (is_string($previewBranch) && $previewBranch !== '') {
            $branchClean = str_starts_with($previewBranch, 'Branch:') ? $previewBranch : 'Branch: '.$previewBranch;
        }
    }
    $headerPhone = trim((string) (($bill['phone'] ?? '') !== '' ? $bill['phone'] : ($document['header_phone'] ?? ($company['mobile'] ?? ''))));
    $headerEmail = trim((string) (($bill['email'] ?? '') !== '' ? $bill['email'] : ($document['header_email'] ?? ($company['email'] ?? ''))));
    $lines = is_array($bill['lines'] ?? null) ? $bill['lines'] : [];
    $summaryRows = is_array($bill['totals'] ?? null) ? $bill['totals'] : [];
    $bank = is_array($bill['bank'] ?? null) ? $bill['bank'] : null;
    $settlements = is_array($bill['settlements'] ?? null) ? $bill['settlements'] : [];
    $amountInWords = $showMoney ? trim((string) ($bill['amount_in_words'] ?? '')) : '';
    $declaration = $hideGstDetails ? '' : trim((string) ($bill['declaration'] ?? ''));
    $terms = trim((string) ($bill['invoice_terms'] ?? ($invoiceTerms ?? ($document['invoice_terms'] ?? ''))));
    $rcmText = (string) ($bill['reverse_charge'] ?? 'No');
    $sacCode = (string) ($bill['sac_code'] ?? '996511');
    $sampleMoney = $showMoney ? '₹18,500.00' : '—';
    $sampleZero = $showMoney ? '₹0.00' : '—';
@endphp
<div class="sheet inv-sheet">
    <div class="inv-frame">
        <div class="inv-inner">
            <div class="inv-title">TRANSPORTATION BILL</div>

            <div class="inv-header">
                <div class="inv-header-main">
                    @include('print.template.partials.company-logo', ['maxHeight' => '46px', 'maxWidth' => '90px'])
                    <div>
                        <div class="inv-company">{{ $company['name'] }}</div>
                        @if ($companyAddress !== '')
                            <div class="inv-muted">{{ $companyAddress }}</div>
                        @endif
                        <div class="inv-muted">{{ $branchClean }}</div>
                        @if ($headerPhone !== '')
                            <div class="inv-muted">Mob: {{ $headerPhone }}</div>
                        @endif
                        @if ($headerEmail !== '')
                            <div class="inv-muted">Email: {{ $headerEmail }}</div>
                        @endif
                    </div>
                </div>
                <div class="inv-heading">{{ $documentHeading }}</div>
            </div>

            <div class="inv-party">
                <div class="inv-party-left">
                    <div class="inv-party-label">TO / BILLING PARTY</div>
                    <div class="inv-party-name">{{ $partyName }}</div>
                    @if ($partyAddress !== '' && $partyAddress !== '—')
                        <div class="inv-muted" style="margin-top:2px;">{{ $partyAddress }}</div>
                    @endif
                    @if ($identityParts !== [])
                        <div style="font-size:10px; margin-top:4px;">{{ implode(' · ', $identityParts) }}</div>
                    @endif
                </div>
                <div class="inv-meta">
                    <div class="inv-meta-row"><div class="inv-meta-label">Bill No.</div><div class="inv-meta-value" style="font-weight:700;">{{ $billNo }}</div></div>
                    <div class="inv-meta-row"><div class="inv-meta-label">Bill Date</div><div class="inv-meta-value">{{ $billDate }}</div></div>
                    @if (! $hideGstDetails)
                        <div class="inv-meta-row"><div class="inv-meta-label">Supplier GSTIN</div><div class="inv-meta-value">{{ ($company['gstin'] ?? '') !== '' ? $company['gstin'] : '—' }}</div></div>
                    @endif
                    <div class="inv-meta-row"><div class="inv-meta-label">PAN No.</div><div class="inv-meta-value">{{ ($company['pan'] ?? '') !== '' ? $company['pan'] : '—' }}</div></div>
                    @if (! $hideGstDetails)
                        <div class="inv-meta-row"><div class="inv-meta-label">SAC / RCM</div><div class="inv-meta-value">{{ $sacCode }} · Reverse Charge: {{ $rcmText }}</div></div>
                    @endif
                </div>
            </div>

            <table class="inv-lines">
                <colgroup>
                    <col style="width:4%">
                    <col style="width:15%">
                    <col style="width:11%">
                    <col style="width:12%">
                    <col style="width:10%">
                    <col style="width:8%">
                    <col style="width:8%">
                    <col style="width:9%">
                    <col style="width:6%">
                    <col style="width:7%">
                    <col style="width:10%">
                </colgroup>
                <thead>
                    <tr>
                        <th>Sr.</th>
                        <th>GR / Memo No.</th>
                        <th>Date</th>
                        <th>Truck No.</th>
                        <th>Destination</th>
                        <th>Party Inv.</th>
                        <th class="inv-money">Wt / Pkgs</th>
                        <th class="inv-money">Freight</th>
                        <th class="inv-money">Charges</th>
                        <th class="inv-money">Shrt/Dmg</th>
                        <th class="inv-money">Amount (₹)</th>
                    </tr>
                </thead>
                <tbody>
                    @include('print.template.partials.invoice-item-rows')
                </tbody>
            </table>

            <div class="inv-foot">
                <div class="inv-bank">
                    <div style="font-weight:700;">BANK DETAILS</div>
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
                        <div style="margin-top:6px; font-weight:700;">Amount in Words: {{ $amountInWords }}</div>
                    @elseif (! $isReal)
                        <div style="margin-top:6px; font-weight:700;">Amount in Words: Rupees Eighteen Thousand Five Hundred Only</div>
                    @endif
                    @if ($declaration !== '')
                        <div style="margin-top:6px; color:#475569; font-size:9.5px;">{{ $declaration }}</div>
                    @elseif (! $isReal && ! $hideGstDetails)
                        <div style="margin-top:6px; color:#475569; font-size:9.5px;">Declaration: Services classified under SAC 996511 (Goods Transport Agency). GST charged under Forward Charge as applicable.</div>
                    @endif
                    @if ($settlements !== [])
                        <div style="margin-top:6px; border-top:1px solid #cbd5e1; padding-top:4px; font-size:9.5px;">
                            <div style="font-weight:700;">Settlements</div>
                            @foreach ($settlements as $settlement)
                                <div>
                                    {{ $settlement['date'] }} · Recd {{ $settlement['received'] }}
                                    @if (! empty($settlement['tds']))
                                        · TDS {{ $settlement['tds'] }}
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
                <table class="inv-summary">
                    @if ($summaryRows !== [])
                        @foreach ($summaryRows as $summary)
                            <tr>
                                <td style="{{ ! empty($summary['bold']) ? 'font-weight:700;' : '' }}">{{ $summary['label'] ?? '' }}</td>
                                <td class="inv-money" style="{{ ! empty($summary['bold']) ? 'font-weight:700;' : '' }}">{{ $showMoney ? ($summary['value'] ?? '') : '—' }}</td>
                            </tr>
                        @endforeach
                    @else
                        <tr><td>Taxable Value</td><td class="inv-money">{{ $sampleMoney }}</td></tr>
                        <tr><td>Total GST</td><td class="inv-money">{{ $sampleZero }}</td></tr>
                        <tr><td class="inv-strong">Grand Total</td><td class="inv-money inv-strong">{{ $sampleMoney }}</td></tr>
                        <tr><td>Received / Customer TDS</td><td class="inv-money">{{ $sampleZero }} / {{ $sampleZero }}</td></tr>
                        <tr><td class="inv-strong">Balance Due</td><td class="inv-money inv-strong">{{ $sampleMoney }}</td></tr>
                    @endif
                </table>
            </div>

            @if ($terms !== '')
                <div class="inv-terms">
                    <p class="inv-terms-title">Terms &amp; Conditions</p>
                    <p class="inv-terms-body">{{ $terms }}</p>
                </div>
            @endif

            <div class="inv-sign">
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
        @include('print.template.partials.truckbill-brand')
    </div>
</div>
@endsection
