@extends('print.template.layout')

@push('styles')
<style>
    .pb-table { width: 100%; border-collapse: collapse; font-size: 9.5px; }
    .pb-table th, .pb-table td { border: 1px solid #000; padding: 3px 4px; vertical-align: top; }
    .pb-table th { background: #f2f2f2; font-weight: 700; text-align: center; }
</style>
@endpush

@section('content')
@php
    $headerPhone = trim((string) ($company['mobile'] ?? ''));
    $headerEmail = trim((string) ($company['email'] ?? ''));
@endphp
<div class="sheet">
    <table class="pb-table">
        <tr>
            <td colspan="11" style="text-align:center; font-weight:700; font-size:15px;">{{ $company['name'] }}</td>
        </tr>
        <tr>
            <td colspan="11" style="text-align:center; font-weight:700; font-size:11.5px;">{{ $company['address'] }}</td>
        </tr>
        @if ($headerPhone !== '')
            <tr>
                <td colspan="11" style="text-align:center; font-size:10.5px;">Phone No: {{ $headerPhone }}</td>
            </tr>
        @endif
        @if ($headerEmail !== '')
            <tr>
                <td colspan="11" style="text-align:center; font-size:10.5px;">Email: {{ $headerEmail }}</td>
            </tr>
        @endif
        <tr><td colspan="11">&nbsp;</td></tr>
        <tr>
            <td colspan="11" style="text-align:center; font-weight:700; font-size:12px;">TRANSPORTATION BILL</td>
        </tr>
        <tr>
            <td colspan="5" style="font-weight:700;">To,</td>
            <td colspan="6"></td>
        </tr>
        <tr>
            <td colspan="5"><b>Apex Manufacturing Pvt Ltd</b></td>
            <td colspan="2"></td>
            <td colspan="2"><b>PAN No.:</b></td>
            <td colspan="2">{{ $company['pan'] }}</td>
        </tr>
        <tr>
            <td colspan="5"><b>Pune, Maharashtra</b></td>
            <td colspan="2"></td>
            <td colspan="2"><b>Bill No.:</b></td>
            <td colspan="2"><b>INV-2026-0105</b></td>
        </tr>
        <tr>
            <td colspan="5">GSTIN: 27AAACA1234B1Z2</td>
            <td colspan="2"></td>
            <td colspan="2"><b>Bill Date:</b></td>
            <td colspan="2"><b>09-12-2026</b></td>
        </tr>
        <tr>
            <td colspan="5">PAN No.: AAACA1234B</td>
            <td colspan="2"></td>
            <td colspan="2"><b>GSTIN:</b></td>
            <td colspan="2">{{ $company['gstin'] }}</td>
        </tr>
        <tr>
            <td colspan="5">State Code: 27</td>
            <td colspan="2"></td>
            <td colspan="2"><b>Reverse Charge:</b></td>
            <td colspan="2"><b>Yes</b></td>
        </tr>
        <tr>
            <td colspan="7"></td>
            <td colspan="2"><b>SAC Code:</b></td>
            <td colspan="2">996511</td>
        </tr>
        <tr>
            <th>Sr.</th>
            <th>LR No.</th>
            <th>Date</th>
            <th>Truck No.</th>
            <th>From</th>
            <th>To</th>
            <th>Goods</th>
            <th>Weight</th>
            <th>Rate</th>
            <th>Freight</th>
            <th>Total</th>
        </tr>
        <tr>
            <td style="text-align:center;">1</td>
            <td style="white-space:pre-line;">LR-2026-0042</td>
            <td>09-12-2026</td>
            <td>MH12AB4567</td>
            <td>Mumbai</td>
            <td>Pune</td>
            <td>Machinery Parts</td>
            <td style="text-align:right;">10 MT</td>
            <td style="text-align:right;">1,850.00</td>
            <td style="text-align:right;">18,500.00</td>
            <td style="text-align:right;"><b>18,500.00</b></td>
        </tr>
        <tr>
            <td colspan="9" style="text-align:right;"><b>Sub Total</b></td>
            <td colspan="2" style="text-align:right;"><b>18,500.00</b></td>
        </tr>
        <tr>
            <td colspan="9" style="text-align:right;">CGST (2.5%)</td>
            <td colspan="2" style="text-align:right;">462.50</td>
        </tr>
        <tr>
            <td colspan="9" style="text-align:right;">SGST (2.5%)</td>
            <td colspan="2" style="text-align:right;">462.50</td>
        </tr>
        <tr>
            <td colspan="9" style="text-align:right;"><b>Grand Total</b></td>
            <td colspan="2" style="text-align:right;"><b>19,425.00</b></td>
        </tr>
        <tr>
            <td colspan="11"><b>Amount in Words:</b> Rupees Nineteen Thousand Four Hundred Twenty Five Only</td>
        </tr>
        <tr>
            <td colspan="6" style="padding:6px;">
                <b>Bank Details:</b><br>
                Bank: HDFC Bank · A/C: 50200012345678 · IFSC: HDFC0000123<br>
                GST payable under Reverse Charge Mechanism by recipient.
            </td>
            <td colspan="5" style="text-align:right; padding:26px 8px 6px; font-weight:700;">
                For {{ $company['name'] }}
            </td>
        </tr>
    </table>
    @include('print.template.partials.invoice-terms')
    @include('print.template.partials.truckbill-brand')
</div>
@endsection
