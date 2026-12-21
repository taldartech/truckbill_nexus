<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

use SimpleXMLElement;

/**
 * Parses the TGSARATHI/01 XML payload nested in the ULIP JSON envelope.
 */
final class TgsarathiXml
{
    /**
     * @return array{not_found: bool, data: array<string, string>}|null
     */
    public static function parse(mixed $xml): ?array
    {
        if (! is_string($xml)) {
            return null;
        }

        $xml = trim($xml);
        if ($xml === '' || ! str_contains($xml, '<NewDataSet')) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $document instanceof SimpleXMLElement) {
            return null;
        }

        $isError = strtoupper(self::childText($document->errors ?? null, 'isError') ?? '');
        $errorMessage = strtolower(self::childText($document->errors ?? null, 'errorMessage') ?? '');
        $data = self::dataFields($document->data ?? null);
        $dlNumber = $data['DLNumber'] ?? '';

        $notFound = $isError === 'Y' || str_contains($errorMessage, 'no data found');

        if (! $notFound && $dlNumber === '') {
            return null;
        }

        return [
            'not_found' => $notFound,
            'data' => $data,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function dataFields(mixed $data): array
    {
        if (! $data instanceof SimpleXMLElement) {
            return [];
        }

        $fields = [];
        foreach ($data->children() as $child) {
            $fields[$child->getName()] = trim((string) $child);
        }

        return $fields;
    }

    private static function childText(mixed $parent, string $name): ?string
    {
        if (! $parent instanceof SimpleXMLElement || ! isset($parent->{$name})) {
            return null;
        }

        $text = trim((string) $parent->{$name});

        return $text === '' ? null : $text;
    }
}
