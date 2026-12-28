@extends('print.template.layout')

@section('content')
@php
    $isReal = isset($document);
    $page = $document['pages'][0] ?? null;
    $meta = collect($page['meta_pairs'] ?? [])->pluck('value', 'label');
    $party = $page['party_boxes'][0] ?? null;
    $partyLines = $party['lines'] ?? [];
    $table = $page['tables'][0] ?? null;
    $tableColumns = $table['columns'] ?? [];
    $tableRows = $table['rows'] ?? [];
    $summaryRows = $page['summary_rows'] ?? [];
    $notes = $page['notes'] ?? [];

    $billNo = $isReal ? ($document['document_number'] ?? '') : 'INV-2026-0105';
    $billDate = $isReal ? ($document['document_date'] ?? '') : '09-12-2026';
    $partyName = $isReal ? ($partyLines[0] ?? '') : 'Apex Manufacturing Pvt Ltd';
    $partyAddress = $isReal ? ($partyLines[1] ?? '') : 'MIDC Chakan, Pune, Maharashtra';
    $partyGstin = $isReal ? (! empty($partyLines[2]) ? $partyLines[2] : 'GSTIN: —') : 'GSTIN: 27AAACA1234B1Z2';
    $amountInWords = $isReal ? ($page['amount_in_words'] ?? '') : 'Rupees Eighteen Thousand Five Hundred Only';
    $std = $standardInvoice ?? null;
    $bill = is_array($page['standard_party_bill'] ?? null) ? $page['standard_party_bill'] : [];
    if ($isReal && $bill !== []) {
        $partyName = (string) ($bill['customer_name'] ?? $partyName);
        $partyAddress = (string) ($bill['customer_address'] ?? $partyAddress);
        $customerGstin = trim((string) ($bill['customer_gstin'] ?? ''));
        $partyGstin = ($customerGstin !== '' && $customerGstin !== '—') ? 'GSTIN: '.$customerGstin : '';
        $partyPan = trim((string) ($bill['customer_pan'] ?? ''));
    } else {
        $partyPan = $isReal ? '' : 'AAACA1234B';
    }
    $hideGstDetails = (bool) ($std['hide_gst_details'] ?? ($bill['hide_gst_details'] ?? false));
    $documentHeading = $std['document_heading'] ?? ($bill['document_heading'] ?? ($hideGstDetails ? 'INVOICE' : 'TAX INVOICE'));
    $rcmText = $std['reverse_charge'] ?? 'No';
    $showMoney = (bool) ($with_freight ?? true);
    if (! $showMoney) {
        $amountInWords = '';
        if (is_array($std)) {
            foreach (['taxable_value', 'total_gst', 'grand_total', 'received_tds', 'balance_due'] as $moneyKey) {
                $std[$moneyKey] = '—';
            }
            foreach ($std['rows'] ?? [] as $rowIndex => $row) {
                foreach (['freight', 'charges', 'shrt_dmg', 'amount'] as $moneyKey) {
                    $std['rows'][$rowIndex][$moneyKey] = '—';
                }
            }
        }
        foreach ($summaryRows as $rowIndex => $row) {
            if (is_array($row)) {
                $summaryRows[$rowIndex]['value'] = '—';
            }
        }
    }
    $sampleMoney = $showMoney ? '₹18,500.00' : '—';
    $sampleZero = $showMoney ? '₹0.00' : '—';
    $branchClean = ! empty($branch_line) ? preg_replace('/\s*·\s*.*$/', '', $branch_line) : '';
    if ($branchClean === '' || $branchClean === null) {
        $fallbackBranch = trim((string) ($bill['branch_name'] ?? ''));
        $branchClean = 'Branch: '.($fallbackBranch !== '' ? $fallbackBranch : 'Main Branch');
    } elseif (! str_starts_with($branchClean, 'Branch:')) {
        $branchClean = 'Branch: '.$branchClean;
    }
    $documentBag = is_array($document ?? null) ? $document : [];
    $headerPhone = trim((string) (($bill['phone'] ?? '') !== '' ? $bill['phone'] : ($documentBag['header_phone'] ?? ($company['mobile'] ?? ''))));
    $headerEmail = trim((string) (($bill['email'] ?? '') !== '' ? $bill['email'] : ($documentBag['header_email'] ?? ($company['email'] ?? ''))));
@endphp
<div class="sheet" style="padding:12px;">
    <div style="border:1px solid #334155; padding:4px;">
    <div style="border:2px solid #0f172a; padding:14px; font-family:Arial, sans-serif; color:#0f172a; font-size:11px;">
        <div style="text-align:center; font-size:15px; font-weight:800; letter-spacing:1.2px; padding-bottom:8px; border-bottom:1.5px solid #0f172a;">
            TRANSPORTATION BILL
        </div>

        <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; padding:10px 0; border-bottom:1.5px solid #0f172a;">
            <div style="display:flex; align-items:center; gap:12px;">
                @include('print.template.partials.company-logo', ['maxHeight' => '46px', 'maxWidth' => '90px'])
                <div>
                    <div style="font-size:15px; font-weight:800; text-transform:uppercase;">{{ $company['name'] }}</div>
                    <div style="font-size:10.5px; color:#334155;">{{ $company['address'] }}</div>
                    <div style="font-size:10.5px; color:#334155;">{{ $branchClean }}</div>
                    @if ($headerPhone !== '')
                        <div style="font-size:10.5px; color:#334155;">Mob: {{ $headerPhone }}</div>
                    @endif
                    @if ($headerEmail !== '')
                        <div style="font-size:10.5px; color:#334155;">Email: {{ $headerEmail }}</div>
                    @endif
                </div>
            </div>
            <div style="text-align:right;">
                <div style="font-size:12px; font-weight:800;">{{ $documentHeading }}</div>
            </div>
        </div>

        <div style="display:grid; grid-template-columns:1fr 1fr; border:1px solid #334155; margin-top:10px;">
            <div style="padding:8px 10px; border-right:1px solid #334155;">
                <div style="font-size:9.5px; font-weight:700; color:#475569;">TO / BILLING PARTY</div>
                <div style="font-size:12px; font-weight:700; margin-top:2px;">{{ $partyName }}</div>
                @if ($partyAddress !== '')
                    <div style="font-size:10px; color:#334155; margin-top:2px;">{{ $partyAddress }}</div>
                @endif
                @if ($partyGstin !== '')
                    <div style="font-size:10px; margin-top:4px;">{{ $partyGstin }}</div>
                @endif
                @if ($partyPan !== '' && $partyPan !== '—')
                    <div style="font-size:10px; margin-top:2px;">PAN: {{ $partyPan }}</div>
                @endif
            </div>
            <div>
                <table style="width:100%; border-collapse:collapse; font-size:10.5px;">
                    <tr><td style="padding:3px 8px; border-bottom:1px solid #cbd5e1; border-right:1px solid #cbd5e1; font-weight:700; width:42%;">Bill No.</td><td style="padding:3px 8px; border-bottom:1px solid #cbd5e1; font-weight:700;">{{ $billNo }}</td></tr>
                    <tr><td style="padding:3px 8px; border-bottom:1px solid #cbd5e1; border-right:1px solid #cbd5e1; font-weight:700;">Bill Date</td><td style="padding:3px 8px; border-bottom:1px solid #cbd5e1;">{{ $billDate }}</td></tr>
                    @if (! $hideGstDetails)
                    <tr><td style="padding:3px 8px; border-bottom:1px solid #cbd5e1; border-right:1px solid #cbd5e1; font-weight:700;">Supplier GSTIN</td><td style="padding:3px 8px; border-bottom:1px solid #cbd5e1;">{{ $company['gstin'] ?: '—' }}</td></tr>
                    @endif
                    <tr><td style="padding:3px 8px; border-bottom:1px solid #cbd5e1; border-right:1px solid #cbd5e1; font-weight:700;">PAN No.</td><td style="padding:3px 8px; {{ $hideGstDetails ? '' : 'border-bottom:1px solid #cbd5e1;' }}">{{ $company['pan'] ?: '—' }}</td></tr>
                    @if (! $hideGstDetails)
                    <tr><td style="padding:3px 8px; border-right:1px solid #cbd5e1; font-weight:700;">SAC / RCM</td><td style="padding:3px 8px;">996511 · Reverse Charge: {{ $rcmText }}</td></tr>
                    @endif
                </table>
            </div>
        </div>

        <table style="width:100%; border-collapse:collapse; margin-top:10px; font-size:9.5px;">
            @if ($std !== null && ! empty($std['rows']))
                <thead>
                    <tr style="background:#f8fafc;">
                        <th style="border:1px solid #334155; padding:4px 5px;">Sr.</th>
                        <th style="border:1px solid #334155; padding:4px 5px;">GR / Memo No.</th>
                        <th style="border:1px solid #334155; padding:4px 5px;">Date</th>
                        <th style="border:1px solid #334155; padding:4px 5px;">Truck No.</th>
                        <th style="border:1px solid #334155; padding:4px 5px;">Destination</th>
                        <th style="border:1px solid #334155; padding:4px 5px;">Party Inv.</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Wt / Pkgs</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Freight</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Charges</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Shrt/Dmg</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Amount (₹)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($std['rows'] as $row)
                        <tr>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:center;">{{ $row['sr'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">
                                {{ $row['gr_memo'] }}
                                @if (! empty($row['client_reference_number']))
                                    <div>Reference Number: {{ $row['client_reference_number'] }}</div>
                                @endif
                            </td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['date'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['truck_no'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['destination'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['party_inv'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['wt_pkgs'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['freight'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['charges'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['shrt_dmg'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right; font-weight:700;">{{ $row['amount'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            @elseif ($isReal && ! empty($tableColumns))
                <thead>
                    <tr style="background:#f8fafc;">
                        @foreach ($tableColumns as $col)
                            <th style="border:1px solid #334155; padding:4px 5px; width:{{ $col['width'] ?? 'auto' }}%; text-align:{{ $col['align'] ?? 'left' }};">{{ $col['label'] ?? '' }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($tableRows as $row)
                        <tr>
                            @foreach ($row as $idx => $cell)
                                @php $align = $tableColumns[$idx]['align'] ?? 'left'; @endphp
                                <td style="border:1px solid #334155; padding:4px 5px; text-align:{{ $align }}; white-space:pre-line;">{{ $cell }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            @else
                <thead>
                    <tr style="background:#f8fafc;">
                        <th style="border:1px solid #334155; padding:4px 6px;">Sr.</th>
                        <th style="border:1px solid #334155; padding:4px 6px;">GR / Memo No.</th>
                        <th style="border:1px solid #334155; padding:4px 6px;">Date</th>
                        <th style="border:1px solid #334155; padding:4px 6px;">Truck No.</th>
                        <th style="border:1px solid #334155; padding:4px 6px;">Destination</th>
                        <th style="border:1px solid #334155; padding:4px 6px;">Party Inv.</th>
                        <th style="border:1px solid #334155; padding:4px 6px; text-align:right;">Wt / Pkgs</th>
                        <th style="border:1px solid #334155; padding:4px 6px; text-align:right;">Freight</th>
                        <th style="border:1px solid #334155; padding:4px 6px; text-align:right;">Charges</th>
                        <th style="border:1px solid #334155; padding:4px 6px; text-align:right;">Shrt/Dmg</th>
                        <th style="border:1px solid #334155; padding:4px 6px; text-align:right;">Amount (₹)</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td style="border:1px solid #334155; padding:5px 6px; text-align:center;">1</td>
                        <td style="border:1px solid #334155; padding:5px 6px;">LR-2026-0042</td>
                        <td style="border:1px solid #334155; padding:5px 6px;">09-12-2026</td>
                        <td style="border:1px solid #334155; padding:5px 6px;">MH12AB4567</td>
                        <td style="border:1px solid #334155; padding:5px 6px;">Pune</td>
                        <td style="border:1px solid #334155; padding:5px 6px;">—</td>
                        <td style="border:1px solid #334155; padding:5px 6px; text-align:right;">10 MT</td>
                        <td style="border:1px solid #334155; padding:5px 6px; text-align:right;">{{ $sampleMoney }}</td>
                        <td style="border:1px solid #334155; padding:5px 6px; text-align:right;">{{ $sampleZero }}</td>
                        <td style="border:1px solid #334155; padding:5px 6px; text-align:right;">{{ $sampleZero }}</td>
                        <td style="border:1px solid #334155; padding:5px 6px; text-align:right; font-weight:700;">{{ $sampleMoney }}</td>
                    </tr>
                </tbody>
            @endif
        </table>

        <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-top:10px;">
            <div style="border:1px solid #334155; padding:8px 10px; font-size:10px; line-height:1.45;">
                @if ($std !== null)
                    @if (! empty($std['bank']))
                        <div style="font-weight:700;">BANK DETAILS</div>
                        <div>Bank: {{ $std['bank']['bank_name'] }}</div>
                        <div>A/C Holder: {{ $std['bank']['account_name'] }}</div>
                        <div>A/C No: {{ $std['bank']['account_number'] }} · IFSC: {{ $std['bank']['ifsc'] }}</div>
                    @endif
                    @if ($amountInWords !== '')
                        <div style="margin-top:6px; font-weight:700;">Amount in Words: {{ $amountInWords }}</div>
                    @endif
                    @if (! $hideGstDetails)
                    <div style="margin-top:6px; color:#475569; font-size:9.5px;">Declaration: Services classified under SAC 996511 (Goods Transport Agency). GST charged under Forward Charge as applicable.</div>
                    @endif
                @elseif ($isReal)
                    @if ($amountInWords !== '')
                        <div style="font-weight:700;">Amount in Words: {{ $amountInWords }}</div>
                    @endif
                    @foreach ($notes as $note)
                        <div style="margin-top:4px; color:#334155; font-size:9.5px;">{{ $note }}</div>
                    @endforeach
                @else
                    <div style="font-weight:700;">BANK DETAILS</div>
                    <div>Bank: HDFC Bank</div>
                    <div>A/C Holder: {{ $company['name'] }}</div>
                    <div>A/C No: 50200012345678 · IFSC: HDFC0000123</div>
                    <div style="margin-top:6px; font-weight:700;">Amount in Words: {{ $amountInWords }}</div>
                    <div style="margin-top:6px; color:#475569; font-size:9.5px;">Declaration: Services classified under SAC 996511 (Goods Transport Agency). GST charged under Forward Charge as applicable.</div>
                @endif
            </div>
            <div style="border:1px solid #334155; font-size:10.5px;">
                @if ($std !== null)
                    <div style="display:flex; justify-content:space-between; padding:5px 8px; border-bottom:1px solid #cbd5e1;"><span>Taxable Value</span><span>{{ $std['taxable_value'] }}</span></div>
                    @if (! $hideGstDetails)
                    <div style="display:flex; justify-content:space-between; padding:5px 8px; border-bottom:1px solid #cbd5e1;"><span>Total GST</span><span>{{ $std['total_gst'] }}</span></div>
                    @endif
                    <div style="display:flex; justify-content:space-between; padding:5px 8px; border-bottom:1px solid #cbd5e1; font-weight:700;"><span>Grand Total</span><span>{{ $std['grand_total'] }}</span></div>
                    <div style="display:flex; justify-content:space-between; padding:5px 8px; border-bottom:1px solid #cbd5e1;"><span>Received / Customer TDS</span><span>{{ $std['received_tds'] }}</span></div>
                    <div style="display:flex; justify-content:space-between; padding:5px 8px; font-weight:700;"><span>Balance Due</span><span>{{ $std['balance_due'] }}</span></div>
                @elseif ($isReal && ! empty($summaryRows))
                    @foreach ($summaryRows as $sIdx => $sRow)
                        <div style="display:flex; justify-content:space-between; padding:5px 8px; {{ $sIdx < count($summaryRows) - 1 ? 'border-bottom:1px solid #cbd5e1;' : '' }} {{ ! empty($sRow['bold']) ? 'font-weight:700;' : '' }}">
                            <span>{{ $sRow['label'] ?? '' }}</span>
                            <span>{{ $sRow['value'] ?? '' }}</span>
                        </div>
                    @endforeach
                @else
                    <div style="display:flex; justify-content:space-between; padding:5px 8px; border-bottom:1px solid #cbd5e1;"><span>Taxable Value</span><span>{{ $sampleMoney }}</span></div>
                    <div style="display:flex; justify-content:space-between; padding:5px 8px; border-bottom:1px solid #cbd5e1;"><span>Total GST</span><span>{{ $sampleZero }}</span></div>
                    <div style="display:flex; justify-content:space-between; padding:5px 8px; border-bottom:1px solid #cbd5e1; font-weight:700;"><span>Grand Total</span><span>{{ $sampleMoney }}</span></div>
                    <div style="display:flex; justify-content:space-between; padding:5px 8px; border-bottom:1px solid #cbd5e1;"><span>Received / Customer TDS</span><span>{{ $sampleZero }} / {{ $sampleZero }}</span></div>
                    <div style="display:flex; justify-content:space-between; padding:5px 8px; font-weight:700;"><span>Balance Due</span><span>{{ $sampleMoney }}</span></div>
                @endif
            </div>
        </div>

        @include('print.template.partials.invoice-terms')

        <div style="text-align:right; margin-top:26px; border-top:1px solid #334155; padding-top:6px; font-weight:700; font-size:10.5px;">
            For {{ $company['name'] }} · Authorised Signatory
        </div>
    </div>
    @include('print.template.partials.truckbill-brand')
    </div>
</div>
@endsection
