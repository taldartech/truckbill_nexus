@extends('print.template.layout')

@push('styles')
<style>
    .of-container { border: 1px solid #000; font-size: 10px; background: #fff; color: #000; }
    .of-header { width: 100%; border-collapse: collapse; }
    .of-header td { padding: 10px 12px; vertical-align: top; background: #fff; color: #000; border: none; }
    .of-table { width: 100%; border-collapse: collapse; margin-top: 8px; }
    .of-party-head td { background: #fff; color: #000; font-weight: 700; font-size: 10px; letter-spacing: 0.4px; padding: 6px 10px; border: 1px solid #000; width: 50%; }
    .of-party-body td { border: 1px solid #000; padding: 10px; font-size: 10.5px; font-weight: 600; vertical-align: top; width: 50%; min-height: 36px; }
    .of-section-head td { background: #fff; color: #000; font-weight: 700; font-size: 10px; letter-spacing: 0.4px; padding: 6px 10px; border: 1px solid #000; }
    .of-grid-label { width: 22%; font-weight: 700; background: #fff; border: 1px solid #000; padding: 5px 8px; }
    .of-grid-val { width: 28%; border: 1px solid #000; padding: 5px 8px; }
    .of-sign-wrap { width: 100%; border-collapse: collapse; margin-top: 56px; }
    .of-sign-wrap td { width: 33.33%; vertical-align: top; padding: 0 18px 12px; border: none; }
    .of-sign-line { border-top: 1px solid #000; padding-top: 5px; text-align: center; font-weight: 700; font-size: 10px; }
    .of-sign-meta { font-size: 9px; line-height: 1.7; margin-top: 4px; color: #000; }
</style>
@endpush

@section('content')
@foreach ($copies as $copy)
<div class="sheet">
    <div class="of-container">
        <table class="of-header">
            <tr>
                <td>
                    <div style="display:flex; align-items:center; gap:10px; margin-bottom:3px;">
                        @include('print.template.partials.company-logo', ['maxHeight' => '38px', 'maxWidth' => '90px'])
                        <div style="font-size:15px; font-weight:700;">{{ $company['name'] }}</div>
                    </div>
                    <div style="font-size:8.5px; line-height:1.35;">{{ $company['address'] }}, Ph. {{ $company['mobile'] }}</div>
                    <div style="font-size:8.5px; line-height:1.35;">GST: {{ $company['gstin'] }} | PAN: {{ $company['pan'] }}</div>
                </td>
                <td style="text-align:right; width:38%; white-space:nowrap;">
                    <div style="font-size:15px; font-weight:800; letter-spacing:0.3px; margin-bottom:5px;">LORRY RECEIPT (LR)</div>
                    <div style="font-size:10px; line-height:1.45;">LR No: LR-2026-0042</div>
                    <div style="font-size:10px; line-height:1.45;">Date: 09-12-2026</div>
                    <div style="font-size:8.5px; font-weight:700; margin-top:2px;">{{ strtoupper($copy['label']) }}</div>
                </td>
            </tr>
        </table>

        <div style="padding: 0 8px 8px;">
            <table class="of-table">
                <tr class="of-party-head">
                    <td>CONSIGNOR (FROM)</td>
                    <td>CONSIGNEE (TO)</td>
                </tr>
                <tr class="of-party-body">
                    <td>
                        Apex Manufacturing Pvt Ltd<br>
                        <span style="font-weight:600;">MIDC Chakan, Pune, Maharashtra</span>
                    </td>
                    <td>
                        Horizon Logistics Hub<br>
                        <span style="font-weight:600;">Bhiwandi, Thane, Maharashtra</span>
                    </td>
                </tr>
            </table>

            <table class="of-table">
                <tr class="of-section-head"><td colspan="4">SHIPMENT DETAILS</td></tr>
                <tr>
                    <td class="of-grid-label">Vehicle No.</td><td class="of-grid-val">MH12AB4567</td>
                    <td class="of-grid-label">Load Type</td><td class="of-grid-val">Full Truck Load</td>
                </tr>
                <tr>
                    <td class="of-grid-label">Origin</td><td class="of-grid-val">Mumbai</td>
                    <td class="of-grid-label">Destination</td><td class="of-grid-val">Pune</td>
                </tr>
                <tr>
                    <td class="of-grid-label">Distance (Approx.)</td><td class="of-grid-val">150km approx</td>
                    <td class="of-grid-label">Pickup Date</td><td class="of-grid-val">December 09, 2026</td>
                </tr>
                <tr>
                    <td class="of-grid-label">Goods Description</td><td class="of-grid-val">Industrial Machinery Parts</td>
                    <td class="of-grid-label">Temperature Requirement</td><td class="of-grid-val">As Required</td>
                </tr>
                <tr>
                    <td class="of-grid-label">Total Weight</td><td class="of-grid-val">10.000 MT</td>
                    <td class="of-grid-label">No. of Packages</td><td class="of-grid-val">20</td>
                </tr>
                <tr>
                    <td class="of-grid-label">Declared Value</td><td class="of-grid-val">2,50,000.00</td>
                    <td class="of-grid-label">Freight Charges</td>
                    <td class="of-grid-val"><b>{{ $copy['show_money'] ? '18,500.00' : '( TO BE BILLED )' }}</b></td>
                </tr>
            </table>

            <table class="of-table">
                <tr class="of-section-head"><td colspan="4">E-WAY BILL &amp; COMPLIANCE</td></tr>
                <tr>
                    <td class="of-grid-label">E-Way Bill No.</td><td class="of-grid-val">331009876543</td>
                    <td class="of-grid-label">E-Way Bill Date</td><td class="of-grid-val">09-12-2026</td>
                </tr>
                <tr>
                    <td class="of-grid-label">GST Number</td><td class="of-grid-val">27AAACA1234B1Z2</td>
                    <td class="of-grid-label">EWB Validity</td><td class="of-grid-val">15-12-2026</td>
                </tr>
            </table>

            <table class="of-sign-wrap">
                <tr>
                    <td>
                        <div class="of-sign-line">Consignor Signature</div>
                        <div class="of-sign-meta">Company<br>Date</div>
                    </td>
                    <td>
                        <div class="of-sign-line">{{ $company['name'] }}</div>
                        <div class="of-sign-meta">Date</div>
                    </td>
                    <td>
                        <div class="of-sign-line">Consignee Signature</div>
                        <div class="of-sign-meta">Company<br>Date</div>
                    </td>
                </tr>
            </table>
        </div>
    </div>
    <div style="font-size:7px; text-align:right; margin-top:4px; font-weight:700; color:#475569;">Digitally Managed by TruckBill (www.truckbill.in)</div>
</div>
@endforeach
@endsection
