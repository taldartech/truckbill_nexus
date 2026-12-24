<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Memo Copy - {{ $memoNumber }}</title>
    <style>
        @page { margin: 20px 15px; }
        body {
            font-family: Arial, sans-serif;
            font-size: 9pt;
            margin: 0;
            padding: 12px;
            color: #000;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
            table-layout: fixed;
        }
        th, td {
            border: 1px solid #000;
            padding: 4px;
            font-size: 8pt;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        th {
            background-color: #f2f2f2;
            color: #000;
            font-weight: bold;
        }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .fw-bold { font-weight: bold; }
        @media print {
            body { padding: 0; }
            .no-print { display: none; }
        }
    </style>
</head>
<body>
    <div class="no-print" style="margin-bottom: 10px; text-align: right;">
        <button onclick="window.print()" style="padding: 6px 14px; font-size: 12px; cursor: pointer;">Print / Save PDF</button>
    </div>

    <table>
        <tr>
            <td class="text-center fw-bold" style="font-size: 16px;" colspan="14">{{ $company->name }}</td>
        </tr>
        <tr>
            <td class="text-center fw-bold" style="font-size: 12px;" colspan="14">
                {{ $branch->address ?? $company->address ?? '' }}{{ filled($branch->city ?? null) ? ', ' . $branch->city : '' }}
            </td>
        </tr>
        <tr>
            <td class="text-center fw-bold" style="font-size: 11px;" colspan="14">
                Phone No {{ $branch->contact_number ?? $company->contact_number ?? '—' }}
            </td>
        </tr>
        <tr>
            <td class="fw-bold" colspan="2">Memo No.: {{ $memoNumber }}</td>
            <td class="fw-bold" colspan="9">
                {{ $customer?->name ?? '—' }}{{ filled($customer?->address ?? null) ? ', ' . $customer->address : '' }}{{ filled($customer?->city ?? null) ? ', ' . $customer->city : '' }}
            </td>
            <td class="fw-bold" colspan="3">Dt: {{ date('d-m-Y') }}</td>
        </tr>
        <tr>
            <td class="fw-bold text-center" colspan="14">Summary</td>
        </tr>
        <tr>
            <td class="fw-bold" colspan="7">Charge Type</td>
            <td class="fw-bold text-right" colspan="3">Weight</td>
            <td class="fw-bold text-right" colspan="4">Amount</td>
        </tr>
        @foreach ($summaryRows as $sumRow)
            <tr>
                <td colspan="7">{{ $sumRow['lane'] }}</td>
                <td class="text-right" colspan="3">{{ \App\Support\Formatting\DisplayNumberFormatter::printWeightFromMt($sumRow['weight'] ?? 0) }}</td>
                <td class="text-right" colspan="4">{{ number_format($sumRow['amount'], 2) }}</td>
            </tr>
        @endforeach
        <tr>
            <td colspan="14">&nbsp;</td>
        </tr>
        <tr>
            <th>Truck No</th>
            <th>From Place</th>
            <th>To Place</th>
            <th>Consignment No</th>
            <th>Date</th>
            <th>Lane</th>
            <th class="text-right">Loading Weight</th>
            <th class="text-right">Unloading Weight</th>
            <th class="text-right">Rate</th>
            <th class="text-right">Damage</th>
            <th class="text-right">Shortage</th>
            <th class="text-right">Amt.</th>
            <th class="text-right">S.Tax</th>
            <th class="text-right">S.B.Cess</th>
        </tr>
        @foreach ($rows as $row)
            <tr>
                <td>{{ $row['truck_no'] }}</td>
                <td>{{ $row['from_place'] }}</td>
                <td>{{ $row['to_place'] }}</td>
                <td>{{ $row['lr_number'] }}</td>
                <td>{{ $row['lr_date'] }}</td>
                <td>{{ $row['lane'] }}</td>
                <td class="text-right">{{ \App\Support\Formatting\DisplayNumberFormatter::printWeightFromMt($row['loading_mt'] ?? 0) }}</td>
                <td class="text-right">{{ \App\Support\Formatting\DisplayNumberFormatter::printWeightFromMt($row['unloading_mt'] ?? 0) }}</td>
                <td class="text-right">{{ number_format($row['rate'], 2) }}</td>
                <td class="text-right">{{ number_format($row['damage'], 2) }}</td>
                <td class="text-right">{{ number_format($row['shortage'], 2) }}</td>
                <td class="text-right">{{ number_format($row['amount'], 2) }}</td>
                <td class="text-right">0.00</td>
                <td class="text-right">0.00</td>
            </tr>
        @endforeach
        <tr class="fw-bold">
            <td colspan="11" class="text-right">Gross Total:</td>
            <td class="text-right">{{ number_format($totals['amount'], 2) }}</td>
            <td colspan="2"></td>
        </tr>
        <tr>
            <td colspan="11" class="text-right fw-bold">Less :Shortage</td>
            <td class="text-right">{{ number_format($totals['shortage'], 2) }}</td>
            <td colspan="2"></td>
        </tr>
        <tr>
            <td colspan="11" class="text-right fw-bold">Less: Damage</td>
            <td class="text-right">{{ number_format($totals['damage'], 2) }}</td>
            <td colspan="2"></td>
        </tr>
        <tr class="fw-bold">
            <td colspan="11" class="text-right">Net Total</td>
            <td class="text-right">{{ number_format($totals['amount'] - $totals['shortage'] - $totals['damage'], 2) }}</td>
            <td colspan="2"></td>
        </tr>
        <tr>
            <td colspan="11" class="text-right fw-bold">Service Tax</td>
            <td class="text-right">0.00</td>
            <td colspan="2"></td>
        </tr>
        <tr>
            <td colspan="11" class="text-right fw-bold">Swachh Bharat cess</td>
            <td class="text-right">0.00</td>
            <td colspan="2"></td>
        </tr>
        <tr class="fw-bold">
            <td colspan="11" class="text-right">Total Value :</td>
            <td class="text-right">{{ number_format($totals['amount'] - $totals['shortage'] - $totals['damage'], 2) }}</td>
            <td colspan="2"></td>
        </tr>
        <tr>
            <td colspan="14" class="text-center fw-bold">DECLARATION</td>
        </tr>
        <tr>
            <td colspan="14" style="font-size: 7.5pt;">
                We hereby declare that we have not availed GST credit paid on input or capital goods used for providing services under GST rules 2017. GST service file under RCM &amp; GST liabilities is of service recipient.
            </td>
        </tr>
        <tr>
            <td colspan="14" class="text-right fw-bold" style="padding-top: 24px;">
                For {{ $company->name }}<br/><br/>
                Authorized Signatory
            </td>
        </tr>
    </table>

    @include('print.template.partials.truckbill-brand')
</body>
</html>
