export type PrintTemplateProps = {
    document_type: string;
    template_key: string;
    template_name: string;
    inertia_page: string;
    layout_variant: string | null;
    paper_size?: string;
    orientation?: string;
    resolution: string;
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
