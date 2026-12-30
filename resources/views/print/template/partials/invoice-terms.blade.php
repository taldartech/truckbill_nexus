@php
    $terms = $invoiceTerms ?? ($standardInvoice['invoice_terms'] ?? ($document['invoice_terms'] ?? null));
    $terms = is_string($terms) ? trim($terms) : '';
@endphp
@if ($terms !== '')
    <div style="margin-top:8px; font-size:8.5px; line-height:1.35; white-space:pre-wrap;">
        <div style="font-weight:700;">Terms &amp; Conditions</div>
        <div>{{ $terms }}</div>
    </div>
@endif
