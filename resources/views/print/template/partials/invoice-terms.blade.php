@php
    $terms = $invoiceTerms ?? ($standardInvoice['invoice_terms'] ?? ($document['invoice_terms'] ?? null));
    $terms = is_string($terms) ? trim($terms) : '';
    $phone = $invoicePrintPhone ?? ($standardInvoice['invoice_print_phone'] ?? ($document['invoice_print_phone'] ?? null));
    $phone = is_string($phone) ? trim($phone) : '';
    $email = $invoicePrintEmail ?? ($standardInvoice['invoice_print_email'] ?? ($document['invoice_print_email'] ?? null));
    $email = is_string($email) ? trim($email) : '';
@endphp
@if ($terms !== '' || $phone !== '' || $email !== '')
    <div style="margin-top:8px; font-size:8.5px; line-height:1.35; white-space:pre-wrap;">
        @if ($terms !== '')
            <div style="font-weight:700;">Terms &amp; Conditions</div>
            <div>{{ $terms }}</div>
        @endif
        @if ($phone !== '')
            <div>Phone: {{ $phone }}</div>
        @endif
        @if ($email !== '')
            <div>Email: {{ $email }}</div>
        @endif
    </div>
@endif
