<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\Concerns;

use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateRegistry;
use App\Domains\Print\PrintTemplateResolver;
use App\Models\Branch;
use App\Models\Company;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

trait ResolvesBranchPrintTemplate
{
    /**
     * @return array{
     *     document_type: string,
     *     template_key: string,
     *     template_name: string,
     *     inertia_page: string,
     *     layout_variant: string|null,
     *     resolution: string
     * }
     */
    protected function resolvedPrintTemplate(
        Company $company,
        Branch $branch,
        PrintDocumentType $documentType,
        ?string $systemDefaultKey = null,
    ): array {
        return app(PrintTemplateResolver::class)->resolve($company, $branch, $documentType, $systemDefaultKey);
    }

    /**
     * Optional `?preview_template=` forces a registered layout for certification/preview only.
     * Does not persist company defaults; unknown keys are ignored.
     *
     * @return array{
     *     document_type: string,
     *     template_key: string,
     *     template_name: string,
     *     inertia_page: string,
     *     layout_variant: string|null,
     *     resolution: string
     * }
     */
    protected function resolvedPrintTemplateForRequest(
        Request $request,
        Company $company,
        Branch $branch,
        PrintDocumentType $documentType,
        ?string $systemDefaultKey = null,
    ): array {
        $previewKey = trim($request->string('preview_template')->toString());
        if ($previewKey === '') {
            $previewKey = trim($request->string('template')->toString());
        }

        if ($previewKey !== '') {
            $definition = app(PrintTemplateRegistry::class)->templateDefinition(
                $documentType->value,
                $previewKey,
            );
            if ($definition !== null) {
                return [
                    'document_type' => $documentType->value,
                    'template_key' => $definition['key'],
                    'template_name' => $definition['name'],
                    'inertia_page' => $definition['inertia_page'],
                    'layout_variant' => $definition['layout_variant'],
                    'resolution' => 'preview_override',
                ];
            }
        }

        return $this->resolvedPrintTemplate($company, $branch, $documentType, $systemDefaultKey);
    }

    /**
     * @param  array<string, mixed>  $props
     */
    protected function renderPrintPage(
        string $fallbackPage,
        Company $company,
        Branch $branch,
        PrintDocumentType $documentType,
        array $props,
        ?string $systemDefaultKey = null,
        bool $preserveFallbackPage = false,
    ): Response {
        $printTemplate = $this->resolvedPrintTemplateForRequest(
            request(),
            $company,
            $branch,
            $documentType,
            $systemDefaultKey,
        );
        $page = $preserveFallbackPage
            ? $fallbackPage
            : ($printTemplate['inertia_page'] !== '' ? $printTemplate['inertia_page'] : $fallbackPage);

        return Inertia::render($page, [
            ...$props,
            'printTemplate' => $printTemplate,
        ]);
    }
}
