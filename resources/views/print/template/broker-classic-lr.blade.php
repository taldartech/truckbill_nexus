@extends('print.template.layout')

@push('styles')
<style>
    .bc-lr { border: 1.5px solid #000; font-size: 9.5px; }
    .bc-lr-ribbon { border-bottom: 1.5px solid #000; padding: 4px 8px; font-weight: 700; text-align: center; letter-spacing: 0.5px; }
    .bc-lr table { width: 100%; border-collapse: collapse; }
    .bc-lr td, .bc-lr th { border: 1px solid #000; padding: 4px 6px; vertical-align: top; }
    .bc-lr th { background: #f3f4f6; font-weight: 700; text-align: left; }
</style>
@endpush

@section('content')
@foreach ($copies as $copy)
<div class="sheet">
    <div class="bc-lr">
        <div class="bc-lr-ribbon">
            LORRY RECEIPT / GOOD RECEIPT / BILTY — {{ strtoupper($copy['label']) }}
        </div>
        <table>
            <tr>
                <td style="width:62%;">
                    <div style="display:flex; align-items:center; gap:10px;">
                        @include('print.template.partials.company-logo', ['maxHeight' => '38px', 'maxWidth' => '90px'])
                        <div style="font-size:14px; font-weight:800; text-transform:uppercase;">{{ $company['name'] }}</div>
                    </div>
                    <div>{{ $company['address'] }}</div>
                    <div>GSTIN: {{ $company['gstin'] }} | Ph: {{ $company['mobile'] }}</div>
                </td>
                <td style="width:38%;">
                    <div><b>LR No.:</b> LR-2026-0042</div>
                    <div><b>Date:</b> 09-12-2026</div>
                    <div><b>Vehicle No.:</b> MH-12-AB-4567</div>
                    <div><b>From → To:</b> Mumbai → Pune</div>
                </td>
            </tr>
            <tr>
                <td>
                    <b>Consignor:</b> Apex Manufacturing Pvt Ltd<br>
                    MIDC Chakan, Pune · GSTIN: 27AAACA1234B1Z2
                </td>
                <td>
                    <b>Consignee:</b> Horizon Logistics Hub<br>
                    Bhiwandi, Thane · GSTIN: 27AABCH5678C1Z9
                </td>
            </tr>
        </table>
        <table>
            <thead>
                <tr>
                    <th style="width:8%;">Pkgs</th>
                    <th style="width:38%;">Description / Goods</th>
                    <th style="width:14%; text-align:right;">Actual Wt</th>
                    <th style="width:14%; text-align:right;">Charged Wt</th>
                    <th style="width:12%; text-align:right;">Rate</th>
                    <th style="width:14%; text-align:right;">Freight</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>20</td>
                    <td>Industrial Machinery Parts (Boxes)</td>
                    <td style="text-align:right;">10.00 MT</td>
                    <td style="text-align:right;">10.00 MT</td>
                    <td style="text-align:right;">{{ $copy['show_money'] ? '₹ 1,850.00' : '—' }}</td>
                    <td style="text-align:right;">{{ $copy['show_money'] ? '₹ 18,500.00' : '—' }}</td>
                </tr>
            </tbody>
        </table>
        <table>
            <tr>
                <td style="width:65%;">
                    <b>E-Way Bill:</b> 331009876543 (Exp: 15-12-2026)<br>
                    <b>Payment Term:</b> Paid
                </td>
                <td style="width:35%; text-align:right;">
                    <b>Total Freight:</b> {{ $copy['show_money'] ? '₹ 18,500.00' : 'Hidden' }}
                </td>
            </tr>
        </table>
        <div style="display:flex; justify-content:space-between; padding:26px 8px 8px; font-weight:700;">
            <span>Consignor Signature</span>
            <span>Driver Signature</span>
            <span>For {{ $company['name'] }}</span>
        </div>
        @include('print.template.partials.truckbill-brand')
    </div>
</div>
@endforeach
@endsection
