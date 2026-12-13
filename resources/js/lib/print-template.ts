export type PrintTemplateProps = {
    document_type: string;
    template_key: string;
    template_name: string;
    inertia_page: string;
    layout_variant: string | null;
    paper_size?: string;
    orientation?: string;
    supports_freight_visibility?: boolean;
    any_copy_allows_freight?: boolean;
    enabled_copies?: Array<{
        key: string;
        label: string;
        mandatory: boolean;
        enabled: boolean;
        show_freight: boolean;
    }>;
    copy_count?: number;
    resolution: string;
    options?: {
        show_invocation?: boolean;
        show_logo_watermark?: boolean;
        show_company_logo?: boolean;
    };
};

export function printLayoutClass(
    printTemplate?: PrintTemplateProps | null,
): string {
    const variant = printTemplate?.layout_variant;
    if (!variant) {
        return '';
    }

    return `print-layout-${variant}`;
}

export function isLegacyPartloadLayout(
    printTemplate?: PrintTemplateProps | null,
): boolean {
    if (!printTemplate) {
        return false;
    }

    if (printTemplate.layout_variant === 'legacy_partload') {
        return true;
    }

    return (
        printTemplate.layout_variant === null &&
        printTemplate.template_key === 'partload'
    );
}

export function withLegacyPartloadLayoutVariant(
    printTemplate?: PrintTemplateProps,
): PrintTemplateProps | undefined {
    if (!printTemplate) {
        return undefined;
    }

    if (printTemplate.layout_variant !== null) {
        return printTemplate;
    }

    if (printTemplate.template_key !== 'partload') {
        return printTemplate;
    }

    return {
        ...printTemplate,
        layout_variant: 'legacy_partload',
    };
}

export function supportsMultiCopyPerPage(
    printTemplate?: PrintTemplateProps | null,
    copyCount = 0,
): boolean {
    if (!printTemplate || copyCount <= 1) {
        return false;
    }

    const paperSize = (printTemplate.paper_size ?? 'A4').toUpperCase();
    const orientation = (
        printTemplate.orientation ?? 'portrait'
    ).toLowerCase();
    const variant = printTemplate.layout_variant ?? printTemplate.template_key;

    const compactTwoUpTemplates = new Set([
        'broker_classic',
        'partload',
        'legacy_partload',
        'partload_bilingual',
    ]);

    if (!compactTwoUpTemplates.has(variant)) {
        return false;
    }

    return paperSize === 'A4' && orientation === 'portrait';
}

export function printLayoutDataAttributes(
    printTemplate?: PrintTemplateProps | null,
): Record<string, string> {
    if (!printTemplate) {
        return {};
    }

    return {
        'data-print-document': printTemplate.document_type,
        'data-print-template': printTemplate.template_key,
        'data-print-resolution': printTemplate.resolution,
        ...(printTemplate.paper_size
            ? { 'data-print-paper': printTemplate.paper_size }
            : {}),
        ...(printTemplate.orientation
            ? { 'data-print-orientation': printTemplate.orientation }
            : {}),
        ...(printTemplate.layout_variant
            ? { 'data-print-variant': printTemplate.layout_variant }
            : {}),
    };
}
