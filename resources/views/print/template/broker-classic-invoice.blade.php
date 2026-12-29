@extends('print.template.layout')

@push('styles')
<style>
    .pb-table { width: 100%; border-collapse: collapse; font-size: 9.5px; table-layout: fixed; }
    .pb-table th, .pb-table td { border: 1px solid #000; padding: 3px 4px; vertical-align: middle; }
    .pb-table th { background: #f2f2f2; font-weight: 700; text-align: center; }
    .pb-table thead { display: table-header-group; }
    .pb-table tr { break-inside: avoid; page-break-inside: avoid; }
    .pb-nowrap { white-space: nowrap; }
    .pb-money { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .pb-wrap { overflow-wrap: break-word; white-space: normal; }
    .pb-sub { display: block; font-size: 8px; font-weight: 400; overflow-wrap: break-word; }
    .pb-terms { margin-top: 8px; font-size: 8.5px; line-height: 1.35; }
    .pb-terms-title { font-weight: 700; margin: 0; }
    .pb-terms-body { margin: 2px 0 0; white-space: pre-wrap; }
    @media print {
        body { padding: 0; background: #fff; }
        .sheet { margin: 0; box-shadow: none; width: auto; min-height: 0; padding: 8px; }
    }
</style>
@endpush

@section('content')
@php
    $isReal = isset($document);
    $page = $document['pages'][0] ?? null;
    $bill = is_array($page['classic_party_bill'] ?? null) ? $page['classic_party_bill'] : [];
    $hideGstDetails = (bool) ($bill['hide_gst_details'] ?? false);
    $showMoney = (bool) ($with_freight ?? true);
    $headerPhone = trim((string) (($bill['phone'] ?? '') !== '' ? $bill['phone'] : ($document['header_phone'] ?? ($company['mobile'] ?? ''))));
    $headerEmail = trim((string) (($bill['email'] ?? '') !== '' ? $bill['email'] : ($document['header_email'] ?? ($company['email'] ?? ''))));
    $companyAddress = trim((string) ($bill['company_address'] ?? ($company['address'] ?? '')));
    $branchName = trim((string) ($bill['branch_name'] ?? ''));
    $partyName = $isReal ? (string) ($bill['customer_name'] ?? '—') : 'Apex Manufacturing Pvt Ltd';
    $partyAddress = $isReal ? (string) ($bill['customer_address'] ?? '—') : 'Pune, Maharashtra';
    $customerGstin = trim((string) ($bill['customer_gstin'] ?? ''));
    $customerPan = trim((string) ($bill['customer_pan'] ?? ''));
    $customerState = trim((string) ($bill['customer_state'] ?? ''));
    if (! $isReal) {
        $customerGstin = '27AAACA1234B1Z2';
        $customerPan = 'AAACA1234B';
        $customerState = 'Maharashtra';
    }
    $billNo = $isReal ? (string) ($bill['bill_no'] ?? ($document['document_number'] ?? '')) : 'INV-2026-0105';
    $billDate = $isReal ? (string) ($bill['bill_date'] ?? ($document['document_date'] ?? '')) : '09-12-2026';
    $lines = is_array($bill['lines'] ?? null) ? $bill['lines'] : [];
    $totals = is_array($bill['totals'] ?? null) ? $bill['totals'] : [];
    $bank = is_array($bill['bank'] ?? null) ? $bill['bank'] : null;
    $amountInWords = $showMoney ? trim((string) ($bill['amount_in_words'] ?? '')) : '';
    $rcmNote = trim((string) ($bill['rcm_note'] ?? ''));
    $terms = trim((string) ($bill['invoice_terms'] ?? ($invoiceTerms ?? ($document['invoice_terms'] ?? ''))));
    $sampleMoney = $showMoney ? '18,500.00' : '—';
@endphp
<div class="sheet">
    <table class="pb-table">
        <colgroup>
            <col style="width:4%"><col style="width:18%"><col style="width:10%"><col style="width:12%">
            <col style="width:8%"><col style="width:8%"><col style="width:10%"><col style="width:7%">
            <col style="width:8%"><col style="width:8%"><col style="width:7%">
        </colgroup>
        <tbody>
            <tr><td colspan="11" style="text-align:center; font-weight:700; font-size:15px;">{{ $company['name'] }}</td></tr>
            <tr><td colspan="11" class="pb-wrap" style="text-align:center; font-weight:700; font-size:11.5px;">{{ $companyAddress !== '' ? $companyAddress : '—' }}</td></tr>
            @if ($headerPhone !== '')
                <tr><td colspan="11" style="text-align:center; font-size:10.5px;">Phone No: {{ $headerPhone }}</td></tr>
            @endif
            @if ($headerEmail !== '')
                <tr><td colspan="11" style="text-align:center; font-size:10.5px;">Email: {{ $headerEmail }}</td></tr>
            @endif
            <tr><td colspan="11" style="text-align:center; font-size:10.5px;">Branch: {{ $branchName !== '' ? $branchName : 'Main Branch' }}</td></tr>
            <tr><td colspan="11">&nbsp;</td></tr>
            <tr><td colspan="11" style="text-align:center; font-weight:700; font-size:12px;">TRANSPORTATION BILL</td></tr>
            <tr>
                <td colspan="5" style="font-weight:700;">To,</td>
                <td colspan="2"></td>
                <td colspan="4"></td>
            </tr>
            <tr>
                <td colspan="5" class="pb-wrap"><b>{{ $partyName }}</b></td>
                <td colspan="2"></td>
                <td colspan="2"><b>PAN No.:</b></td>
                <td colspan="2">{{ ($company['pan'] ?? '') !== '' ? $company['pan'] : '—' }}</td>
            </tr>
            <tr>
                <td colspan="5" class="pb-wrap"><b>{{ $partyAddress !== '' ? $partyAddress : '—' }}</b></td>
                <td colspan="2"></td>
                <td colspan="2"><b>Bill No.:</b></td>
                <td colspan="2"><b>{{ $billNo }}</b></td>
            </tr>
            <tr>
                <td colspan="5">{{ ($customerGstin !== '' && $customerGstin !== '—') ? 'GSTIN: '.$customerGstin : '' }}</td>
                <td colspan="2"></td>
                <td colspan="2"><b>Bill Date:</b></td>
                <td colspan="2"><b>{{ $billDate }}</b></td>
            </tr>
            <tr>
                <td colspan="5">{{ ($customerPan !== '' && $customerPan !== '—') ? 'PAN No.: '.$customerPan : '' }}</td>
                <td colspan="2"></td>
                @if (! $hideGstDetails)
                    <td colspan="2"><b>GSTIN:</b></td>
                    <td colspan="2">{{ ($company['gstin'] ?? '') !== '' ? $company['gstin'] : '—' }}</td>
                @else
                    <td colspan="4"></td>
                @endif
            </tr>
            <tr>
                <td colspan="5">State: {{ $customerState !== '' ? $customerState : '—' }}</td>
                <td colspan="2"></td>
                @if (! $hideGstDetails)
                    <td colspan="2"><b>Reverse Charge:</b></td>
                    <td colspan="2"><b>{{ $bill['reverse_charge'] ?? 'Yes' }}</b></td>
                @else
                    <td colspan="4"></td>
                @endif
            </tr>
            @if (! $hideGstDetails)
                <tr>
                    <td colspan="7"></td>
                    <td colspan="2"><b>SAC Code:</b></td>
                    <td colspan="2">{{ $bill['sac_code'] ?? '996511' }}</td>
                </tr>
            @endif
        </tbody>
        <thead>
            <tr>
                <th>Sr.</th><th>LR No.</th><th>Date</th><th>Truck No.</th><th>From</th><th>To</th>
                <th>Goods</th><th>Weight</th><th>Rate</th><th>Freight</th><th>Total</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($lines as $row)
                <tr>
                    <td style="text-align:center;">{{ $row['sr'] ?? '' }}</td>
                    <td>
                        {{ $row['lr_number'] ?? '—' }}
                        @if (! empty($row['client_reference_number']))
                            <span class="pb-sub">Reference Number: {{ $row['client_reference_number'] }}</span>
                        @endif
                        @if (! empty($row['memo_number']))
                            <span class="pb-sub">Memo: {{ $row['memo_number'] }}</span>
                        @endif
                    </td>
                    <td class="pb-nowrap">{{ $row['date'] ?? '—' }}</td>
                    <td class="pb-nowrap">{{ $row['truck_no'] ?? '—' }}</td>
                    <td class="pb-wrap">{{ $row['from'] ?? '—' }}</td>
                    <td class="pb-wrap">{{ $row['to'] ?? '—' }}</td>
                    <td class="pb-wrap">{{ $row['goods'] ?? '—' }}</td>
                    <td class="pb-money">{{ $showMoney ? ($row['weight'] ?? '—') : '—' }}</td>
                    <td class="pb-money">{{ $showMoney ? ($row['rate'] ?? '—') : '—' }}</td>
                    <td class="pb-money">{{ $showMoney ? ($row['freight'] ?? '—') : '—' }}</td>
                    <td class="pb-money"><b>{{ $showMoney ? ($row['total'] ?? '—') : '—' }}</b></td>
                </tr>
            @empty
                <tr>
                    <td style="text-align:center;">1</td>
                    <td>LR-2026-0042</td>
                    <td class="pb-nowrap">09-12-2026</td>
                    <td class="pb-nowrap">MH12AB4567</td>
                    <td>Mumbai</td>
                    <td>Pune</td>
                    <td>Machinery Parts</td>
                    <td class="pb-money">10 MT</td>
                    <td class="pb-money">1,850.00</td>
                    <td class="pb-money">{{ $sampleMoney }}</td>
                    <td class="pb-money"><b>{{ $sampleMoney }}</b></td>
                </tr>
            @endforelse
            @if ($totals !== [])
                @foreach ($totals as $total)
                    <tr>
                        <td colspan="9" style="text-align:right; font-weight:700;">{{ $total['label'] ?? '' }}</td>
                        <td colspan="2" class="pb-money"><b>{{ $showMoney ? ($total['value'] ?? '') : '—' }}</b></td>
                    </tr>
                @endforeach
            @else
                <tr><td colspan="9" style="text-align:right;"><b>Sub Total</b></td><td colspan="2" class="pb-money"><b>{{ $sampleMoney }}</b></td></tr>
                <tr><td colspan="9" style="text-align:right;">CGST (2.5%)</td><td colspan="2" class="pb-money">462.50</td></tr>
                <tr><td colspan="9" style="text-align:right;">SGST (2.5%)</td><td colspan="2" class="pb-money">462.50</td></tr>
                <tr><td colspan="9" style="text-align:right;"><b>Grand Total</b></td><td colspan="2" class="pb-money"><b>19,425.00</b></td></tr>
            @endif
            <tr>
                <td colspan="11"><b>Amount in Words:</b> {{ $amountInWords !== '' ? $amountInWords : (! $isReal ? 'Rupees Nineteen Thousand Four Hundred Twenty Five Only' : '—') }}</td>
            </tr>
            <tr>
                <td colspan="6" class="pb-wrap" style="padding:6px; vertical-align:top;">
                    <b>Bank Details:</b><br>
                    @if ($bank !== null)
                        Bank: {{ ($bank['bank_name'] ?? '') !== '' ? $bank['bank_name'] : '—' }}
                        · A/C: {{ ($bank['account_number'] ?? '') !== '' ? $bank['account_number'] : '—' }}
                        · IFSC: {{ ($bank['ifsc'] ?? '') !== '' ? $bank['ifsc'] : '—' }}
                    @elseif (! $isReal)
                        Bank: HDFC Bank · A/C: 50200012345678 · IFSC: HDFC0000123
                    @else
                        Payable to {{ $company['name'] }}
                    @endif
                    @if ($rcmNote !== '')
                        <br>{{ $rcmNote }}
                    @elseif (! $isReal && ! $hideGstDetails)
                        <br>GST payable under Reverse Charge Mechanism by recipient.
                    @endif
                </td>
                <td colspan="5" style="text-align:right; padding:18px 8px 6px; font-weight:700; vertical-align:bottom;">
                    For {{ $company['name'] }}
                </td>
            </tr>
        </tbody>
    </table>
    @if ($terms !== '')
        <div class="pb-terms">
            <p class="pb-terms-title">Terms &amp; Conditions</p>
            <p class="pb-terms-body">{{ $terms }}</p>
        </div>
    @endif
    @include('print.template.partials.truckbill-brand')
</div>
@endsection
