<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Extracts text from generated PDFs for layout assertions.
 *
 * Extraction must fail loudly when pypdf is missing. Swallowing that error
 * makes CI report a missing invoice number instead of the real cause.
 */
final class PdfTextExtractor
{
    public static function extract(string $pdfBytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tb-invoice-pdf-');
        if ($path === false) {
            throw new RuntimeException('Unable to allocate a temporary PDF path.');
        }

        try {
            if (file_put_contents($path, $pdfBytes) === false) {
                throw new RuntimeException('Unable to write the generated PDF for text extraction.');
            }

            $script = <<<'PY'
from pypdf import PdfReader
import sys
reader = PdfReader(sys.argv[1])
print("\n".join((page.extract_text() or "") for page in reader.pages))
PY;

            $output = [];
            $exitCode = 0;
            exec(
                'python3 -c '.escapeshellarg($script).' '.escapeshellarg($path).' 2>&1',
                $output,
                $exitCode,
            );

            $text = implode("\n", $output);
            if ($exitCode !== 0 || trim($text) === '') {
                throw new RuntimeException(
                    'PDF text extraction failed. Install the pypdf package for python3. '.$text,
                );
            }

            return $text;
        } finally {
            @unlink($path);
        }
    }
}
