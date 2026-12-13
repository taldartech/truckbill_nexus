@extends('print.template.layout')

@section('content')
@php
    $v = $voucherData ?? null;
    $isReal = $v !== null;
    $branchName = $isReal ? ($v['branch_name'] ?: 'Head Office') : 'Main Branch';
    $branchMobile = $company['mobile'];
    $branchAddress = $company['address'];
    $voucherNo = $isReal ? $v['voucher_number'] : 'VCH-2026-0021';
    $voucherDate = $isReal ? $v['voucher_date'] : '09-12-2026';
    $status = $isReal ? $v['status'] : 'Pending';
    $lorryHire = $isReal ? $v['lorry_hire'] : '2';
    $lrNumber = $isReal ? $v['lr_number'] : 'LR-2026-0042';
    $payee = $isReal ? $v['payee'] : 'Apex Transport Services';
    $truckDriver = $isReal ? $v['truck_driver'] : 'MH12AB4567';
    $route = $isReal ? $v['route'] : 'Mumbai -> Pune';
    $paymentType = $isReal ? $v['payment_type'] : 'Advance';
    $paymentMode = $isReal ? $v['payment_mode'] : 'Cash';
    $bankAccount = $isReal ? $v['bank_cash_account'] : '—';
    $amountPaid = $isReal ? $v['amount_paid'] : '₹1,000.00';
    $amountInWords = $isReal ? ($v['amount_in_words'] ?? '') : 'Rupees One Thousand Only';
    $remark = $isReal ? $v['remark'] : '—';
    if (! ($with_freight ?? true)) {
        $amountPaid = '—';
        $amountInWords = '';
    }
@endphp
<div class="sheet" style="padding:12px;">
    <div style="border:1px solid #334155; padding:4px;">
        <div style="border:1.5px solid #0f172a; padding:14px; font-family:Arial, sans-serif; color:#0f172a; font-size:10.5px;">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; padding-bottom:10px; border-bottom:1.5px solid #0f172a;">
                <div style="display:flex; align-items:center; gap:12px;">
                    @include('print.template.partials.company-logo', ['maxHeight' => '42px', 'maxWidth' => '80px'])
                    <div>
                        <div style="font-size:14px; font-weight:800;">{{ $company['name'] }}</div>
                        <div style="font-size:9.5px; color:#334155;">Branch: {{ $branchName }} · Mob: {{ $branchMobile }}</div>
                        <div style="font-size:9.5px; color:#334155;">GSTIN: {{ $company['gstin'] ?: '—' }} · PAN: {{ $company['pan'] ?: '—' }}</div>
                        <div style="font-size:9px; color:#475569;">{{ $branchAddress }}</div>
                    </div>
                </div>
                <div style="text-align:right;">
                    <div style="font-size:13px; font-weight:800;">PAYMENT VOUCHER {{ $voucherNo }}</div>
                    <div style="font-size:9.5px; color:#334155;">Date: {{ $voucherDate }}</div>
                    <div style="font-size:9.5px; color:#334155;">Status: {{ $status }}</div>
                </div>
            </div>

            <table style="width:100%; border-collapse:collapse; margin-top:10px; font-size:10px;">
                <tr>
                    <td style="border:1px solid #334155; padding:4px 6px; font-weight:700; width:20%;">Lorry Hire / Challan</td>
                    <td style="border:1px solid #334155; padding:4px 6px; width:34%;">{{ $lorryHire }}</td>
                    <td style="border:1px solid #334155; padding:4px 6px; font-weight:700; width:18%;">LR Number</td>
                    <td style="border:1px solid #334155; padding:4px 6px; width:28%;">{{ $lrNumber }}</td>
                </tr>
                <tr>
                    <td style="border:1px solid #334155; padding:4px 6px; font-weight:700;">Payee / Transporter</td>
                    <td style="border:1px solid #334155; padding:4px 6px;">{{ $payee }}</td>
                    <td style="border:1px solid #334155; padding:4px 6px; font-weight:700;">Truck / Driver</td>
                    <td style="border:1px solid #334155; padding:4px 6px;">{{ $truckDriver }}</td>
                </tr>
                <tr>
                    <td style="border:1px solid #334155; padding:4px 6px; font-weight:700;">Route</td>
                    <td colspan="3" style="border:1px solid #334155; padding:4px 6px;">{{ $route }}</td>
                </tr>
                <tr>
                    <td style="border:1px solid #334155; padding:4px 6px; font-weight:700;">Payment Type</td>
                    <td style="border:1px solid #334155; padding:4px 6px;">{{ $paymentType }}</td>
                    <td style="border:1px solid #334155; padding:4px 6px; font-weight:700;">Payment Mode</td>
                    <td style="border:1px solid #334155; padding:4px 6px;">{{ $paymentMode }}</td>
                </tr>
                <tr>
                    <td style="border:1px solid #334155; padding:4px 6px; font-weight:700;">Bank / Cash Account</td>
                    <td style="border:1px solid #334155; padding:4px 6px;">{{ $bankAccount }}</td>
                    <td style="border:1px solid #334155; padding:4px 6px; font-weight:700;">Amount Paid</td>
                    <td style="border:1px solid #334155; padding:4px 6px; text-align:right; font-weight:700;">{{ $amountPaid }}</td>
                </tr>
            </table>

            <div style="margin-top:8px; font-size:10px; line-height:1.5;">
                @if ($amountInWords !== '')
                    <div><strong>Amount in Words:</strong> {{ $amountInWords }}</div>
                @endif
                <div><strong>Remark:</strong> {{ $remark }}</div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:18px; margin-top:34px; font-size:9.5px;">
                <div><div style="border-top:1px solid #334155; padding-top:3px;">Receiver's Signature</div></div>
                <div><div style="border-top:1px solid #334155; padding-top:3px;">Prepared By</div></div>
                <div><div style="border-top:1px solid #334155; padding-top:3px;">Authorised Signatory ({{ $company['name'] }})</div></div>
            </div>
        </div>
        <div style="text-align:right; font-size:8px; color:#64748b; margin-top:2px;">Digitally Managed by TruckBill (www.truckbill.in)</div>
    </div>
</div>
@endsection
