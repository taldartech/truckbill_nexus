<?php

declare(strict_types=1);

namespace App\Domains\Print\Pdf;

use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

final class HeadlessChromePdfRenderer
{
    public function renderHtml(string $html): ?string
    {
        $chrome = '/usr/bin/google-chrome';
        if (! is_executable($chrome)) {
            return null;
        }

        $token = (string) Str::uuid();
        $tmpDir = sys_get_temp_dir();
        $htmlPath = $tmpDir.'/print-'.$token.'.html';
        $pdfPath = $tmpDir.'/print-'.$token.'.pdf';

        try {
            if (@file_put_contents($htmlPath, $html) === false) {
                return null;
            }

            $process = new Process([
                $chrome,
                '--headless',
                '--disable-gpu',
                '--no-sandbox',
                '--print-to-pdf='.$pdfPath,
                '--print-to-pdf-no-header',
                $htmlPath,
            ]);
            $process->setTimeout(25);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($pdfPath)) {
                return null;
            }

            $bytes = @file_get_contents($pdfPath);

            return is_string($bytes) && $bytes !== '' ? $bytes : null;
        } finally {
            @unlink($htmlPath);
            @unlink($pdfPath);
        }
    }
}
