@php
    $brandUri = $truckbillBrandDataUri ?? \App\Domains\Print\TruckBillPrintBrand::logoDataUri();
@endphp
<div class="tb-print-brand" style="margin-top:3px; text-align:right; line-height:1;">
    @if (filled($brandUri))
        <img
            src="{{ $brandUri }}"
            alt="TruckBill"
            style="height:11px; width:auto; max-width:42px; object-fit:contain; vertical-align:middle; opacity:0.85;"
        >
    @else
        <span style="font-size:7px; font-weight:700; color:#475569;">TruckBill</span>
    @endif
</div>
