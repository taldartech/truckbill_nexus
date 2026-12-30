<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp;

use App\Domains\WhatsApp\Enums\WhatsAppMessagePurpose;
use App\Domains\WhatsApp\Exceptions\WhatsAppApiException;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Models\WhatsAppTemplateMapping;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Keeps the local copy of Meta's templates, maps them to application messages
 * and fills in their parameters.
 */
final class WhatsAppTemplateService
{
    public const DEFAULT_LANGUAGE = 'en';

    private const STATIC_BUTTON_TYPES = ['QUICK_REPLY', 'URL', 'PHONE_NUMBER'];

    private const MAX_VALUE_LENGTH = 250;

    public function __construct(
        private readonly WhatsAppService $whatsApp = new WhatsAppService,
        private readonly WhatsAppAccountResolver $accounts = new WhatsAppAccountResolver,
    ) {}

    /**
     * @return int Number of templates received from Meta
     */
    public function synchronize(): int
    {
        $account = $this->accounts->platform()
            ?? throw WhatsAppApiException::unavailable('WhatsApp credentials are not configured.');
        $remoteTemplates = $this->whatsApp->messageTemplates($account);

        return DB::transaction(function () use ($account, $remoteTemplates): int {
            $syncedIds = [];

            foreach ($remoteTemplates as $remote) {
                $name = (string) ($remote['name'] ?? '');
                $language = (string) ($remote['language'] ?? '');
                if ($name === '' || $language === '') {
                    continue;
                }

                $components = array_values(array_filter((array) ($remote['components'] ?? []), 'is_array'));
                $reason = (string) ($remote['rejected_reason'] ?? '');
                $template = WhatsAppTemplate::query()->firstOrNew([
                    'business_account_id' => $account->businessAccountId,
                    'name' => $name,
                    'language' => $language,
                ]);
                $template->fill([
                    'meta_template_id' => isset($remote['id']) ? (string) $remote['id'] : null,
                    'category' => strtoupper((string) ($remote['category'] ?? 'UNKNOWN')),
                    'status' => strtoupper((string) ($remote['status'] ?? 'UNKNOWN')),
                    'parameter_format' => strtoupper((string) ($remote['parameter_format'] ?? 'POSITIONAL')),
                    'header_format' => $this->headerFormat($components),
                    'body_text' => (string) ($this->component($components, 'BODY')['text'] ?? ''),
                    'components' => $components,
                    'rejection_reason' => $reason !== '' && $reason !== 'NONE' ? mb_substr($reason, 0, 512) : null,
                    'synced_at' => now(),
                ]);
                if ($template->isDirty('status')) {
                    $template->status_changed_at = now();
                }
                $template->save();
                $syncedIds[] = $template->id;
            }

            WhatsAppTemplate::query()
                ->where('business_account_id', $account->businessAccountId)
                ->whereNotIn('id', $syncedIds)
                ->where('status', '!=', 'DELETED')
                ->update(['status' => 'DELETED', 'status_changed_at' => now(), 'updated_at' => now()]);

            return count($syncedIds);
        });
    }

    public function assign(WhatsAppMessagePurpose $purpose, WhatsAppTemplate $template, User $actor): WhatsAppTemplateMapping
    {
        $problem = $this->problemFor($purpose, $template);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }

        return WhatsAppTemplateMapping::query()->updateOrCreate(
            ['purpose' => $purpose, 'language' => $template->language],
            [
                'whatsapp_template_id' => $template->id,
                'is_active' => true,
                'updated_by_user_id' => $actor->id,
            ],
        );
    }

    /**
     * The usable template for a message, in the requested language or English.
     */
    public function resolve(WhatsAppMessagePurpose $purpose, string $language = self::DEFAULT_LANGUAGE): ?WhatsAppTemplate
    {
        $usable = WhatsAppTemplateMapping::query()
            ->with('template')
            ->where('purpose', $purpose)
            ->where('is_active', true)
            ->orderBy('language')
            ->get()
            ->map(fn (WhatsAppTemplateMapping $mapping): WhatsAppTemplate => $mapping->template)
            ->filter(fn (WhatsAppTemplate $template): bool => $this->problemFor($purpose, $template) === null);

        foreach (array_unique([$language, self::DEFAULT_LANGUAGE]) as $candidate) {
            $match = $usable->first(
                static fn (WhatsAppTemplate $template): bool => $template->language === $candidate
                    || str_starts_with($template->language, $candidate.'_'),
            );
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Messages that currently have a usable template in any language.
     *
     * @return list<WhatsAppMessagePurpose>
     */
    public function readyPurposes(): array
    {
        $ready = WhatsAppTemplateMapping::query()
            ->with('template')
            ->where('is_active', true)
            ->get()
            ->filter(fn (WhatsAppTemplateMapping $mapping): bool => $this->problemFor($mapping->purpose, $mapping->template) === null)
            ->map(fn (WhatsAppTemplateMapping $mapping): WhatsAppMessagePurpose => $mapping->purpose)
            ->unique()
            ->all();

        return array_values($ready);
    }

    /**
     * Why a template cannot carry this message, or null when it can.
     */
    public function problemFor(WhatsAppMessagePurpose $purpose, WhatsAppTemplate $template): ?string
    {
        if ($template->business_account_id !== trim((string) config('whatsapp.business_account_id'))) {
            return 'This template belongs to a different WhatsApp Business Account.';
        }
        if ($template->status !== 'APPROVED') {
            return 'Meta has not approved this template.';
        }
        if (! $template->isSendable()) {
            return 'Only templates in the Utility category can carry transactional messages.';
        }
        if ($purpose->requiresDocument() && ! $template->requiresDocument()) {
            return 'This message needs a template with a document header.';
        }
        if (! $purpose->requiresDocument() && ! in_array($template->header_format, [null, 'TEXT'], true)) {
            return 'This message has no attachment, so the template cannot have a media header.';
        }
        if (str_contains((string) ($this->component($template->components, 'HEADER')['text'] ?? ''), '{{')) {
            return 'Header variables are not supported.';
        }

        foreach ((array) ($this->component($template->components, 'BUTTONS')['buttons'] ?? []) as $button) {
            $type = is_array($button) ? strtoupper((string) ($button['type'] ?? '')) : '';
            if (! in_array($type, self::STATIC_BUTTON_TYPES, true) || str_contains((string) ($button['url'] ?? ''), '{{')) {
                return 'Templates with dynamic buttons are not supported.';
            }
        }

        $used = $this->usedVariables($purpose, $template);
        if ($used === null) {
            return 'The template uses variables that this message does not provide. Available: '.implode(', ', $purpose->variables()).'.';
        }
        if ($purpose->isForCompanyContacts() && ! in_array('company_name', $used, true)) {
            return 'The template must name the transport company using company_name.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function preview(WhatsAppMessagePurpose $purpose, WhatsAppTemplate $template, array $values): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*(\w+)\s*\}\}/',
            fn (array $match): string => $this->cleanValue($values[$this->variableFor($purpose, $match[1])] ?? null),
            $template->body_text,
        );
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array{id: string, filename: string}|null  $document
     * @return list<array<string, mixed>>
     */
    public function components(WhatsAppMessagePurpose $purpose, WhatsAppTemplate $template, array $values, ?array $document): array
    {
        $components = [];

        if ($document !== null) {
            $components[] = [
                'type' => 'header',
                'parameters' => [['type' => 'document', 'document' => $document]],
            ];
        }

        $parameters = [];
        foreach ($this->usedVariables($purpose, $template) ?? [] as $variable) {
            $parameter = ['type' => 'text', 'text' => $this->cleanValue($values[$variable] ?? null)];
            if ($template->parameter_format === 'NAMED') {
                $parameter['parameter_name'] = $variable;
            }
            $parameters[] = $parameter;
        }

        if ($parameters !== []) {
            $components[] = ['type' => 'body', 'parameters' => $parameters];
        }

        return $components;
    }

    /**
     * Variables in the order Meta expects them, or null when one is not available.
     *
     * @return list<string>|null
     */
    private function usedVariables(WhatsAppMessagePurpose $purpose, WhatsAppTemplate $template): ?array
    {
        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $template->body_text, $matches);
        $placeholders = array_values(array_unique($matches[1]));
        if ($template->parameter_format !== 'NAMED') {
            sort($placeholders, SORT_NUMERIC);
        }

        $variables = [];
        foreach ($placeholders as $placeholder) {
            $variable = $this->variableFor($purpose, $placeholder);
            if ($variable === null) {
                return null;
            }
            $variables[] = $variable;
        }

        return $variables;
    }

    private function variableFor(WhatsAppMessagePurpose $purpose, string $placeholder): ?string
    {
        if (ctype_digit($placeholder)) {
            return $purpose->variables()[(int) $placeholder - 1] ?? null;
        }

        return in_array($placeholder, $purpose->variables(), true) ? $placeholder : null;
    }

    /**
     * Meta rejects empty parameters, line breaks and long runs of spaces.
     */
    private function cleanValue(mixed $value): string
    {
        $text = is_scalar($value) ? trim((string) preg_replace('/\s+/u', ' ', (string) $value)) : '';

        return $text !== '' ? mb_substr($text, 0, self::MAX_VALUE_LENGTH) : '-';
    }

    /**
     * @param  list<array<string, mixed>>  $components
     */
    private function headerFormat(array $components): ?string
    {
        $header = $this->component($components, 'HEADER');

        return $header !== [] ? strtoupper((string) ($header['format'] ?? 'TEXT')) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $components
     * @return array<string, mixed>
     */
    private function component(array $components, string $type): array
    {
        foreach ($components as $component) {
            if (strtoupper((string) ($component['type'] ?? '')) === $type) {
                return $component;
            }
        }

        return [];
    }
}
