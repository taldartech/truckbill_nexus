@extends('print.template.layout')

@push('styles')
<style>
    @page { margin: 5mm; }
    .sheet { padding: 0 !important; }
    .pl-dr-outer { border: 1px solid #000; background: #fff; padding: 4px 4px 2px; }
    .pl-dr-outer + .pl-dr-outer { margin-top: 8px; }
    .pl-dr-panel { width: 100%; border: 1px solid #000; padding: 6px 8px 8px; background: #fff; color: #000; font-size: 9.5px; }
    .pl-dr-header { border-bottom: 2px solid #000; padding-bottom: 4px; margin-bottom: 4px; text-align: center; }
    .pl-dr-header .name { font-size: 14px; font-weight: 700; text-transform: uppercase; line-height: 1.15; }
    .pl-dr-header .meta { font-size: 8.5px; margin-top: 2px; line-height: 1.3; }
    .pl-dr-title { text-align: center; font-size: 14px; font-weight: 700; letter-spacing: 0.8px; margin: 3px 0 6px; text-transform: uppercase; }
    .pl-dr-meta-row { display: flex; justify-content: space-between; font-weight: 700; margin-bottom: 4px; }
    .pl-dr-grid { width: 100%; border-collapse: collapse; margin-bottom: 6px; font-size: 9px; }
    .pl-dr-grid td { border: none; padding: 1px 2px; vertical-align: top; }
    .pl-dr-table { width: 100%; border-collapse: collapse; margin-bottom: 6px; font-size: 9px; }
    .pl-dr-table th, .pl-dr-table td { border: 1px solid #000; padding: 2px 6px; vertical-align: top; }
    .pl-dr-table th { font-weight: 700; text-align: center; }
    .pl-dr-prep { text-align: right; font-size: 9px; margin-top: 8px; }
    .pl-dr-brand { margin-top: 2px; text-align: right; font-size: 7px; line-height: 1; font-weight: 700; color: #475569; }
</style>
@endpush

@section('content')
@php
    $d = $drData ?? null;
    $isReal = $d !== null;
    $drNo = $isReal ? $d['dr_number'] : 'DR-2026-0052';
    $drDate = $isReal ? $d['dr_date'] : '09/12/2026';
    $headerAddress = $isReal && ! empty($d['branch_address']) ? $d['branch_address'] : $company['address'];
    $headerMobile = $isReal && ! empty($d['branch_mobile']) ? $d['branch_mobile'] : $company['mobile'];
    $consignee = $isReal ? $d['consignee'] : 'Mehta Textiles';
    $consignor = $isReal ? $d['consignor'] : 'Patel Trading Company';
    $haste = $isReal ? $d['haste'] : 'Ram';
    $grNo = $isReal ? $d['gr_no'] : '76755';
    $from = $isReal ? $d['from'] : 'Ahmedabad';
    $goodsName = $isReal ? $d['goods_name'] : 'Furniture';
    $pvtMark = $isReal ? $d['pvt_mark'] : '—';
    $officeName = $isReal ? $d['office_name'] : 'Main Branch';
    $lrDate = $isReal ? $d['lr_date'] : '09/12/2026';
    $recDate = $isReal ? $d['rec_date'] : '09/12/2026';
    $nugs = $isReal ? $d['nugs'] : '50';
    $weight = $isReal ? $d['weight'] : '0.040 MT';
    $basis = $isReal ? $d['basis'] : 'TO PAY';
    $freight = $isReal ? $d['freight'] : '2,000.00';
    $handling = $isReal ? $d['handling'] : '0.00';
    $delivery = $isReal ? $d['delivery'] : '200.00';
    $stationery = $isReal ? $d['stationery'] : '0.00';
    $demurrage = $isReal ? $d['demurrage'] : '0.00';
    $other = $isReal ? $d['other'] : '0.00';
    $less = $isReal ? $d['less'] : '200.00';
    $gstRate = $isReal ? $d['gst_rate'] : '18.00';
    $gstAmount = $isReal ? $d['gst_amount'] : '396.00';
    $total = $isReal ? $d['total'] : '2,000.00';
    $preparedBy = $isReal ? ($d['prepared_by'] ?: 'ADMIN') : 'PRIYA SHARMA';
    if (! ($with_freight ?? true)) {
        $freight = $handling = $delivery = $stationery = $demurrage = $other = $less = $gstAmount = $total = '—';
    }
@endphp
<div class="sheet">
    @for ($copyIdx = 0; $copyIdx < 2; $copyIdx++)
    <div class="pl-dr-outer">
        <div class="pl-dr-panel">
            <div class="pl-dr-header">
                <div style="display:flex; align-items:center; justify-content:center; gap:8px;">
                    @include('print.template.partials.company-logo', ['maxHeight' => '32px', 'maxWidth' => '80px'])
                    <div class="name">{{ $company['name'] }}</div>
                </div>
                <div class="meta">{{ $headerAddress }}<br>PAN : {{ $company['pan'] ?: '—' }} &nbsp; Mob. : {{ $headerMobile }}</div>
            </div>

            <div class="pl-dr-title">{{ $copyIdx === 0 ? 'DELIVERY RECEIPT' : 'GATE PASS' }}</div>

            <div class="pl-dr-meta-row">
                <span>{{ $copyIdx === 0 ? 'Delivery No.' : 'Gate Pass No.' }} : {{ $drNo }}</span>
                <span>Date : {{ $drDate }}</span>
            </div>

            <table class="pl-dr-grid">
                <tr>
                    <td style="width:58%;">
                        <div><strong>Consignee :</strong> {{ $consignee }}</div>
                        <div><strong>Consignor :</strong> {{ $consignor }}</div>
                        <div><strong>Haste Name :</strong> {{ $haste }}</div>
                        <div><strong>G.R. No :</strong> {{ $grNo }}</div>
                        <div><strong>From :</strong> {{ $from }}</div>
                        <div><strong>Goods Name :</strong> {{ $goodsName }}</div>
                        <div><strong>Pvt. Mark :</strong> {{ $pvtMark }}</div>
                    </td>
                    <td style="width:42%;">
                        <div><strong>Office Name :</strong> {{ $officeName }}</div>
                        <div><strong>Date :</strong> {{ $lrDate }}</div>
                        <div><strong>Rec. Date :</strong> {{ $recDate }}</div>
                        <div><strong>Nugs :</strong> {{ $nugs }}</div>
                        <div><strong>Weight :</strong> {{ $weight }}</div>
                    </td>
                </tr>
            </table>

            <table class="pl-dr-table">
                <thead>
                    <tr>
                        <th style="width:62%;">PARTICULARS</th>
                        <th style="width:38%;">AMOUNT</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td>Basis of Booking</td><td style="text-align:right;">{{ $basis }}</td></tr>
                    <tr><td>Freight</td><td style="text-align:right;">{{ $freight }}</td></tr>
                    <tr><td>Handling Charge</td><td style="text-align:right;">{{ $handling }}</td></tr>
                    <tr><td>Delivery Charge</td><td style="text-align:right;">{{ $delivery }}</td></tr>
                    <tr><td>Stationery Charge</td><td style="text-align:right;">{{ $stationery }}</td></tr>
                    <tr><td>Demurrage</td><td style="text-align:right;">{{ $demurrage }}</td></tr>
                    <tr><td>Other Charge</td><td style="text-align:right;">{{ $other }}</td></tr>
                    <tr><td>Less</td><td style="text-align:right;">{{ $less }}</td></tr>
                    <tr><td>GST ({{ $gstRate }}%)</td><td style="text-align:right;">{{ $gstAmount }}</td></tr>
                    <tr style="font-weight:700;"><td>TOTAL</td><td style="text-align:right;">{{ $total }}</td></tr>
                </tbody>
            </table>

            <div class="pl-dr-prep">
                <div style="font-weight:700;">{{ $preparedBy }}</div>
                <div>Prepared By</div>
            </div>
        </div>
        <div class="pl-dr-brand">Digitally Managed by TruckBill (www.truckbill.in)</div>
    </div>
    @endfor
</div>
@endsection
