@if (($show_company_logo ?? true) && ! empty($company['logo_data_uri'] ?? null))
    <img
        src="{{ $company['logo_data_uri'] }}"
        alt="{{ $company['name'] ?? 'Company logo' }}"
        style="max-height: {{ $maxHeight ?? '42px' }}; max-width: {{ $maxWidth ?? '110px' }}; object-fit: contain; display: block;"
    >
@endif
