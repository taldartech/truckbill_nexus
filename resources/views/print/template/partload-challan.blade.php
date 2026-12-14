@extends('print.template.layout')

@section('content')
@php
    $c = $challanData ?? null;
    $isReal = $c !== null;
    $branchLine = $isReal ? ($c['branch_line'] ?: ($company['address'].($company['mobile'] ? ', Phone: '.$company['mobile'] : ''))) : ($company['address'].($company['mobile'] ? ', Phone: '.$company['mobile'] : ''));
    $challanNo = $isReal ? $c['challan_no'] : '1';
    $date = $isReal ? $c['date'] : '09-Dec-2026';
    $truckNo = $isReal ? $c['truck_no'] : 'MH12AB4567';
    $driver = $isReal ? $c['driver'] : 'Ramesh Kumar';
    $from = $isReal ? $c['from'] : 'Mumbai';
    $to = $isReal ? $c['to'] : 'Pune';
    $lines = $isReal ? $c['lines'] : [
        ['sn' => 1, 'gr_no' => 'LR-2026-0042', 'pvt_marka' => '—', 'nugs' => '20', 'item_name' => 'Industrial Machinery Parts', 'to_station' => 'Pune', 'consignee_name' => 'Horizon Logistics Hub', 'weight' => '10000 KG', 'freight' => '₹18,500.00'],
    ];
    $totalPackages = $isReal ? $c['total_packages'] : '20';
    $totalWeight = $isReal ? $c['total_weight'] : '10000 KG';
    $totalBookingFreight = $isReal ? $c['total_booking_freight'] : '₹18,500.00';
    $totalCrossingFreight = $isReal ? $c['total_crossing_freight'] : '₹0.00';
    $leftTotal = $isReal ? $c['left_total'] : '₹18,500.00';
    $gstTax = $isReal ? $c['gst_tax'] : '₹0.00';
    $cartage = $isReal ? $c['cartage_dalali_pf'] : '₹0.00';
    $paidBilty = $isReal ? $c['paid_bilty'] : '₹0.00';
    $labour = $isReal ? $c['labour'] : '₹0.00';
    $kat = $isReal ? $c['kat'] : '₹0.00';
    $homeDelivery = $isReal ? $c['home_delivery'] : '₹0.00';
    $truckFreight = $isReal ? $c['truck_freight'] : '₹0.00';
    $rightTotal = $isReal ? $c['right_total'] : '₹0.00';
    $cashReceive = $isReal ? $c['cash_receive'] : '₹0.00';
    $cashPaid = $isReal ? $c['cash_paid'] : '₹0.00';
    $netAmount = $isReal ? $c['net_amount'] : '0.00 Dr To Apex Transport';
    $deliveryAt = $isReal ? $c['delivery_at'] : 'Pune';
    $remark = $isReal ? $c['remark'] : '—';
    $preparedBy = $isReal ? $c['prepared_by'] : 'Admin';
    if (! ($with_freight ?? true)) {
        foreach ($lines as $lineIndex => $line) {
            $lines[$lineIndex]['freight'] = '—';
        }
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
                    <div style="font-size:11px; font-weight:700; margin-top:2px;">CHALLAN</div>
                </div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:8px; padding:8px 0; font-size:10.5px;">
                <div>
                    <div><strong>Challan No:</strong> {{ $challanNo }}</div>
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
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:left;">GR/Bilty No.</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:left;">Pvt. Marka</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Nugs</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:left;">Item Name</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:left;">To Station</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:left;">Consignee Name</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Weight</th>
                        <th style="border:1px solid #334155; padding:4px 5px; text-align:right;">Freight</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lines as $row)
                        <tr>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['sn'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['gr_no'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['pvt_marka'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['nugs'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['item_name'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['to_station'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px;">{{ $row['consignee_name'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['weight'] }}</td>
                            <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $row['freight'] }}</td>
                        </tr>
                    @endforeach
                    <tr style="font-weight:700;">
                        <td colspan="3" style="border:1px solid #334155; padding:4px 5px;">Total :-</td>
                        <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $totalPackages }}</td>
                        <td colspan="3" style="border:1px solid #334155; padding:4px 5px;"></td>
                        <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $totalWeight }}</td>
                        <td style="border:1px solid #334155; padding:4px 5px; text-align:right;">{{ $totalBookingFreight }}</td>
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
                <div><strong>Delivery At:-</strong> {{ $deliveryAt }}</div>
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
