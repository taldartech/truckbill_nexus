@extends('print.template.layout')

@push('styles')
<style>
    .mc-table { width: 100%; border-collapse: collapse; font-size: 9px; }
    .mc-table th, .mc-table td { border: 1px solid #000; padding: 3px 4px; vertical-align: top; }
    .mc-table th { background: #f2f2f2; font-weight: 700; text-align: center; }
</style>
@endpush

@section('content')
<div class="sheet">
    <table class="mc-table">
        <tr>
            <td colspan="14" style="text-align:center; font-weight:700; font-size:15px;">{{ $company['name'] }}</td>
        </tr>
        <tr>
            <td colspan="14" style="text-align:center; font-weight:700; font-size:12px;">{{ $company['address'] }}</td>
        </tr>
        <tr>
            <td colspan="14" style="text-align:center; font-weight:700; font-size:11px;">Phone No {{ $company['mobile'] }}</td>
        </tr>
        <tr>
            <td colspan="3" style="font-weight:700;">Memo No.: MEMO-2026-0034</td>
            <td colspan="8" style="font-weight:700;">Apex Manufacturing Pvt Ltd, MIDC Chakan, Pune</td>
            <td colspan="3" style="font-weight:700;">Dt: 09-12-2026</td>
        </tr>
        <tr>
            <td colspan="14" style="text-align:center; font-weight:700;">Summary</td>
        </tr>
        <tr>
            <td colspan="7" style="font-weight:700;">Charge Type</td>
            <td colspan="3" style="font-weight:700;">QTY (MT)</td>
            <td colspan="4" style="font-weight:700;">Amount</td>
        </tr>
        <tr>
            <td colspan="7">FTL Freight</td>
            <td colspan="3" style="text-align:right;">10.00</td>
            <td colspan="4" style="text-align:right;">18,500.00</td>
        </tr>
        <tr><td colspan="14">&nbsp;</td></tr>
        <tr>
            <th>Truck No</th>
            <th>From Place</th>
            <th>To Place</th>
            <th>Consignment No</th>
            <th>Date</th>
            <th>Lane</th>
            <th>Loading QTY(MT)</th>
            <th>Unloading QTY(MT)</th>
            <th>Rate</th>
            <th>Damage</th>
            <th>Shortage</th>
            <th>Amt.</th>
            <th>S.Tax</th>
            <th>S.B.Cess</th>
        </tr>
        <tr>
            <td>MH12AB4567</td>
            <td>Mumbai</td>
            <td>Pune</td>
            <td>LR-2026-0042</td>
            <td>09-12-2026</td>
            <td>FTL</td>
            <td style="text-align:right;">10.000</td>
            <td style="text-align:right;">10.000</td>
            <td style="text-align:right;">1,850.00</td>
            <td style="text-align:right;">0.00</td>
            <td style="text-align:right;">0.00</td>
            <td style="text-align:right;">18,500.00</td>
            <td style="text-align:right;">0.00</td>
            <td style="text-align:right;">0.00</td>
        </tr>
        <tr>
            <td colspan="9"></td>
            <td colspan="4" style="font-weight:700; text-align:right;">Gross Total:</td>
            <td style="text-align:right;">18,500.00</td>
        </tr>
        <tr>
            <td colspan="9"></td>
            <td colspan="4" style="font-weight:700; text-align:right;">Less: Shortage</td>
            <td style="text-align:right;">0.00</td>
        </tr>
        <tr>
            <td colspan="9"></td>
            <td colspan="4" style="font-weight:700; text-align:right;">Less: Damage</td>
            <td style="text-align:right;">0.00</td>
        </tr>
        <tr>
            <td colspan="9"></td>
            <td colspan="4" style="font-weight:700; text-align:right;">Net Amount:</td>
            <td style="text-align:right;"><b>18,500.00</b></td>
        </tr>
    </table>
    <div style="margin-top:4px; font-size:7px; text-align:right;">Digitally Managed by TruckBill (www.truckbill.in)</div>
</div>
@endsection
