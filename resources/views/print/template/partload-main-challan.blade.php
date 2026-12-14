@extends('print.template.layout')

@section('content')
@php
    $m = $mainChallanData ?? null;
    $isReal = $m !== null;
    $branchLine = $isReal ? ($m['branch_line'] ?: ($company['address'].($company['mobile'] ? ', Phone: '.$company['mobile'] : ''))) : ($company['address'].($company['mobile'] ? ', Phone: '.$company['mobile'] : ''));
    $mainChallanNo = $isReal ? $m['main_challan_no'] : '1';
    $date = $isReal ? $m['date'] : '09-Dec-2026';
    $truckNo = $isReal ? $m['truck_no'] : 'MH12AB4567';
    $driver = $isReal ? $m['driver'] : 'Ramesh Kumar';
    $from = $isReal ? $m['from'] : 'Mumbai';
    $to = $isReal ? $m['to'] : 'Pune';
    $lines = $isReal ? $m['lines'] : [
        ['sn' => 1, 'challan_no' => '1', 'to_station' => 'Pune', 'nugs' => '20', 'weight' => '10000 KG', 'paid_frt' => '₹0.00', 'to_pay_frt' => '₹18,500.00', 'lab_cro' => '0.00', 'kat_hd' => '0.00', 'balance_freight' => '₹18,500.00'],
    ];
    $totalPackages = $isReal ? $m['total_packages'] : '20';
    $totalWeight = $isReal ? $m['total_weight'] : '10000 KG';
    $totalPaidFrt = $isReal ? $m['total_paid_frt'] : '₹0.00';
    $totalToPayFrt = $isReal ? $m['total_to_pay_frt'] : '₹18,500.00';
    $totalLabCro = $isReal ? $m['total_lab_cro'] : '0.00';
    $totalKatHd = $isReal ? $m['total_kat_hd'] : '0.00';
    $totalBalance = $isReal ? $m['total_balance'] : '₹18,500.00';
    $totalBookingFreight = $isReal ? $m['total_booking_freight'] : '₹18,500.00';
    $totalCrossingFreight = $isReal ? $m['total_crossing_freight'] : '₹0.00';
    $leftTotal = $isReal ? $m['left_total'] : '₹18,500.00';
    $gstTax = $isReal ? $m['gst_tax'] : '₹0.00';
    $cartage = $isReal ? $m['cartage_dalali_pf'] : '₹0.00';
    $paidBilty = $isReal ? $m['paid_bilty'] : '₹0.00';
    $labour = $isReal ? $m['labour'] : '₹0.00';
    $kat = $isReal ? $m['kat'] : '₹0.00';
    $homeDelivery = $isReal ? $m['home_delivery'] : '₹0.00';
    $truckFreight = $isReal ? $m['truck_freight'] : '₹0.00';
    $rightTotal = $isReal ? $m['right_total'] : '₹0.00';
    $cashReceive = $isReal ? $m['cash_receive'] : '₹0.00';
    $cashPaid = $isReal ? $m['cash_paid'] : '₹0.00';
    $netAmount = $isReal ? $m['net_amount'] : '0.00 Dr To —';
    $remark = $isReal ? $m['remark'] : '—';
    $preparedBy = $isReal ? $m['prepared_by'] : 'Admin';
    if (! ($with_freight ?? true)) {
        foreach ($lines as $lineIndex => $line) {
            $lines[$lineIndex]['paid_frt'] = '—';
            $lines[$lineIndex]['to_pay_frt'] = '—';
            $lines[$lineIndex]['lab_cro'] = '—';
            $lines[$lineIndex]['kat_hd'] = '—';
            $lines[$lineIndex]['balance_freight'] = '—';
        }
        $totalPaidFrt = $totalToPayFrt = $totalLabCro = $totalKatHd = $totalBalance = '—';
        $totalBookingFreight = $totalCrossingFreight = $leftTotal = $gstTax = $cartage = $paidBilty = '—';
        $labour = $kat = $homeDelivery = $truckFreight = $rightTotal = $cashReceive = $cashPaid = $netAmount = '—';
    }
@endphp
<div class="sheet" style="padding:12px;">
    <div style="border:1px solid #334155; padding:4px;">
        <div style="border:1.5px solid #0f172a; padding:12px 14px; font-family:Arial, sans-serif; color:#0f172a; font-size:10.5px;">
            <div style="display:flex; align-items:center; gap:12px; border-bottom:1.5px solid #0f172a; padding-bottom:8px;">
                <div>
                    @include('print.template.partials.company-logo', ['maxHeight' => '46px', 'maxWidth' => '90px'])
                </div>
                <div style="flex:1; text-align:center;">
                    <div style="font-size:16px; font-weight:800; text-transform:uppercase;">{{ $company['name'] }}</div>
                    <div style="font-size:10px; margin-top:2px;">{{ $branchLine }}</div>
                    <div style="font-size:11px; font-weight:700; margin-top:2px;">MAIN CHALLAN</div>
                </div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:8px; padding:8px 0; font-size:10.5px;">
                <div>
                    <div><strong>Main Challan No:</strong> {{ $mainChallanNo }}</div>
                    <div><strong>Date:</strong> {{ $date }}</div>
                </div>
                <div>
                    <div><strong>Truck No:</strong> {{ $truckNo }}</div>
                    <div><strong>Driver:</strong> {{ $driver }}</div>
                </div>
                <div>
                    <div><strong>From:</strong> {{ $from }}</div>
                    <div><strong>To:</strong> {{ $to }}</div>
                </div>
            </div>

            <table style="width:100%; border-collapse:collapse; font-size:9.5px; margin-top:2px;">
                <thead>
                    <tr style="background:#f8fafc;">
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:left;">S.N.</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:left;">Challan No.</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:left;">To Station</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Nugs</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Weight</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Paid Frt</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">To Pay Frt</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Lab/Cro</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Kat/HD</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Balance Freight</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lines as $row)
                        <tr>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['sn'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['challan_no'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['to_station'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['nugs'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['weight'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['paid_frt'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['to_pay_frt'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['lab_cro'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['kat_hd'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['balance_freight'] }}</td>
                        </tr>
                    @endforeach
                    <tr style="font-weight:700;">
                        <td colspan="3" style="border:1px solid #334155; padding:4px 5px;">Total :-</td>
                        <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $totalPackages }}</td>
                        <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $totalWeight }}</td>
                        <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $totalPaidFrt }}</td>
                        <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $totalToPayFrt }}</td>
                        <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $totalLabCro }}</td>
                        <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $totalKatHd }}</td>
                        <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $totalBalance }}</td>
                    </tr>
                </tbody>
            </table>

            <div style="display:grid; grid-template-columns:1fr 1fr; border:1px solid #334155; margin-top:10px; font-size:10px;">
                <div style="border-right:1px solid #334155; padding:6px 8px; line-height:1.65;">
                    <div style="display:flex; justify-content:space-between;"><strong>Total Booking Freight</strong><span>{{ $totalBookingFreight }}</span></div>
                    <div style="display:flex; justify-content:space-between;"><strong>Total Crossing Freight</strong><span>{{ $totalCrossingFreight }}</span></div>
                    <div style="display:flex; justify-content:space-between; font-weight:700;"><span>Total</span><span>{{ $leftTotal }}</span></div>
                    <div style="display:flex; justify-content:space-between;"><strong>GST Tax</strong><span>{{ $gstTax }}</span></div>
                    <div style="display:flex; justify-content:space-between;"><strong>Cash Paid(Cartage/Dalali/PF)</strong><span>{{ $cartage }}</span></div>
                    <div style="display:flex; justify-content:space-between;"><strong>Paid Bilty</strong><span>{{ $paidBilty }}</span></div>
                </div>
                <div style="padding:6px 8px; line-height:1.65;">
                    <div style="display:flex; justify-content:space-between;"><strong>Labour</strong><span>{{ $labour }}</span></div>
                    <div style="display:flex; justify-content:space-between;"><strong>Kat</strong><span>{{ $kat }}</span></div>
                    <div style="display:flex; justify-content:space-between;"><strong>Home Delivery</strong><span>{{ $homeDelivery }}</span></div>
                    <div style="display:flex; justify-content:space-between;"><strong>Truck Freight</strong><span>{{ $truckFreight }}</span></div>
                    <div style="display:flex; justify-content:space-between; font-weight:700;"><span>Total</span><span>{{ $rightTotal }}</span></div>
                    <div style="display:flex; justify-content:space-between;"><strong>Cash Receive</strong><span>{{ $cashReceive }}</span></div>
                    <div style="display:flex; justify-content:space-between;"><strong>Cash Paid</strong><span>{{ $cashPaid }}</span></div>
                </div>
            </div>

            <div style="margin-top:8px; font-size:10px; line-height:1.5;">
                <div><strong>Total Amount (Rs.) :-</strong> {{ $netAmount }}</div>
                <div><strong>Remark :-</strong> {{ $remark }}</div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:20px; margin-top:34px; text-align:center; font-size:9.5px; font-weight:600;">
                <div><div style="border-top:1px solid #334155; padding-top:3px;">Signature of Driver or Truck Owner</div></div>
                <div><div style="border-top:1px solid #334155; padding-top:3px;">Loaded By</div></div>
                <div><div style="border-top:1px solid #334155; padding-top:3px;">Prepared By:{{ $preparedBy !== '' ? ' '.$preparedBy : '' }}</div></div>
            </div>
        </div>
        <div style="text-align:right; font-size:8px; color:#64748b; margin-top:2px;">Digitally Managed by TruckBill (www.truckbill.in)</div>
    </div>
</div>
@endsection
