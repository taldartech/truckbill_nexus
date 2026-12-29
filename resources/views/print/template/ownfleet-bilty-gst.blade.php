@extends('print.template.layout')

@push('styles')
<style>
    /* Match Inertia ownfleet_bilty_gst: cloned OwnFleet Trip Bilty frame */
    .sheet { padding: 6mm !important; }
    .of-outer {
        border: 1px solid #000;
        background: #fff;
        padding: 4px 4px 2px 4px;
    }
    .of-container {
        border: 1px solid #000;
        font-size: 10px;
        background: #fff;
        color: #000;
        padding: 8px;
    }
    .of-header { width: 100%; border-collapse: collapse; }
    .of-header td { padding: 10px 12px; vertical-align: top; background: #fff; color: #000; border: none; }
    .of-table { width: 100%; border-collapse: collapse; margin-top: 8px; }
    .of-party-head td { background: #fff; color: #000; font-weight: 700; font-size: 10px; letter-spacing: 0.4px; padding: 6px 10px; border: 1px solid #000; width: 50%; }
    .of-party-body td { border: 1px solid #000; padding: 10px; font-size: 10.5px; font-weight: 600; vertical-align: top; width: 50%; min-height: 36px; }
    .of-party-addr { font-weight: 600; font-size: 9.5px; line-height: 1.35; margin-top: 2px; }
    .of-party-gst { font-weight: 400; font-size: 9px; margin-top: 2px; }
    .of-section-head td { background: #fff; color: #000; font-weight: 700; font-size: 10px; letter-spacing: 0.4px; padding: 6px 10px; border: 1px solid #000; }
    .of-grid-label { width: 22%; font-weight: 700; background: #fff; border: 1px solid #000; padding: 5px 8px; }
    .of-grid-val { width: 28%; border: 1px solid #000; padding: 5px 8px; }
    .of-sign-wrap { width: 100%; border-collapse: collapse; margin-top: 16px; }
    .of-sign-wrap td { width: 50%; vertical-align: bottom; padding: 0 18px 8px; border: none; }
    .of-sign-slot { height: 72px; display: flex; align-items: flex-end; justify-content: center; margin: 0; padding: 0; }
    .of-sign-line { border-top: 1px solid #000; padding-top: 5px; text-align: center; font-weight: 700; font-size: 10px; }
    .of-sign-meta { font-size: 9px; line-height: 1.7; margin-top: 4px; color: #000; }
    .of-sign-img { display: block; width: auto; height: auto; max-width: 100%; max-height: 72px; margin: 0; padding: 0; object-fit: contain; }
</style>
@endpush

@section('content')
@php
    $d = $ownfleetData ?? null;
    $isReal = is_array($d);
@endphp
@foreach ($copies as $copyIndex => $copy)
@php
    $pages = is_array($document['pages'] ?? null) ? $document['pages'] : [];
    $page = is_array($pages[$copyIndex] ?? null) ? $pages[$copyIndex] : null;
    $showAmount = (bool) ($copy['show_money'] ?? true);
    $paymentStamp = is_array($page) ? (string) ($page['payment_stamp'] ?? '') : '';

    $lrNo = $isReal ? (string) ($d['lr_number'] ?? '—') : 'LR-2026-0042';
    $lrDate = \App\Support\Formatting\DisplayDateFormatter::dayMonYear($isReal ? (string) ($d['lr_date'] ?? '') : '2026-12-09');
    $clientInvoiceNumber = $isReal ? (string) ($d['client_invoice_number'] ?? '') : 'INV-OF-001';
    $consignorName = $isReal ? (string) ($d['consignor_name'] ?? '—') : 'Apex Manufacturing Pvt Ltd';
    $consignorAddress = $isReal ? (string) ($d['consignor_address'] ?? '') : 'MIDC Chakan, Pune, Maharashtra';
    $consignorGstin = $isReal ? (string) ($d['consignor_gstin'] ?? '') : '27AAACA1234B1Z2';
    $consigneeName = $isReal ? (string) ($d['consignee_name'] ?? '—') : 'Horizon Logistics Hub';
    $consigneeAddress = $isReal ? (string) ($d['consignee_address'] ?? '') : 'Bhiwandi, Thane, Maharashtra';
    $consigneeGstin = $isReal ? (string) ($d['consignee_gstin'] ?? '') : '27AABCH5678C1Z9';
    $billingCustomerName = $isReal ? (string) ($d['billing_customer_name'] ?? '—') : 'Apex Manufacturing Pvt Ltd';
    $lcNumber = $isReal ? (string) ($d['lc_number'] ?? '') : 'LC-2026-0042';
    $lcDate = \App\Support\Formatting\DisplayDateFormatter::dayMonYear($isReal ? (string) ($d['lc_date'] ?? '') : '2026-12-09');
    $vehicleNo = $isReal ? (string) ($d['vehicle_no'] ?? '—') : 'MH12AB4567';
    $loadType = $isReal ? (string) ($d['load_type'] ?? 'Full Truck Load') : 'Full Truck Load';
    $origin = $isReal ? (string) ($d['origin'] ?? '—') : 'Mumbai';
    $destination = $isReal ? (string) ($d['destination'] ?? '—') : 'Pune';
    $goodsDescription = $isReal ? (string) ($d['goods_description'] ?? '') : 'Industrial Machinery Parts';
    $pickupSource = $isReal
        ? (((string) ($d['pickup_date'] ?? '')) !== '' ? (string) $d['pickup_date'] : (string) ($d['lr_date'] ?? ''))
        : '2026-12-09';
    $pickupDate = \App\Support\Formatting\DisplayDateFormatter::dayMonYear($pickupSource);
    $totalWeight = $isReal ? (string) ($d['total_weight'] ?? '') : '10 MT';
    $packages = $isReal ? (string) ($d['packages'] ?? '') : '20';
    $declaredValue = $isReal ? (string) ($d['declared_value'] ?? '') : '₹2,50,000.00';
    $freightDisplay = $showAmount
        ? ($isReal ? (string) ($d['freight_total'] ?? '') : '₹18,500.00')
        : ($paymentStamp !== '' ? $paymentStamp : '( TO BE BILLED )');
    $ewbNumber = $isReal ? (string) ($d['ewb_number'] ?? '') : '331009876543';
    $ewbDate = \App\Support\Formatting\DisplayDateFormatter::dayMonYear($isReal ? (string) ($d['ewb_date'] ?? '') : '2026-12-09');
    $ewbValidUntil = \App\Support\Formatting\DisplayDateFormatter::dayMonYear($isReal ? (string) ($d['ewb_valid_until'] ?? '') : '2026-12-15');
    $gstPayableBy = $isReal
        ? (is_array($d['gst_payable_by'] ?? null) ? $d['gst_payable_by'] : null)
        : [
            'options' => [
                ['key' => 'consignee', 'label' => 'Consignee', 'ticked' => false],
                ['key' => 'consignor', 'label' => 'Consignor', 'ticked' => false],
                ['key' => 'transport_agency', 'label' => 'Transport Agency', 'ticked' => true],
            ],
        ];
    $gstPayableOptions = is_array($gstPayableBy['options'] ?? null) ? $gstPayableBy['options'] : [];
    $companyGst = (string) ($company['gstin'] ?? '—');
    $companyPan = (string) ($company['pan'] ?? '—');
    $companyMobile = (string) ($company['mobile'] ?? '');
    $companyAddress = (string) ($company['address'] ?? '');
    $sigUri = (string) ($company['signature_data_uri'] ?? '');
    $copyKey = (string) ($copy['key'] ?? '');
    $partySignatureLabel = match ($copyKey) {
        'consignor' => "Consignor's Signature",
        'consignee' => "Consignee's Signature",
        default => "Transporter's Signature",
    };
    $showCompanySignatureBesideParty = in_array($copyKey, ['consignor', 'consignee'], true);
@endphp
<div class="sheet">
    <div class="of-outer">
    <div class="of-container">
        <table class="of-header">
            <tr>
                <td>
                    <div style="display:flex; align-items:center; gap:10px; margin-bottom:3px;">
                        @include('print.template.partials.company-logo', ['maxHeight' => '38px', 'maxWidth' => '90px'])
                        <div style="font-size:15px; font-weight:700;">{{ $company['name'] }}</div>
                    </div>
                    <div style="font-size:8.5px; line-height:1.35;">{{ $companyAddress }}{{ $companyMobile !== '' ? ', Ph. '.$companyMobile : '' }}</div>
                    <div style="font-size:8.5px; line-height:1.35;">GST: {{ $companyGst !== '' ? $companyGst : '—' }} | PAN: {{ $companyPan !== '' ? $companyPan : '—' }}</div>
                </td>
                <td style="text-align:right; width:38%; white-space:nowrap;">
                    <div style="font-size:15px; font-weight:800; letter-spacing:0.3px; margin-bottom:5px;">LORRY RECEIPT (LR)</div>
                    <div style="font-size:10px; line-height:1.45;">LR No: {{ $lrNo }}</div>
                    <div style="font-size:10px; line-height:1.45;">Date: {{ $lrDate }}</div>
                    <div style="font-size:8.5px; font-weight:700; margin-top:2px;">{{ strtoupper((string) ($copy['label'] ?? 'Copy')) }}</div>
                </td>
            </tr>
        </table>

        <div>
            <table class="of-table">
                <tr class="of-party-head">
                    <td>CONSIGNOR (FROM)</td>
                    <td>CONSIGNEE (TO)</td>
                </tr>
                <tr class="of-party-body">
                    <td>
                        {{ $consignorName }}
                        @if ($consignorAddress !== '')
                            <div class="of-party-addr">{{ $consignorAddress }}</div>
                        @endif
                        @if ($consignorGstin !== '')
                            <div class="of-party-gst">GSTIN: {{ $consignorGstin }}</div>
                        @endif
                    </td>
                    <td>
                        {{ $consigneeName }}
                        @if ($consigneeAddress !== '')
                            <div class="of-party-addr">{{ $consigneeAddress }}</div>
                        @endif
                        @if ($consigneeGstin !== '')
                            <div class="of-party-gst">GSTIN: {{ $consigneeGstin }}</div>
                        @endif
                    </td>
                </tr>
            </table>

            <table class="of-table">
                <tr>
                    <td class="of-grid-label">Billing Customer</td>
                    <td class="of-grid-val" colspan="3">{{ $billingCustomerName !== '' ? $billingCustomerName : '—' }}</td>
                </tr>
            </table>

            <table class="of-table">
                <tr class="of-section-head"><td colspan="4">E-WAY BILL &amp; COMPLIANCE</td></tr>
                <tr>
                    <td class="of-grid-label">E-Way Bill No.</td><td class="of-grid-val">{{ $ewbNumber }}</td>
                    <td class="of-grid-label">E-Way Bill Date</td><td class="of-grid-val">{{ $ewbDate }}</td>
                </tr>
                <tr>
                    <td class="of-grid-label">EWB Validity</td><td class="of-grid-val">{{ $ewbValidUntil }}</td>
                    <td class="of-grid-label">Invoice Number</td><td class="of-grid-val">{{ $clientInvoiceNumber }}</td>
                </tr>
                @if ($lcNumber !== '' || $lcDate !== '')
                <tr>
                    @if ($lcNumber !== '')
                        <td class="of-grid-label">LC Number</td><td class="of-grid-val" @if ($lcDate === '') colspan="3" @endif>{{ $lcNumber }}</td>
                    @endif
                    @if ($lcDate !== '')
                        <td class="of-grid-label">LC Date</td><td class="of-grid-val" @if ($lcNumber === '') colspan="3" @endif>{{ $lcDate }}</td>
                    @endif
                </tr>
                @endif
            </table>

            <table class="of-table">
                <tr class="of-section-head"><td colspan="4">SHIPMENT DETAILS</td></tr>
                <tr>
                    <td class="of-grid-label">Vehicle No.</td><td class="of-grid-val">{{ $vehicleNo }}</td>
                    <td class="of-grid-label">Load Type</td><td class="of-grid-val">{{ $loadType }}</td>
                </tr>
                <tr>
                    <td class="of-grid-label">Origin</td><td class="of-grid-val">{{ $origin }}</td>
                    <td class="of-grid-label">Destination</td><td class="of-grid-val">{{ $destination }}</td>
                </tr>
                <tr>
                    <td class="of-grid-label">Goods Description</td><td class="of-grid-val">{{ $goodsDescription }}</td>
                    <td class="of-grid-label">Pickup Date</td><td class="of-grid-val">{{ $pickupDate }}</td>
                </tr>
                <tr>
                    <td class="of-grid-label">Total Weight</td><td class="of-grid-val">{{ $totalWeight }}</td>
                    <td class="of-grid-label">No. of Packages</td><td class="of-grid-val">{{ $packages }}</td>
                </tr>
                <tr>
                    <td class="of-grid-label">{{ $declaredValue !== '' ? 'Declared Value' : '' }}</td><td class="of-grid-val">{{ $declaredValue }}</td>
                    <td class="of-grid-label">Freight Charges</td>
                    <td class="of-grid-val"><b>{{ $freightDisplay }}</b></td>
                </tr>
            </table>

            @if ($gstPayableOptions !== [])
            <table class="of-table">
                <tr>
                    <td class="of-grid-label">GST PAYABLE BY</td>
                    <td class="of-grid-val" colspan="3" style="letter-spacing:0.2px;">
                        @foreach ($gstPayableOptions as $option)
                            <span style="display:inline-block; margin-right:14px; white-space:nowrap;">{{ $option['label'] }} {{ ! empty($option['ticked']) ? '☑' : '☐' }}</span>
                        @endforeach
                    </td>
                </tr>
            </table>
            @endif

            <table class="of-sign-wrap">
                <tr>
                    @if ($showCompanySignatureBesideParty)
                    <td style="width:50%;">
                        <div class="of-sign-slot"></div>
                        <div class="of-sign-line">{{ $partySignatureLabel }}</div>
                        <div class="of-sign-meta">Company<br>Date</div>
                    </td>
                    <td style="width:50%;">
                        <div class="of-sign-slot">
                            @if ($sigUri !== '')
                                <img class="of-sign-img" src="{{ $sigUri }}" alt="Authorized signature">
                            @endif
                        </div>
                        <div class="of-sign-line">{{ $company['name'] }}</div>
                        <div class="of-sign-meta">Authorized Signatory<br>Date</div>
                    </td>
                    @else
                    <td style="width:50%;"></td>
                    <td style="width:50%;">
                        <div class="of-sign-slot">
                            @if ($sigUri !== '')
                                <img class="of-sign-img" src="{{ $sigUri }}" alt="Authorized signature">
                            @endif
                        </div>
                        <div class="of-sign-line">{{ $partySignatureLabel }}</div>
                        <div class="of-sign-meta">{{ $company['name'] }}<br>Date</div>
                    </td>
                    @endif
                </tr>
            </table>
        </div>
    </div>
    @include('print.template.partials.truckbill-brand')
    </div>
</div>
@endforeach
@endsection
