@extends('print.template.layout')

@push('styles')
<style>
    .pl-bi-sheet { border: 1.5px solid #000; font-size: 9.5px; background: #fff; color: #000; position: relative; padding: 3px 4px; }
    .pl-bi-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .pl-bi-table td, .pl-bi-table th { border: 1px solid #000; padding: 3px 5px; vertical-align: top; }
    .pl-bi-table th { background: #e8e8e8; font-weight: 700; text-align: center; font-size: 10.5px; }
    .pl-bi-pay-box { border: 1.5px solid #000; padding: 2px 12px; font-weight: 800; font-size: 11.5px; display: inline-block; margin-top: 2px; min-width: 96px; text-align: center; }
    .pl-bi-terms { font-size: 7.5px; line-height: 1.35; }
    .pl-bi-grid-wrap { position: relative; }
    .pl-bi-stamp {
        position: absolute;
        top: 22px;
        right: 0;
        bottom: 22px;
        width: 14%;
        display: flex;
        align-items: center;
        justify-content: center;
        pointer-events: none;
        z-index: 2;
    }
    .pl-bi-stamp span {
        transform: rotate(-90deg);
        font-size: 18px;
        font-weight: 700;
        letter-spacing: 1px;
        white-space: nowrap;
        opacity: 0.85;
        border: 2px solid #000;
        padding: 3px 8px;
        background: #fff;
    }
</style>
@endpush

@push('styles')
<style>
    @page { margin: 5mm; }
    .sheet { padding: 0 !important; display: flex; flex-direction: column; gap: 6px; }
    .pl-bi-outer { border: 1px solid #334155; padding: 4px; background: #fff; }
    .pl-bi-sheet { border: 1.5px solid #000; padding: 8px 10px; font-family: Arial, sans-serif; color: #000; font-size: 10px; }
    .pl-bi-grid-wrap { height: auto !important; overflow: visible !important; }
    .pl-bi-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .pl-bi-table th, .pl-bi-table td { border: 1px solid #000; padding: 3px 4px; vertical-align: top; word-break: break-word; }
    .pl-bi-terms { font-size: 8px; line-height: 1.3; }
    .pl-bi-pay-box { display: inline-block; border: 1.5px solid #000; padding: 2px 10px; font-weight: 800; font-size: 11px; margin-top: 2px; }
    .pl-bi-brand { text-align: right; font-size: 7px; color: #475569; margin-top: 2px; }
</style>
@endpush

@section('content')
@foreach (array_chunk($copies, 2) as $copyChunk)
<div class="sheet">
@foreach ($copyChunk as $copyIndex => $copy)
@php
    $globalIdx = ($loop->parent->index * 2) + $copyIndex;
    $page = $document['pages'][$globalIdx] ?? ($document['pages'][0] ?? null);
    $isReal = isset($document) && $page !== null;
    $meta = collect($page['meta_pairs'] ?? [])->pluck('value', 'label');
    $parties = $page['party_boxes'] ?? [];
    $consignor = $parties[0] ?? null;
    $consignee = $parties[1] ?? null;
    $consignorName = $isReal ? ($consignor['name'] ?? ($consignor['lines'][0] ?? '—')) : 'Apex Manufacturing Pvt Ltd';
    $consigneeName = $isReal ? ($consignee['name'] ?? ($consignee['lines'][0] ?? '—')) : 'Horizon Logistics Hub';
    $extractField = static function (array $lines, string $prefix): string {
        foreach ($lines as $line) {
            if (is_string($line) && stripos($line, $prefix) !== false) {
                return trim(substr($line, stripos($line, $prefix) + strlen($prefix)));
            }
        }
        return '';
    };
    $consignorGst = $isReal ? $extractField($consignor['lines'] ?? [], 'GSTIN:') : '27AAACA1234B1Z2';
    $consignorMob = $isReal ? $extractField($consignor['lines'] ?? [], 'Mob:') : '9820012345';
    $consigneeGst = $isReal ? $extractField($consignee['lines'] ?? [], 'GSTIN:') : '27AABCH5678C1Z9';
    $consigneeMob = $isReal ? $extractField($consignee['lines'] ?? [], 'Mob:') : '9830000005';
    $fromStation = $isReal ? ($meta['From'] ?? $meta['From Station'] ?? '—') : 'Mumbai';
    $toStation = $isReal ? ($meta['To'] ?? $meta['To Station'] ?? '—') : 'Pune';
    $lrNo = $isReal ? ($document['document_number'] ?? '—') : 'LR-2026-0042';
    $lrDate = $isReal ? ($document['document_date'] ?? '—') : '09-Dec-2026';
    $goodsRows = $page['tables'][0]['rows'] ?? [];
    $summaryRows = $page['summary_rows'] ?? [];
    $totalRow = collect($summaryRows)->last();
    $totalPkgs = $isReal ? (string) collect($goodsRows)->sum(fn ($r) => (int) ($r[2] ?? 0)) : '20';
    $formatRowWeight = static function (?array $gr): string {
        if ($gr === null) {
            return '';
        }
        $act = (string) ($gr[3] ?? '');
        $chg = (string) ($gr[4] ?? '');
        if ($act !== '' && $chg !== '') {
            return $act.' / '.$chg;
        }

        return $act !== '' ? $act : $chg;
    };
    $totalWt = $isReal
        ? ($formatRowWeight($goodsRows[0] ?? null) ?: '—')
        : '10000 KG / 10000 KG';
    $showAmount = (bool) ($copy['show_money'] ?? true) && ($with_freight ?? true);
    $paymentStamp = $showAmount ? ($meta['Booking Basis'] ?? 'TO PAY') : 'TBB';
@endphp
<div class="pl-bi-outer">
    <div class="pl-bi-sheet">
        <table class="pl-bi-table">
            <tr>
                <td colspan="3" style="border:none; border-bottom:1.5px solid #000;">
                    <div style="display:flex; align-items:center; gap:10px;">
                        @include('print.template.partials.company-logo', ['maxHeight' => '40px', 'maxWidth' => '95px'])
                        <div style="flex:1;">
                            <div style="font-size:15px; font-weight:800; text-transform:uppercase;">{{ $company['name'] }}</div>
                        </div>
                    </div>
                    <div style="font-size:8.5px;">{{ $company['address'] }}, Phone: {{ $company['mobile'] }}</div>
                </td>
                <td colspan="2" style="border:none; border-bottom:1.5px solid #000; text-align:right;">
                    <div style="font-size:12px; font-weight:700;">Bilty / Tax Invoice</div>
                    <div class="pl-bi-pay-box">{{ $paymentStamp }}</div>
                </td>
            </tr>
            <tr>
                <td colspan="2" style="width:40%;">
                    <b>Consignor:</b> <span style="font-weight:700; font-size:10.5px;">{{ $consignorName }}</span><br>
                    <b>GST:</b> <span style="display:inline-block; min-width:70px;">{{ $consignorGst }}</span> <b>Mob:</b> {{ $consignorMob }}<br>
                    <b>From Station:</b> {{ $fromStation }}
                </td>
                <td colspan="2" style="width:40%;">
                    <b>Consignee:</b> <span style="font-weight:700; font-size:10.5px;">{{ $consigneeName }}</span><br>
                    <b>GST:</b> <span style="display:inline-block; min-width:70px;">{{ $consigneeGst }}</span> <b>Mob:</b> {{ $consigneeMob }}<br>
                    <b>To Station:</b> <b>{{ $toStation }}</b>
                </td>
                <td style="width:20%;">
                    <b>Bilty No: <span style="font-size:12px;">{{ $lrNo }}</span></b><br>
                    <b>Date:</b> {{ $lrDate }}
                </td>
            </tr>
        </table>

        <div class="pl-bi-grid-wrap">
            @if (! $showAmount)
                <div class="pl-bi-stamp"><span>TO PAY</span></div>
            @endif
            <table class="pl-bi-table" style="border-top:none;">
                <tr>
                    <th style="width:36%; border-top:none;">Item Description</th>
                    <th style="width:9%; border-top:none;">Packages</th>
                    <th style="width:16%; border-top:none;">Act / Chg Wt (KG)</th>
                    <th style="width:26%; border-top:none;">Charges</th>
                    <th style="width:13%; border-top:none;">Amount</th>
                </tr>
                @if ($isReal)
                    @php $maxRows = max(count($goodsRows), count($summaryRows), 1); @endphp
                    @for ($ri = 0; $ri < $maxRows; $ri++)
                        @php $gr = $goodsRows[$ri] ?? null; $sr = $summaryRows[$ri] ?? null; @endphp
                        <tr>
                            <td>{{ $gr[1] ?? '' }}</td>
                            <td style="text-align:center;">{{ $gr[2] ?? '' }}</td>
                            <td style="text-align:center;">{{ $formatRowWeight($gr) }}</td>
                            <td>{{ $showAmount ? ($sr['label'] ?? '') : ($ri === 0 ? 'Total Freight' : '') }}</td>
                            <td style="text-align:right;">{{ $showAmount ? ($sr['value'] ?? '') : '' }}</td>
                        </tr>
                    @endfor
                @elseif ($showAmount)
                <tr>
                    <td rowspan="3" style="height:105px;">Industrial Machinery Parts</td>
                    <td rowspan="3" style="text-align:center;">20</td>
                    <td rowspan="3" style="text-align:center;">10000 KG</td>
                    <td>Total Freight</td>
                    <td style="text-align:right;">18,500.00</td>
                </tr>
                <tr>
                    <td>GST (18%)</td>
                    <td style="text-align:right;">3,330.00</td>
                </tr>
                <tr>
                    <td style="height:64px;">&nbsp;</td>
                    <td>&nbsp;</td>
                </tr>
                @else
                <tr>
                    <td style="height:105px;">Industrial Machinery Parts</td>
                    <td style="text-align:center;">20</td>
                    <td style="text-align:center;">10000 KG</td>
                    <td>Total Freight</td>
                    <td style="text-align:right;"></td>
                </tr>
                @endif
                <tr>
                    <td style="text-align:right; font-weight:700;">Total</td>
                    <td style="text-align:center; font-weight:700;">{{ $totalPkgs }}</td>
                    <td style="text-align:center; font-weight:700;">{{ $totalWt }}</td>
                    <td style="text-align:right; font-weight:700;">Net Amount</td>
                    <td style="text-align:right; font-weight:700;">{{ $showAmount ? ($isReal ? ($totalRow['value'] ?? '') : '18,500.00') : '' }}</td>
                </tr>
            </table>
        </div>

        @php
            $gstPayable = is_array($page['gst_payable_by'] ?? null) ? $page['gst_payable_by'] : null;
            $gstPayableOptions = is_array($gstPayable['options'] ?? null) && ! empty($gstPayable['applicable'])
                ? $gstPayable['options']
                : [];
        @endphp
        @if ($gstPayableOptions !== [])
        <table class="pl-bi-table" style="border-top:none;">
            <tr>
                <td colspan="3" style="border-top:none;">
                    <b>GST PAYABLE BY</b>
                    @foreach ($gstPayableOptions as $option)
                        <span style="display:inline-block; margin-left:10px; white-space:nowrap;">{{ $option['label'] }} {{ ! empty($option['ticked']) ? '☑' : '☐' }}</span>
                    @endforeach
                </td>
            </tr>
        </table>
        @endif

        <table class="pl-bi-table" style="border-top:none;">
            <tr>
                <td style="width:55%; border-top:none;"><b>Private Marka:</b></td>
                <td style="width:22.5%; border-top:none;"><b>Invoice No:</b> {{ $isReal ? ($meta['Client Inv No'] ?? '') : 'INV-001' }}</td>
                <td style="width:22.5%; border-top:none;"><b>Declared Value:</b> {{ $showAmount && ! $isReal ? '2,50,000' : '' }}</td>
            </tr>
            <tr>
                <td style="width:40%;"><b>Delivery At:</b> <b>{{ $isReal ? $toStation : '—' }}</b></td>
                <td colspan="2"><b>E-Way Bill:</b> {{ $isReal ? ($meta['E-Way Bill'] ?? '') : '331009876543' }}</td>
            </tr>
            <tr>
                <td colspan="2" class="pl-bi-terms" style="width:60%;">
                    1. Goods are transported at the owner's risk, unless otherwise agreed in writing.<br>
                    2. The transporter shall not be responsible for any loss, damage, shortage, leakage, breakage, or delay caused by circumstances beyond its control.<br>
                    3. The consignor is responsible for the correct description, quantity, weight, value, packing, and documentation of the goods.<br>
                    4. Any applicable GST, freight, loading/unloading, detention, cartage, or other charges shall be payable as mentioned in the bilty.<br>
                    5. Delivery will be made against proper identification/authorization and subject to applicable transport documents.<br>
                    6. Any claim regarding shortage or damage must be reported to the transporter at the time of delivery.<br>
                    7. Disputes, if any, shall be subject to the jurisdiction of the transporter's registered office.<br>
                    8. This bilty is subject to the terms and conditions of the transporter.
                </td>
                <td style="text-align:right; vertical-align:bottom; font-weight:700; padding-bottom:6px;">
                    <div style="margin-bottom:14px; font-weight:600;">{{ $company['name'] }}</div>
                    For : {{ $company['name'] }}
                </td>
            </tr>
        </table>
        <div style="font-size:9px; font-weight:700; margin-top:3px;">{{ $copy['label'] }}</div>
    </div>
    <div class="pl-bi-brand">Digitally Managed by TruckBill (www.truckbill.in)</div>
</div>
@endforeach
</div>
@endforeach
@endsection
