<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $layout['heading'] }} {{ $layout['invoice_number'] }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 10mm 12mm 14mm;
            @bottom-center {
                content: "Page " counter(page) " of " counter(pages) " for {{ $layout['footer_label'] }}";
                color: #9ca3af;
                font-size: 11px;
                font-family: Helvetica, Arial, sans-serif;
            }
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            color: #222;
            background: #e5e7eb;
            font-family: Helvetica, Arial, sans-serif;
            font-size: 12px;
            line-height: 1.35;
        }
        .no-print { text-align: right; padding: 10px 16px 0; }
        .no-print button {
            border: 1px solid #d1d5db;
            background: #fff;
            border-radius: 6px;
            padding: 6px 10px;
            cursor: pointer;
        }
        .invoice {
            width: 210mm;
            margin: 12px auto;
            padding: 10mm 12mm 8mm;
            background: #fff;
        }
        .header { display: flex; justify-content: space-between; gap: 16px; }
        .logo { max-height: 52px; max-width: 150px; object-fit: contain; }
        .heading {
            margin: 0 0 8px;
            text-align: right;
            font-size: 28px;
            font-weight: 400;
            letter-spacing: 0.4px;
            color: #222;
        }
        .supplier { text-align: right; }
        .supplier .name { font-weight: 700; }
        .rule { border: 0; border-top: 1px solid #d1d5db; margin: 10px 0; }
        .parties { display: flex; justify-content: space-between; gap: 16px; }
        .bill-to { width: 54%; }
        .bill-to .label { color: #9ca3af; font-size: 10px; letter-spacing: 0.08em; }
        .bill-to .name { font-weight: 700; margin-top: 2px; }
        .meta { width: 42%; }
        .meta table { width: 100%; border-collapse: collapse; }
        .meta td { padding: 2px 6px; }
        .meta td:first-child { font-weight: 700; text-align: right; white-space: nowrap; }
        .meta td:last-child { text-align: right; white-space: nowrap; }
        .items { width: 100%; border-collapse: collapse; margin-top: 12px; }
        .items thead { display: table-header-group; }
        .items th {
            background: #3f3f46;
            color: #fff;
            font-weight: 700;
            text-align: left;
            padding: 6px 8px;
        }
        .items th.num, .items td.num { text-align: right; white-space: nowrap; }
        .items tr { break-inside: avoid; page-break-inside: avoid; }
        .items td { padding: 7px 8px 6px; vertical-align: top; border-bottom: 1px solid #d1d5db; }
        .item-title { font-weight: 700; }
        .item-sub, .includes, .validity { margin-top: 1px; }
        .includes { margin-top: 3px; }
        .validity-block { margin-top: 8px; }
        .totals { width: 62%; margin: 10px 0 0 auto; break-inside: avoid; page-break-inside: avoid; }
        .totals table { width: 100%; border-collapse: collapse; }
        .totals td { padding: 3px 0; }
        .totals td:first-child { text-align: right; padding-right: 14px; }
        .totals td:last-child { text-align: right; white-space: nowrap; }
        .totals tr.total td { font-weight: 700; border-top: 1px solid #d1d5db; padding-top: 6px; }
        .totals tr.pay td { padding-top: 6px; }
        .closing { margin-top: 12px; break-inside: avoid; page-break-inside: avoid; }
        .closing h2 { font-size: 13px; margin: 0 0 4px; }
        .bank { margin-top: 8px; }
        .screen-footer {
            margin-top: 14px;
            text-align: center;
            color: #9ca3af;
            font-size: 11px;
        }
        @media print {
            body { background: #fff; }
            .no-print, .screen-footer { display: none; }
            .invoice { margin: 0; width: auto; padding: 0; }
        }
    </style>
</head>
<body>
    <p class="no-print"><button type="button" onclick="window.print()">Print / Save as PDF</button></p>

    <article class="invoice">
        <div class="header">
            <div>
                @if (! empty($logoDataUri))
                    <img class="logo" src="{{ $logoDataUri }}" alt="Supplier Logo">
                @endif
            </div>
            <div class="supplier">
                <h1 class="heading">{{ $layout['heading'] }}</h1>
                @if ($layout['supplier']['legal_name'] !== '')
                    <div class="name">{{ $layout['supplier']['legal_name'] }}</div>
                @endif
                @if (! empty($layout['supplier']['gstin_line']))
                    <div>{{ $layout['supplier']['gstin_line'] }}</div>
                @endif
                @foreach ($layout['supplier']['address_lines'] as $line)
                    <div>{{ $line }}</div>
                @endforeach
                @if (! empty($layout['supplier']['phone']))
                    <div style="margin-top:6px;">{{ $layout['supplier']['phone'] }}</div>
                @endif
                @if (! empty($layout['supplier']['website']))
                    <div>{{ $layout['supplier']['website'] }}</div>
                @endif
            </div>
        </div>

        <hr class="rule">

        <div class="parties">
            <div class="bill-to">
                <div class="label">BILL TO</div>
                <div class="name">{{ $layout['customer']['name_line'] }}</div>
                @if (! empty($layout['customer']['contact_person']))
                    <div>{{ $layout['customer']['contact_person'] }}</div>
                @endif
                @foreach ($layout['customer']['address_lines'] as $line)
                    <div>{{ $line }}</div>
                @endforeach
                @if (! empty($layout['customer']['phone']))
                    <div style="margin-top:6px;">{{ $layout['customer']['phone'] }}</div>
                @endif
                @if (! empty($layout['customer']['email']))
                    <div>{{ $layout['customer']['email'] }}</div>
                @endif
            </div>
            <div class="meta">
                <table>
                    <tr>
                        <td>Invoice Number:</td>
                        <td>{{ $layout['invoice_number'] }}</td>
                    </tr>
                    <tr>
                        <td>Invoice Date:</td>
                        <td>{{ $layout['invoice_date'] }}</td>
                    </tr>
                    <tr>
                        <td>SAC Code:</td>
                        <td>{{ $layout['sac_code'] }}</td>
                    </tr>
                </table>
            </div>
        </div>

        @if (! empty($layout['credit_note_reason']))
            <p style="margin:8px 0 0;"><strong>Credit Note Reason:</strong> {{ $layout['credit_note_reason'] }}</p>
        @endif

        <table class="items">
            <thead>
                <tr>
                    <th>Items</th>
                    <th class="num">Quantity</th>
                    <th class="num">Price</th>
                    <th class="num">Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($layout['items'] as $item)
                    <tr>
                        <td>
                            <div class="item-title">{{ $item['title'] }}</div>
                            @if (! empty($item['subtitle']))
                                <div class="item-sub">{{ $item['subtitle'] }}</div>
                            @endif
                            @if ($item['includes'] !== [])
                                <div class="includes">Includes: {{ implode(', ', $item['includes']) }}</div>
                            @endif
                        </td>
                        <td class="num">{{ $item['quantity'] }}</td>
                        <td class="num">{{ $item['price'] }}</td>
                        <td class="num">{{ $item['amount'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if (! empty($layout['validity']))
            <div class="validity-block">{{ $layout['validity'] }}</div>
        @endif

        <div class="totals">
            <table>
                @foreach ($layout['totals'] as $row)
                    <tr class="{{ $row['emphasis'] ? 'total' : '' }}">
                        <td>{{ $row['label'] }}</td>
                        <td>{{ $row['amount'] }}</td>
                    </tr>
                @endforeach
                @foreach ($layout['payments'] as $payment)
                    <tr class="pay">
                        <td>{{ $payment['label'] }}</td>
                        <td>{{ $payment['amount'] }}</td>
                    </tr>
                @endforeach
            </table>
        </div>

        @if (! empty($layout['notes_terms']) || ! empty($layout['bank']))
            <div class="closing">
                @if (! empty($layout['notes_terms']))
                    <h2>Notes / Terms</h2>
                    <div>{!! nl2br(e($layout['notes_terms'])) !!}</div>
                @endif
                @if (! empty($layout['bank']))
                    <div class="bank">
                        <div>Bank Details :</div>
                        <div>{{ $layout['bank']['legal_name_pan'] }}</div>
                        @if (! empty($layout['bank']['bank_name']))
                            <div>{{ $layout['bank']['bank_name'] }}</div>
                        @endif
                        <div>{{ $layout['bank']['account_line'] }}</div>
                    </div>
                @endif
            </div>
        @endif

        <div class="screen-footer">{{ $layout['footer_label'] }}</div>
    </article>
</body>
</html>
