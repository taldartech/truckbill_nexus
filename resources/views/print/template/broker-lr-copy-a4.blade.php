<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Lorry Receipt / Good Receipt / Bilty Copy - {{ $lr->lr_number }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 8mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 10px;
            color: #111827;
            margin: 0;
            padding: 0;
            background: #fff;
        }
        .page-wrap {
            width: 100%;
        }
        .copy-block {
            border: 1.5px solid #111827;
            border-radius: 6px;
            padding: 8px 10px;
            margin-bottom: 10px;
            page-break-inside: avoid;
        }
        .copy-top-title {
            text-align: center;
            font-size: 10px;
            font-weight: 700;
            margin-bottom: 4px;
        }
        .header-box {
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 1px solid #111827;
            padding-bottom: 5px;
            margin-bottom: 5px;
        }
        .header-logo {
            width: 60px;
            max-height: 44px;
            object-fit: contain;
        }
        .header-center {
            flex: 1;
            text-align: center;
            padding: 0 8px;
        }
        .company-name {
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.3px;
        }
        .company-meta {
            font-size: 9px;
            line-height: 1.3;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            border: 1px solid #111827;
            padding: 3px 5px;
            vertical-align: top;
            font-size: 9.5px;
        }
        th {
            background: #f3f4f6;
            font-weight: 700;
            text-align: left;
        }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .notice-row th {
            text-align: center;
            font-size: 9px;
            padding: 2px 4px;
        }
        .notice-row td {
            font-size: 8px;
            line-height: 1.25;
        }
        .footer-row {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            margin-top: 6px;
            font-size: 8.5px;
        }
        .footer-left {
            width: 65%;
            line-height: 1.35;
        }
        .footer-right {
            width: 32%;
            text-align: right;
        }
        .sig-img {
            max-height: 32px;
            object-fit: contain;
            display: block;
            margin-left: auto;
            margin-bottom: 2px;
        }
        .copy-badge {
            display: inline-block;
            border: 1px solid #111827;
            padding: 1px 6px;
            font-weight: 700;
            font-size: 9px;
            margin-top: 2px;
        }
        .cut-line {
            border-top: 1px dashed #9ca3af;
            margin: 8px 0;
        }
        @media print {
            body { margin: 0; }
        }
    </style>
</head>
<body>
@php
    $copies = ['CONSIGNOR COPY', 'DRIVER COPY'];
    $ewayNos = $lr->ewayBills->pluck('ewb_number')->filter()->implode(', ');
    $totalQty = $lr->goodsRows->sum(fn ($row) => (float) ($row->package_count ?? $row->quantity ?? 0));
    $totalWeightKg = $lr->goodsRows->sum(fn ($row) => (float) ($row->charged_weight ?? $row->actual_weight ?? 0));
    $truckOwnerPan = $lr->lorryHire?->transporter?->pan ?? '';
    $invoiceNo = $lr->invoice_number ?? $lr->party_invoice_number ?? '';
    $isRcm = strtolower((string) ($company->gst_mechanism ?? '')) === 'rcm';
@endphp
<div class="page-wrap">
    @foreach ($copies as $idx => $copyLabel)
        <div class="copy-block">
            <div class="copy-top-title">Lorry Receipt / Good Receipt / Bilty Copy - {{ $lr->lr_number }}</div>
            <div class="header-box">
                @if (!empty($company->logo_url))
                    <img src="{{ $company->logo_url }}" alt="Logo" class="header-logo">
                @endif
                <div class="header-center">
                    <div class="company-name">{{ $company->name }}</div>
                    <div class="company-meta">
                        @if (!empty($company->address))
                            {{ $company->address }}<br>
                        @endif
                        GST No: {{ $company->gstin ?? '—' }}, PAN No: {{ $company->pan ?? '—' }}
                    </div>
                </div>
            </div>

            <table>
                <tr class="notice-row">
                    <th style="width: 24%;">CAUTION</th>
                    <th style="width: 26%;">INSURANCE</th>
                    <th style="width: 50%;">NOTICE</th>
                </tr>
                <tr class="notice-row">
                    <td>This consignment will not be detained, delivered, re-quoted, or re-booked without consignee Bank's written permission.</td>
                    <td>The Consignor has stated that he has not insured the consignment OR has insured the consignment.</td>
                    <td>The consignment covered by this set of Special Good Receipt (Bilty) form shall be stored under control of the Transport Operator and shall be delivered to the consignee Party, whose name is mentioned in the Good Receipt (Bilty).</td>
                </tr>
            </table>

            <table style="margin-top: 4px;">
                <tr>
                    <td style="width: 18%;"><strong>LR No.:</strong><br>{{ $lr->lr_number }}</td>
                    <td style="width: 22%;"><strong>Truck Owner PAN:</strong><br>{{ $truckOwnerPan ?: '—' }}</td>
                    <td style="width: 18%;"><strong>LR Date:</strong><br>{{ $lr->lr_date?->format('d.m.Y') ?? '—' }}</td>
                    <td style="width: 22%;"><strong>Truck Number:</strong><br>{{ $lr->vehicle?->registration_number ?? '—' }}</td>
                    <td style="width: 20%;"><strong>Invoice No:</strong><br>{{ $invoiceNo ?: '—' }}</td>
                </tr>
            </table>

            <table style="margin-top: 4px;">
                <tr>
                    <td style="width: 60%;">
                        <strong>Consignor's Name:</strong> {{ $lr->consignor?->name ?? '—' }} &nbsp; <strong>GST NO:</strong> {{ $lr->consignor?->gstin ?? '—' }}<br>
                        <strong>Consignee's Name:</strong> {{ $lr->consignee?->name ?? '—' }} &nbsp; <strong>GST NO:</strong> {{ $lr->consignee?->gstin ?? '—' }}
                    </td>
                    <td style="width: 40%;">
                        <strong>From:</strong> {{ $lr->fromStation?->name ?? $lr->from_text ?? '—' }}<br>
                        <strong>To:</strong> {{ $lr->toStation?->name ?? $lr->to_text ?? '—' }}<br>
                        <strong>Unloading Station:</strong> {{ $lr->unloading_station ?? $lr->toStation?->name ?? $lr->to_text ?? '—' }}
                    </td>
                </tr>
            </table>

            <table style="margin-top: 4px;">
                <thead>
                    <tr>
                        <th style="width: 55%;">Description</th>
                        <th style="width: 20%;" class="text-right">No. of Units</th>
                        <th style="width: 25%;" class="text-right">Weight</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($lr->goodsRows as $row)
                        <tr>
                            <td>{{ $row->goodsType?->name ?? $row->description ?? 'Goods' }}</td>
                            <td class="text-right">{{ number_format((float) ($row->package_count ?? $row->quantity ?? 0), 2) }}</td>
                            <td class="text-right">{{ \App\Support\Formatting\DisplayNumberFormatter::printWeightFromKg($row->charged_weight ?? $row->actual_weight) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td>Goods</td>
                            <td class="text-right">0.00</td>
                            <td class="text-right">0.000</td>
                        </tr>
                    @endforelse
                    <tr>
                        <th>Total</th>
                        <th class="text-right">{{ number_format((float) $totalQty, 2) }}</th>
                        <th class="text-right">{{ \App\Support\Formatting\DisplayNumberFormatter::printWeightFromKg($totalWeightKg) }}</th>
                    </tr>
                </tbody>
            </table>

            <table style="margin-top: 4px;">
                <tr>
                    <td style="width: 65%;"><strong>E-Way Bill:</strong> {{ $ewayNos ?: '—' }}</td>
                    <td style="width: 35%;" class="text-right">
                        <strong>Total Freight:</strong>
                        @if ($showFreight)
                            ₹{{ number_format((float) ($lr->freight_total ?? 0), 2) }}
                        @endif
                    </td>
                </tr>
            </table>

            <div class="footer-row">
                <div class="footer-left">
                    <strong>AT OWNERS RISK</strong><br>
                    We hereby declare that we have not availed Input Tax Credit (ITC) on inputs/input services/capital goods.<br>
                    @if ($isRcm)
                        GST is payable by the recipient under Reverse Charge Mechanism (RCM).<br>
                    @endif
                    <span class="copy-badge">{{ $copyLabel }}</span>
                </div>
                <div class="footer-right">
                    @if (!empty($company->signature_url))
                        <img src="{{ $company->signature_url }}" alt="Signature" class="sig-img">
                    @endif
                    <strong>For {{ $company->name }}</strong><br>
                    Authorized Signatory
                </div>
            </div>
            @include('print.template.partials.truckbill-brand')
        </div>
        @if ($idx === 0)
            <div class="cut-line"></div>
        @endif
    @endforeach
</div>
@if ($autoPrint)
    <script>
        window.addEventListener('load', function () {
            window.print();
        });
    </script>
@endif
</body>
</html>
