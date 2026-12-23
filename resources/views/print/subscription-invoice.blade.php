<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $layout['heading'] }} {{ $layout['invoice_number'] }}</title>
    <style>
        @page { size: A4 portrait; margin: 12mm; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            color: #222;
            background: #e5e7eb;
            font-family: Helvetica, Arial, sans-serif;
            font-size: 13px;
            line-height: 1.4;
        }
        .no-print { text-align: right; padding: 12px 16px 0; }
        .no-print button {
            border: 1px solid #d1d5db;
            background: #fff;
            border-radius: 6px;
            padding: 6px 10px;
            cursor: pointer;
        }
        .sheet {
            width: 210mm;
            min-height: 297mm;
            margin: 16px auto;
            padding: 16mm 16mm 20mm;
            background: #fff;
            position: relative;
            page-break-after: always;
        }
        .sheet:last-child { page-break-after: auto; }
        .header { display: flex; justify-content: space-between; gap: 24px; }
        .logo { max-height: 72px; max-width: 180px; object-fit: contain; }
        .heading {
            margin: 0 0 18px;
            text-align: right;
            font-size: 34px;
            font-weight: 400;
            letter-spacing: 0.5px;
            color: #222;
        }
        .supplier { text-align: right; }
        .supplier .name { font-weight: 700; }
        .rule { border: 0; border-top: 1px solid #d1d5db; margin: 16px 0; }
        .parties { display: flex; justify-content: space-between; gap: 24px; }
        .bill-to { width: 52%; }
        .bill-to .label { color: #9ca3af; font-size: 11px; letter-spacing: 0.08em; }
        .bill-to .name { font-weight: 700; margin-top: 4px; }
        .meta { width: 42%; }
        .meta table { width: 100%; border-collapse: collapse; }
        .meta td { padding: 5px 8px; }
        .meta td:first-child { font-weight: 700; text-align: right; white-space: nowrap; }
        .meta td:last-child { text-align: right; white-space: nowrap; }
        .meta tr.due td { background: #e5e7eb; font-weight: 700; }
        .items { width: 100%; border-collapse: collapse; margin-top: 18px; }
        .items th {
            background: #3f3f46;
            color: #fff;
            font-weight: 700;
            text-align: left;
            padding: 8px 10px;
        }
        .items th.num, .items td.num { text-align: right; white-space: nowrap; }
        .items td { padding: 12px 10px 8px; vertical-align: top; border-bottom: 1px solid #d1d5db; }
        .item-title { font-weight: 700; }
        .item-sub, .includes, .validity { margin-top: 2px; }
        .includes { margin-top: 8px; }
        .muted { color: #4b5563; }
        .totals { width: 58%; margin: 18px 0 0 auto; }
        .totals table { width: 100%; border-collapse: collapse; }
        .totals td { padding: 5px 0; }
        .totals td:first-child { text-align: right; padding-right: 16px; }
        .totals td:last-child { text-align: right; white-space: nowrap; }
        .totals tr.total td { font-weight: 700; border-top: 1px solid #d1d5db; padding-top: 8px; }
        .totals tr.pay td { padding-top: 10px; }
        .totals tr.due td { font-weight: 700; border-top: 1px solid #111; padding-top: 8px; }
        .footer {
            position: absolute;
            left: 16mm;
            right: 16mm;
            bottom: 12mm;
            text-align: center;
            color: #9ca3af;
            font-size: 12px;
        }
        .page-two h2 { font-size: 14px; margin: 0 0 6px; }
        .bank { margin-top: 14px; }
        @media print {
            body { background: #fff; }
            .no-print { display: none; }
            .sheet { margin: 0; width: auto; min-height: 273mm; box-shadow: none; }
        }
    </style>
</head>
<body>
    <p class="no-print"><button type="button" onclick="window.print()">Print / Save as PDF</button></p>

    @foreach ([1, 2] as $page)
        <section class="sheet {{ $page === 2 ? 'page-two' : '' }}">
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
                        <div style="margin-top:10px;">{{ $layout['supplier']['phone'] }}</div>
                    @endif
                    @if (! empty($layout['supplier']['website']))
                        <div>{{ $layout['supplier']['website'] }}</div>
                    @endif
                </div>
            </div>

            <hr class="rule">

            @if ($page === 1)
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
                            <div style="margin-top:10px;">{{ $layout['customer']['phone'] }}</div>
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
                                <td>Payment Due:</td>
                                <td>{{ $layout['payment_due'] }}</td>
                            </tr>
                            <tr class="due">
                                <td>Amount Due (INR):</td>
                                <td>{{ $layout['amount_due'] }}</td>
                            </tr>
                        </table>
                    </div>
                </div>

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
                                    @if ($item['sac'] !== '')
                                        <div class="muted">SAC {{ $item['sac'] }}</div>
                                    @endif
                                    @if ($item['includes'] !== [])
                                        <div class="includes">
                                            <div>Includes:</div>
                                            @foreach ($item['includes'] as $include)
                                                <div>{{ $include }}</div>
                                            @endforeach
                                        </div>
                                    @endif
                                    @if (! empty($item['validity']))
                                        <div class="validity">{{ $item['validity'] }}</div>
                                    @endif
                                </td>
                                <td class="num">{{ $item['quantity'] }}</td>
                                <td class="num">{{ $item['price'] }}</td>
                                <td class="num">{{ $item['amount'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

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
                        <tr class="due">
                            <td>Amount Due (INR):</td>
                            <td>{{ $layout['amount_due'] }}</td>
                        </tr>
                    </table>
                </div>
            @else
                @if (! empty($layout['credit_note_reason']))
                    <p><strong>Credit Note Reason:</strong> {{ $layout['credit_note_reason'] }}</p>
                @endif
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
            @endif

            <div class="footer">Page {{ $page }} of 2 for {{ $layout['footer_label'] }}</div>
        </section>
    @endforeach
</body>
</html>
