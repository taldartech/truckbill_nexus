@extends('print.template.layout')

@push('styles')
<style>
    .fb-wrap { border: 1.5px solid #000; padding: 8px; font-size: 9.5px; }
    .fb-title { text-align: center; font-size: 15px; font-weight: 800; letter-spacing: 2px; margin: 0 0 2px; }
    .fb-sub { text-align: center; font-size: 10px; margin: 0 0 8px; }
    table.fb-grid { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
    table.fb-grid td, table.fb-grid th { border: 1px solid #000; padding: 3px 5px; vertical-align: top; }
    table.fb-grid th { background: #f3f4f6; font-size: 8.5px; text-align: left; }
    table.fb-main { width: 100%; border-collapse: collapse; font-size: 9.5px; }
    table.fb-main th, table.fb-main td { border: 1px solid #000; padding: 4px; text-align: center; }
    table.fb-main th { background: #f3f4f6; font-weight: 700; }
</style>
@endpush

@section('content')
<div class="sheet">
    <div class="fb-wrap">
        <p class="fb-title">CHALLAN</p>
        <p class="fb-sub"><b>{{ $company['name'] }}</b> · {{ $company['address'] }} · GSTIN: {{ $company['gstin'] }}</p>

        <table class="fb-grid">
            <tr>
                <th style="width:15%;">Challan No.</th><td style="width:35%;">CH-2026-0018</td>
                <th style="width:15%;">Date</th><td style="width:35%;">09-12-2026</td>
            </tr>
            <tr>
                <th>Vehicle No.</th><td>MH-12-AB-4567</td>
                <th>Transporter</th><td>Sharma Roadlines</td>
            </tr>
            <tr>
                <th>Driver Name</th><td>Ramesh Kumar (+91 98200 11111)</td>
                <th>Route</th><td>Mumbai → Pune</td>
            </tr>
        </table>

        <table class="fb-main">
            <thead>
                <tr>
                    <th>Consignor</th>
                    <th>Consignee</th>
                    <th>LR No.</th>
                    <th>Goods</th>
                    <th>Pkgs</th>
                    <th>Weight</th>
                    <th>Rate</th>
                    <th>Freight</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td style="text-align:left;">Apex Manufacturing Pvt Ltd</td>
                    <td style="text-align:left;">Horizon Logistics Hub</td>
                    <td>LR-2026-0042</td>
                    <td>Industrial Machinery Parts</td>
                    <td>20</td>
                    <td>10.00 MT</td>
                    <td>₹ 1,850.00</td>
                    <td>₹ 18,500.00</td>
                </tr>
            </tbody>
        </table>

        <table class="fb-grid" style="margin-top:8px;">
            <tr>
                <td style="width:65%;" rowspan="4">
                    <b>Terms &amp; Remarks:</b><br>
                    1. Balance payable on safe delivery &amp; clean POD submission.<br>
                    2. TDS &amp; PAN declaration attached.
                </td>
                <th style="width:18%;">Total Hire</th><td style="width:17%; text-align:right;">₹ 18,500.00</td>
            </tr>
            <tr><th>TDS</th><td style="text-align:right;">₹ 0.00</td></tr>
            <tr><th>Advance Paid</th><td style="text-align:right;">₹ 5,000.00</td></tr>
            <tr><th>Net Payable</th><td style="text-align:right;"><b>₹ 13,500.00</b></td></tr>
        </table>

        <div style="display:flex; justify-content:space-between; margin-top:28px; font-weight:700; font-size:10px;">
            <span>Driver / Transporter Signature</span>
            <span>For {{ $company['name'] }}</span>
        </div>
        @include('print.template.partials.truckbill-brand')
    </div>
</div>
@endsection
