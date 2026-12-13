<?php

declare(strict_types=1);

namespace App\Domains\Print\Pdf;

use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Renders trusted, locally generated HTML to PDF with headless Chrome.
 * Returns null when Chrome is unavailable so callers can use UnifiedPdfRenderer.
 */
final class HeadlessChromePdfRenderer
{
    private const TIMEOUT_SECONDS = 20;

    public function renderHtml(string $html): ?string
    {
        if ($this->skippedDuringTests()) {
            return null;
        }

        $chrome = $this->chromeBinary();
        if ($chrome === null) {
            return null;
        }

        $token = (string) Str::uuid();
        $workDir = sys_get_temp_dir().'/truckbill-print-'.$token;
        if (! @mkdir($workDir, 0700, true) && ! is_dir($workDir)) {
            return null;
        }

        $htmlPath = $workDir.'/document.html';
        $pdfPath = $workDir.'/document.pdf';
        $profileDir = $workDir.'/profile';

        try {
            if (@file_put_contents($htmlPath, $html) === false) {
                return null;
            }

            $process = new Process([
                $chrome,
                '--headless=new',
                '--disable-gpu',
                '--disable-extensions',
                '--disable-background-networking',
                '--disable-sync',
                '--no-first-run',
                '--no-default-browser-check',
                '--disable-dev-shm-usage',
                '--user-data-dir='.$profileDir,
                '--print-to-pdf='.$pdfPath,
                '--no-pdf-header-footer',
                'file://'.$htmlPath,
            ]);
            $process->setTimeout(self::TIMEOUT_SECONDS);
            $process->run();

            if (! $process->isSuccessful() || ! is_file($pdfPath)) {
                return null;
            }

            $bytes = @file_get_contents($pdfPath);

            return is_string($bytes) && str_starts_with($bytes, '%PDF') ? $bytes : null;
        } finally {
            $this->deleteTree($workDir);
        }
    }

    private function skippedDuringTests(): bool
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return false;
        }

        return app()->environment('testing')
            && ! filter_var((string) (getenv('PRINT_CHROME_IN_TESTS') ?: '0'), FILTER_VALIDATE_BOOL);
    }

    private function chromeBinary(): ?string
    {
        $candidates = array_filter([
            getenv('PRINT_CHROME_BINARY') ?: null,
            '/usr/bin/google-chrome',
            '/usr/bin/google-chrome-stable',
            '/usr/bin/chromium',
            '/usr/bin/chromium-browser',
            '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        ]);

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || ! is_executable($candidate)) {
                continue;
            }

            $real = realpath($candidate);
            if ($real === false || ! $this->isAllowlistedBinary($real)) {
                continue;
            }

            return $real;
        }

        return null;
    }

    private function isAllowlistedBinary(string $path): bool
    {
        $prefixes = [
            '/usr/bin/',
            '/usr/lib/',
            '/opt/',
            '/Applications/Google Chrome.app/',
            '/Applications/Chromium.app/',
        ];

        foreach ($prefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function deleteTree(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $items = scandir($directory);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory.'/'.$item;
            if (is_dir($path)) {
                $this->deleteTree($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
