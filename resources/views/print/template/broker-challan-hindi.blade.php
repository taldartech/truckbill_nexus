@extends('print.template.layout')

@push('styles')
<style>
    .vc-container { width: 100%; border: 1.5px solid #000; padding: 8px; font-size: 11px; }
    .vc-top { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
    .vc-top td { border: none; vertical-align: top; padding: 2px; }
    .vc-details { line-height: 1.9; font-size: 11px; margin: 6px 0; border-top: 1px solid #000; border-bottom: 1px solid #000; padding: 5px 2px; }
    .vc-ul { border-bottom: 1px dotted #000; display: inline-block; padding: 0 6px; min-width: 90px; font-weight: 600; }
    .vc-table { width: 100%; border-collapse: collapse; margin-top: 6px; }
    .vc-table th, .vc-table td { border: 1px solid #000; padding: 4px 5px; font-size: 10.5px; text-align: left; }
    .vc-table th { background: #f3f4f6; font-weight: 700; }
    .vc-summary { width: 100%; border-collapse: collapse; margin-top: 8px; }
    .vc-summary > tbody > tr > td { vertical-align: top; padding: 4px; border: none; }
    .vc-summary-right { width: 34%; border: 1px solid #000 !important; padding: 0 !important; }
    .vc-summary-right table { width: 100%; border-collapse: collapse; }
    .vc-summary-right td { border: 1px solid #000; padding: 4px 6px; font-size: 10.5px; }
    .vc-footer { display: flex; justify-content: space-between; margin-top: 26px; border-top: 1px solid #000; padding-top: 8px; font-size: 11px; font-weight: 600; }
</style>
@endpush

@section('content')
<div class="sheet">
    <div class="vc-container">
        <table class="vc-top">
            <tr>
                <td style="width:26%; text-align:left;">
                    <span style="font-size:17px; font-weight:700;">(भाड़ा-चालान)</span>
                </td>
                <td style="width:48%; text-align:center;">
                    <div style="display:flex; align-items:center; gap:10px;">
                        @include('print.template.partials.company-logo', ['maxHeight' => '42px', 'maxWidth' => '95px'])
                        <div style="font-size:22px; font-weight:800; text-transform:uppercase;">{{ $company['name'] }}</div>
                    </div>
                    <div style="font-size:10px; margin-top:2px;">{{ $company['address'] }}</div>
                    <div style="font-size:10px;">GSTIN: {{ $company['gstin'] }}</div>
                </td>
                <td style="width:26%; text-align:right; font-size:10.5px;">
                    <b>Tel.:</b> {{ $company['mobile'] }}<br><br>
                    चालान नं. <span class="vc-ul" style="min-width:65px;">CH-2026-0018</span><br>
                    दिनांक <span class="vc-ul" style="min-width:65px;">09-12-2026</span>
                </td>
            </tr>
        </table>

        <div class="vc-details">
            ट्रक नं. <span class="vc-ul">MH-12-AB-4567</span>
            ड्राईवर श्री <span class="vc-ul">Ramesh Kumar</span>
            फोन नं. <span class="vc-ul">+91 98200 11111</span>
            संदर्भ द्वारा <span class="vc-ul">Direct</span><br>
            ट्रक मालिक का नाम <span class="vc-ul" style="min-width:160px;">Sharma Roadlines</span>
            पता <span class="vc-ul" style="min-width:140px;">Transport Nagar, Pune</span><br>
            कहाँ से <span class="vc-ul">Mumbai</span>
            कहाँ को <span class="vc-ul">Pune</span>
            दिनांक <span class="vc-ul">09-12-2026</span>
        </div>

        <table class="vc-table">
            <thead>
                <tr>
                    <th style="width:17%;">भेजने वाले का नाम</th>
                    <th style="width:17%;">पाने वाले का नाम</th>
                    <th style="width:13%;">बिल्टी नं.</th>
                    <th style="width:15%;">विवरण</th>
                    <th style="width:8%; text-align:right;">कट्टे</th>
                    <th style="width:9%; text-align:right;">वजन</th>
                    <th style="width:9%; text-align:right;">रेट</th>
                    <th style="width:12%; text-align:right;">कुल रकम</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Apex Manufacturing Pvt Ltd</td>
                    <td>Horizon Logistics Hub</td>
                    <td>LR-2026-0042</td>
                    <td>Industrial Machinery Parts</td>
                    <td style="text-align:right;">20</td>
                    <td style="text-align:right;">10.00 MT</td>
                    <td style="text-align:right;">₹ 1,850.00</td>
                    <td style="text-align:right;">₹ 18,500.00</td>
                </tr>
            </tbody>
        </table>

        <table class="vc-summary">
            <tbody>
                <tr>
                    <td style="width:66%; font-size:11px;">
                        <p style="margin:0 0 8px;"><b>R.C. PAN / TDS FORM:</b> जमा □ &nbsp;&nbsp;&nbsp; बाकी □</p>
                        <p style="margin:0; font-size:10px; color:#334155;">नोट: माल सुरक्षित एवं समय पर पहुँचाने की जिम्मेदारी ड्राईवर/मालिक की रहेगी।</p>
                    </td>
                    <td class="vc-summary-right">
                        <table>
                            <tr><td>Detention / Misc</td><td style="text-align:right;">₹ 0.00</td></tr>
                            <tr><td>कुल भाड़ा (Total Freight)</td><td style="text-align:right;">₹ 18,500.00</td></tr>
                            <tr><td>TDS</td><td style="text-align:right;">₹ 0.00</td></tr>
                            <tr><td>अग्रिम (Advance)</td><td style="text-align:right;">₹ 5,000.00</td></tr>
                            <tr><td><b>शेष देय (Balance)</b></td><td style="text-align:right;"><b>₹ 13,500.00</b></td></tr>
                        </table>
                    </td>
                </tr>
            </tbody>
        </table>

        <div class="vc-footer">
            <div>हस्ताक्षर ड्राईवर / मालिक</div>
            <div>वास्ते {{ $company['name'] }}</div>
        </div>
        @include('print.template.partials.truckbill-brand')
    </div>
</div>
@endsection
