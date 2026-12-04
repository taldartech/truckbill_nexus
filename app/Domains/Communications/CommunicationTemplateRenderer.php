<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Models\CommunicationTemplate;

/**
 * Strict, injection-safe template variable renderer.
 *
 * Replaces only explicit `{{variable_name}}` placeholders matched against
 * approved event/template variables; never executes Blade/PHP expressions
 * and escapes control syntax cleanly.
 */
final class CommunicationTemplateRenderer
{
    /**
     * @param  array<string, scalar|null>  $variables
     * @return array{
     *     subject: ?string,
     *     body: string,
     *     template_version: ?int,
     *     template_name: ?string
     * }
     */
    public function render(
        ?CommunicationTemplate $template,
        array $variables,
        ?string $fallbackSubject,
        string $fallbackBody,
    ): array {
        if ($template === null) {
            return [
                'subject' => $fallbackSubject !== null ? $this->sanitizeScalar($fallbackSubject, 255) : null,
                'body' => $this->sanitizeScalar($fallbackBody, 10000),
                'template_version' => null,
                'template_name' => null,
            ];
        }

        $approved = $this->approvedVariableSet($template->event_code, $template->variables);
        $renderedSubject = $template->subject !== null
            ? $this->interpolate($template->subject, $variables, $approved, 255)
            : ($fallbackSubject !== null ? $this->sanitizeScalar($fallbackSubject, 255) : null);

        $renderedBody = $this->interpolate($template->body, $variables, $approved, 10000);

        return [
            'subject' => $renderedSubject,
            'body' => $renderedBody,
            'template_version' => (int) $template->version,
            'template_name' => $template->name,
        ];
    }

    /**
     * Render a dry-run preview in Internal Admin without saving to DB.
     *
     * @param  array<string, scalar|null>  $sampleVariables
     * @param  list<string>  $declaredVariables
     * @return array{
     *     subject: ?string,
     *     body: string,
     *     unknown_variables: list<string>,
     *     approved_variables: list<string>
     * }
     */
    public function preview(
        string $eventCode,
        ?string $subject,
        string $body,
        array $declaredVariables = [],
        array $sampleVariables = [],
    ): array {
        $approved = $this->approvedVariableSet($eventCode, $declaredVariables);
        $tokens = $this->extractTokens(($subject ?? '')."\n".$body);
        $unknown = array_values(array_diff($tokens, $approved));

        $mergedSamples = array_merge([
            'company_name' => 'TruckBill Demo Logistics Pvt Ltd',
            'branch_name' => 'Mumbai HQ',
            'document_label' => 'INV-2026-0042',
            'lr_number' => 'LR-2026-0108',
            'invoice_number' => 'INV-2026-0042',
            'customer_name' => 'Acme Industries Ltd',
            'transporter_name' => 'Mahadev Carriers',
            'driver_name' => 'Ramesh Kumar',
            'vehicle_number' => 'MH12TR1042',
            'route' => 'Mumbai → Pune',
            'amount' => '₹12,500.00',
            'recipient_name' => 'Authorized Contact',
            'message_preview' => 'Please find your transport document attached.',
            'short_link' => 'https://app.truckbill.in/d/demo',
        ], $sampleVariables);

        return [
            'subject' => $subject !== null ? $this->interpolate($subject, $mergedSamples, $approved, 255) : null,
            'body' => $this->interpolate($body, $mergedSamples, $approved, 10000),
            'unknown_variables' => $unknown,
            'approved_variables' => $approved,
        ];
    }

    /**
     * Validate that template syntax contains no executable tags and uses only approved variables.
     *
     * @param  list<string>  $declaredVariables
     * @return list<string> validation error messages (empty when safe)
     */
    public function validateTemplateSyntax(
        string $eventCode,
        ?string $subject,
        string $body,
        array $declaredVariables = [],
    ): array {
        $errors = [];
        $combined = ($subject ?? '')."\n".$body;

        if (preg_match('/(<\?(?:php|=)?|\?>|@php|@endphp|\{!!|!!\}|<script\b)/i', $combined) === 1) {
            $errors[] = 'Executable script tags or raw Blade directives are forbidden in communication templates.';
        }

        $approved = $this->approvedVariableSet($eventCode, $declaredVariables);
        $tokens = $this->extractTokens($combined);
        $unknown = array_values(array_diff($tokens, $approved));
        if ($unknown !== []) {
            $errors[] = 'Unsupported template variables: '.implode(', ', array_map(fn (string $v): string => '{{'.$v.'}}', $unknown)).'.';
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    public function extractTokens(string $text): array
    {
        if (! preg_match_all('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', $text, $matches)) {
            return [];
        }

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param  array<string, scalar|null>  $variables
     * @param  list<string>  $approved
     */
    private function interpolate(string $templateText, array $variables, array $approved, int $maxLength): string
    {
        $replaced = preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            function (array $match) use ($variables, $approved): string {
                $key = $match[1];
                if (! in_array($key, $approved, true)) {
                    // Reject/neutralize unapproved variable interpolation so arbitrary template syntax never executes.
                    return '['.$key.']';
                }

                $raw = $variables[$key] ?? '';

                return $this->sanitizeScalar((string) $raw, 2000);
            },
            $templateText,
        );

        return mb_substr((string) ($replaced ?? $templateText), 0, $maxLength);
    }

    /**
     * @param  array<int|string, mixed>|null  $templateVariables
     * @return list<string>
     */
    private function approvedVariableSet(string $eventCode, ?array $templateVariables): array
    {
        $catalogVars = CommunicationEventCatalog::approvedVariablesFor($eventCode);
        $customVars = [];
        if (is_array($templateVariables)) {
            foreach ($templateVariables as $item) {
                if (is_string($item) && preg_match('/^[a-zA-Z0-9_]{1,64}$/', $item) === 1) {
                    $customVars[] = $item;
                }
            }
        }

        return array_values(array_unique(array_merge($catalogVars, $customVars)));
    }

    private function sanitizeScalar(string $value, int $maxLength): string
    {
        // Strip executable/control characters and prevent template re-expansion.
        $cleaned = str_replace(["\0", '{{', '}}', '<?', '?>', '@php'], ['', '{ {', '} }', '', '', ''], $value);

        return mb_substr(trim($cleaned), 0, $maxLength);
    }
}
