@extends('print.template.layout')

@push('styles')
<style>
    .pb-outer { border: 1px solid #000; background: #fff; padding: 4px 4px 2px; height: 138mm; display: flex; flex-direction: column; box-sizing: border-box; }
    .pb-sheet { border: 1.5px solid #1e3a8a; padding: 6px; color: #1e3a8a; font-size: 9px; flex: 1; display: flex; flex-direction: column; }
    .pb-consignor { background: #ecfdf5 !important; }
    .pb-consignee { background: #e0f2fe !important; }
    .pb-driver { background: #ffe4e6 !important; }
    .pb-office { background: #fef3c7 !important; }
    .pb-title { font-size: 22px; font-weight: 800; color: #991b1b; text-transform: uppercase; text-align: center; line-height: 1.15; }
    .pb-grid { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); grid-template-rows: auto auto 1fr; gap: 6px; margin-top: 4px; flex: 1; }
    .pb-box { border: 1px solid #1e3a8a; border-radius: 6px; }
    .pb-table { width: 100%; height: 100%; border-collapse: collapse; table-layout: fixed; font-size: 8.5px; }
    .pb-table th, .pb-table td { border-right: 1px solid #1e3a8a; padding: 2px 4px; vertical-align: top; }
    .pb-table th:last-child, .pb-table td:last-child { border-right: none; }
    .pb-table thead tr { border-bottom: 1px solid #1e3a8a; }
    .pb-table tfoot tr { border-top: 1px solid #1e3a8a; border-bottom: 1px solid #1e3a8a; font-weight: 700; color: #000; }
    .pb-brand { margin-top: 2px; text-align: right; font-size: 7px; line-height: 1; font-weight: 700; color: #475569; }
    * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
    @page { margin: 5mm; }
    .sheet { padding: 0 !important; display: flex; flex-direction: column; gap: 6px; }
    .pb-outer { margin-bottom: 0; }
</style>
@endpush

@section('content')
@foreach (array_chunk($copies, 2) as $copyChunk)
<div class="sheet">
@foreach ($copyChunk as $copyIndex => $copy)
@php
    $globalIdx = ($loop->parent->index * 2) + $copyIndex;
    $page = $document['pages'][$globalIdx] ?? ($document['pages'][0] ?? null);
    $meta = collect($page['meta_pairs'] ?? [])->pluck('value', 'label');
    $parties = $page['party_boxes'] ?? [];
    $consignor = $parties[0] ?? null;
    $consignee = $parties[1] ?? null;
    $consignorName = $consignor['name'] ?? ($consignor['lines'][0] ?? 'Apex Manufacturing Pvt Ltd');
    $consigneeName = $consignee['name'] ?? ($consignee['lines'][0] ?? 'Horizon Logistics Hub');
    $goodsRows = $page['tables'][0]['rows'] ?? [];
    $summaryRows = $page['summary_rows'] ?? [];
    $totalRow = collect($summaryRows)->last();
    $lrNo = $document['document_number'] ?? 'LR-2026-0042';
    $lrDate = $document['document_date'] ?? '09-12-2026';
    $fromStation = $meta['From'] ?? $meta['From Station'] ?? 'Mumbai';
    $toStation = $meta['To'] ?? $meta['To Station'] ?? 'Pune';
    $hoCity = $company['city'] ?? $fromStation;
    $copyKeyLower = strtolower((string) (($copy['key'] ?? '').' '.($copy['label'] ?? '')));
    $tintClass = match (true) {
        str_contains($copyKeyLower, 'consignor') => 'pb-consignor',
        str_contains($copyKeyLower, 'driver') => 'pb-driver',
        str_contains($copyKeyLower, 'office') => 'pb-office',
        default => 'pb-consignee',
    };
    $showMoney = (bool) ($copy['show_money'] ?? true) && ($with_freight ?? true);
@endphp
<div class="pb-outer">
        <div class="pb-sheet {{ $tintClass }}">
            <div style="display:grid; grid-template-columns:repeat(3, 1fr); font-size:8px; font-weight:700; align-items:start;">
                <span>।। श्री गणेशाय नमः ।।</span>
                <span style="text-align:center;">।। ॐ श्री सतनाम साक्षी ।।</span>
                @php
                    $headerMobiles = collect([$company['mobile'] ?? null])
                        ->merge(collect($branches ?? [])->pluck('contact'))
                        ->filter(fn ($v) => is_string($v) && trim($v) !== '')
                        ->unique()
                        ->values();
                @endphp
                <span style="text-align:right; font-family:monospace; line-height:1.15;">
                    @foreach ($headerMobiles as $mob)
                        <div>M.: {{ $mob }}</div>
                    @endforeach
                </span>
            </div>
            <div style="border-bottom:1px solid #1e3a8a; padding-bottom:4px; margin-top:2px;">
                <div style="display:flex; align-items:center; gap:10px;">
                    @include('print.template.partials.company-logo', ['maxHeight' => '38px', 'maxWidth' => '90px'])
                    <div class="pb-title" style="flex:1;">{{ $company['name'] }}</div>
                </div>
                <div style="text-align:center; font-size:8px; font-weight:600; margin-top:2px;">
                    H.O. : {{ $company['address'] }}
                </div>
            </div>

            <div class="pb-grid">
                <div class="pb-box" style="grid-column: span 4; padding:4px 8px; display:flex; flex-direction:column; justify-content:center; font-size:10px; font-weight:700; color:#991b1b; line-height:1.35;">
                    <div>GSTIN : {{ $company['gstin'] }}</div>
                    <div>PAN No. : {{ $company['pan'] }}</div>
                </div>
                <div style="grid-column: span 4; display:flex; flex-direction:column; align-items:center; justify-content:center; text-align:center; padding:4px;">
                    <div style="font-size:15px; font-weight:800; color:#991b1b; line-height:1.15;">{{ $copy['label'] }}</div>
                    <div style="font-size:8.5px; font-weight:700;">AT OWNER'S RISK</div>
                </div>
                <div class="pb-box" style="grid-column: span 4; grid-row: span 2; display:grid; grid-template-columns:1fr 1fr; overflow:hidden; font-size:9px; font-weight:700;">
                    <div style="border-bottom:1px solid #1e3a8a; padding:3px 6px; display:flex; align-items:center;">G.R. No.:</div>
                    <div style="border-bottom:1px solid #1e3a8a; padding:3px 6px; display:flex; align-items:center; color:#000;">{{ $lrNo }}</div>
                    <div style="border-bottom:1px solid #1e3a8a; padding:3px 6px; display:flex; align-items:center;">DATE :</div>
                    <div style="border-bottom:1px solid #1e3a8a; padding:3px 6px; display:flex; align-items:center; color:#000;">{{ $lrDate }}</div>
                    <div style="border-bottom:1px solid #1e3a8a; padding:3px 6px; display:flex; align-items:center;">FROM :</div>
                    <div style="border-bottom:1px solid #1e3a8a; padding:3px 6px; display:flex; align-items:center; color:#000;">{{ $fromStation }}</div>
                    <div style="padding:3px 6px; display:flex; align-items:center;">TO. :</div>
                    <div style="padding:3px 6px; display:flex; align-items:center; color:#000;">{{ $toStation }}</div>
                </div>

                <div class="pb-box" style="grid-column: span 3; grid-row: span 2; display:flex; flex-direction:column; overflow:hidden; text-align:center; font-size:7.5px;">
                    <div style="flex:1; display:flex; flex-direction:column; justify-content:center; padding:4px; font-size:12px; font-weight:700; color:#991b1b; border-bottom:1px solid #1e3a8a;">
                        <div>नियमित सेवाएं</div>
                        <div>डेली सर्विस {{ $hoCity }} से</div>
                    </div>
                    @for ($i = 1; $i <= 4; $i++)
                        @php $br = $branches[$i - 1] ?? null; @endphp
                        <div style="flex:1; display:flex; flex-direction:column; justify-content:center; padding:3px; border-bottom:1px solid #1e3a8a;">
                            @if ($br !== null)
                                <div style="font-weight:700; color:#991b1b; text-decoration:underline;">{{ $br['name'] }}</div>
                                @if (! empty($br['address']))
                                    <div style="font-size:7px; color:#1e3a8a;">{{ $br['address'] }}</div>
                                @endif
                                @if (! empty($br['contact']))
                                    <div style="font-size:7px; color:#1e3a8a;">Mo. {{ $br['contact'] }}</div>
                                @endif
                            @elseif (! isset($document))
                                <div style="font-weight:700; color:#991b1b; text-decoration:underline;">Branch {{ $i }}</div>
                                <div style="font-size:7px; color:#1e3a8a;">Sample Address {{ $i }}</div>
                            @endif
                        </div>
                    @endfor
                    <div style="padding:4px; font-weight:700; color:#1e3a8a;">GOODS CONSIGNMENT NOTE</div>
                </div>

                <div class="pb-box" style="grid-column: span 5; padding:5px 8px; font-size:9px; line-height:1.35;">
                    <div><strong>Consignor :</strong> <span style="color:#000;">{{ $consignorName }}</span></div>
                    <div><strong>GSTIN :</strong> <span style="color:#000;"></span></div>
                    <div style="margin-top:2px;"><strong>Consignee :</strong> <span style="color:#000;">{{ $consigneeName }}</span></div>
                    <div><strong>GSTIN :</strong> <span style="color:#000;"></span></div>
                </div>

                <div style="grid-column: span 9; display:flex; flex-direction:column; gap:4px;">
                    <div class="pb-box" style="flex:1; overflow:hidden; position:relative;">
                        @if (($show_logo_watermark ?? true) && ! empty($company['logo_data_uri'] ?? null))
                            <div style="position:absolute; inset:0; display:flex; align-items:center; justify-content:center; pointer-events:none; z-index:0;">
                                <img
                                    src="{{ $company['logo_data_uri'] }}"
                                    alt=""
                                    style="max-height:110px; max-width:160px; object-fit:contain; opacity:0.12;"
                                >
                            </div>
                        @endif
                        <table class="pb-table">
                            <thead>
                                <tr>
                                    <th style="width:10%;">NAGS</th>
                                    <th style="width:34%;">DESCRIPTION OF GOODS<div style="font-size:7px; font-weight:400;">(Said to Contain)</div></th>
                                    <th style="width:14%;">ACT / CHG WT (KG)</th>
                                    <th style="width:10%;">RATE</th>
                                    <th style="width:18%;">PARTICULAR</th>
                                    <th style="width:16%;">AMOUNT</th>
                                </tr>
                            </thead>
                            <tbody>
                                @if (! empty($goodsRows))
                                    @php
                                        $maxRows = max(count($goodsRows), count($summaryRows));
                                    @endphp
                                    @for ($rowIdx = 0; $rowIdx < $maxRows; $rowIdx++)
                                        @php
                                            $row = $goodsRows[$rowIdx] ?? null;
                                            $chargeRow = $summaryRows[$rowIdx] ?? null;
                                        @endphp
                                        <tr style="color:#000;">
                                            <td style="text-align:center;">{{ $row[2] ?? '' }}</td>
                                            <td>{{ $row[1] ?? '' }}</td>
                                            <td style="text-align:center;">{{ isset($row[4]) && $row[4] !== '' ? (($row[3] ?? '').' / '.$row[4]) : ($row[3] ?? '') }}</td>
                                            <td style="text-align:right;">{{ $showMoney ? ($row[5] ?? '') : '' }}</td>
                                            <td>{{ $showMoney ? ($chargeRow['label'] ?? '') : ($rowIdx === 0 ? 'Total Freight' : '') }}</td>
                                            <td style="text-align:right;">{{ $showMoney ? ($chargeRow['value'] ?? '') : '' }}</td>
                                        </tr>
                                    @endfor
                                @else
                                    <tr style="color:#000;">
                                        <td style="text-align:center;">20</td>
                                        <td>Industrial Machinery Parts</td>
                                        <td style="text-align:center;">10000 KG</td>
                                        <td style="text-align:right;">{{ $showMoney ? '1,850.00' : '' }}</td>
                                        <td>Total Freight</td>
                                        <td style="text-align:right;">{{ $showMoney ? '18,500.00' : '' }}</td>
                                    </tr>
                                @endif
                                <tr style="height:100%;">
                                    <td></td>
                                    <td style="vertical-align:bottom; font-weight:700; color:#1e3a8a;">P.M.</td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td style="text-align:center;">{{ ! empty($goodsRows) ? collect($goodsRows)->sum(fn ($r) => (int) ($r[2] ?? 0)) : '20' }}</td>
                                    <td style="color:#1e3a8a;">
                                        @php
                                            $gstPayable = is_array($page['gst_payable_by'] ?? null) ? $page['gst_payable_by'] : null;
                                            $gstPayableOptions = is_array($gstPayable['options'] ?? null) && ! empty($gstPayable['applicable'])
                                                ? $gstPayable['options']
                                                : [];
                                        @endphp
                                        @if ($gstPayableOptions !== [])
                                            GST PAYABLE BY
                                            @foreach ($gstPayableOptions as $option)
                                                <span style="display:inline-block; margin-left:6px; white-space:nowrap;">{{ $option['label'] }} {{ ! empty($option['ticked']) ? '☑' : '☐' }}</span>
                                            @endforeach
                                        @else
                                            @php
                                                $liabilityNote = collect($page['notes'] ?? [])->first(
                                                    fn ($note) => str_starts_with((string) $note, 'GST Liability By:')
                                                );
                                            @endphp
                                            {{ $liabilityNote ?: '' }}
                                        @endif
                                    </td>
                                    <td style="text-align:center;">{{ isset($goodsRows[0][4]) && $goodsRows[0][4] !== '' ? (($goodsRows[0][3] ?? '').' / '.$goodsRows[0][4]) : ($goodsRows[0][3] ?? '10000 KG') }}</td>
                                    <td></td>
                                    <td style="text-align:right; color:#1e3a8a;">Total</td>
                                    <td style="text-align:right;">{{ $showMoney ? ($totalRow['value'] ?? '18,500.00') : 'TBB' }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <div style="display:grid; grid-template-columns:repeat(12, 1fr); padding:2px 4px 0; font-size:7.5px; line-height:1.25;">
                        <div style="grid-column: span 8;">
                            <div>1. Company is not responsible for rebooking after one month.</div>
                            <div>2. Company is not responsible for leakage and breakage.</div>
                            <div>3. All subject to local Jurisdiction only.</div>
                            <div style="font-weight:600;">तेल, घी व कांच के सामान की टूट फूट व लीकेज की जिम्मेदारी हमारी नहीं होगी।</div>
                        </div>
                        <div style="grid-column: span 4; display:flex; flex-direction:column; justify-content:space-between; text-align:right;">
                            <div style="font-size:8.5px; font-weight:700; color:#991b1b;">वास्ते : {{ $company['name'] }}</div>
                            <div style="margin-top:10px; font-weight:600;">Signature of the Transport operator</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="pb-brand">Digitally Managed by TruckBill (www.truckbill.in)</div>
    </div>
@endforeach
</div>
@endforeach
@endsection
