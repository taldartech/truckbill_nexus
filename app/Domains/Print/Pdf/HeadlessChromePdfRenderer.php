<?php

declare(strict_types=1);

namespace App\Domains\Print\Pdf;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Renders trusted, locally generated HTML to PDF with headless Chrome.
 * Callers that require the HTML layout must treat a null result as a hard failure.
 */
final class HeadlessChromePdfRenderer
{
    private ?string $lastFailureReason = null;

    public function lastFailureReason(): ?string
    {
        return $this->lastFailureReason;
    }

    public function renderHtml(string $html): ?string
    {
        $this->lastFailureReason = null;

        if ($this->skippedDuringTests()) {
            $this->lastFailureReason = 'Headless Chrome is disabled during automated tests.';

            return null;
        }

        $chrome = $this->chromeBinary();
        if ($chrome === null) {
            return $this->fail($this->lastFailureReason ?? 'Headless Chrome executable was not found or is not allowed.');
        }

        $token = (string) Str::uuid();
        $workDir = sys_get_temp_dir().'/truckbill-print-'.$token;
        if (! @mkdir($workDir, 0700, true) && ! is_dir($workDir)) {
            return $this->fail('Unable to create a private temporary directory for PDF rendering.');
        }

        $htmlPath = $workDir.'/document.html';
        $pdfPath = $workDir.'/document.pdf';
        $profileDir = $workDir.'/profile';
        $cacheDir = $workDir.'/cache';
        $configDir = $workDir.'/config';

        try {
            if (@file_put_contents($htmlPath, $html) === false) {
                return $this->fail('Unable to write the invoice HTML for PDF rendering.');
            }

            foreach ([$profileDir, $cacheDir, $configDir] as $directory) {
                if (! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
                    return $this->fail('Unable to create a private Chrome profile directory.');
                }
            }

            $command = [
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
            ];

            if ($this->noSandbox()) {
                $command[] = '--no-sandbox';
                $command[] = '--disable-setuid-sandbox';
            }

            $command[] = 'file://'.$htmlPath;

            $process = new Process($command, $workDir, $this->processEnvironment($workDir, $cacheDir, $configDir));
            $process->setTimeout($this->timeoutSeconds());
            $process->run();

            $bytes = is_file($pdfPath) ? @file_get_contents($pdfPath) : false;
            if (is_string($bytes) && str_starts_with($bytes, '%PDF')) {
                if (! $process->isSuccessful()) {
                    Log::warning('Headless Chrome wrote a PDF but exited non-zero.', [
                        'chrome' => $chrome,
                        'exit_code' => $process->getExitCode(),
                    ]);
                }

                return $bytes;
            }

            $detail = trim($process->getErrorOutput().' '.$process->getOutput());
            $detail = $detail === '' ? 'Chrome exited without writing a PDF.' : Str::limit($detail, 400, '…');

            return $this->fail(
                'Headless Chrome failed with exit code '.$process->getExitCode().': '.$detail,
                ['chrome' => $chrome],
            );
        } finally {
            $this->deleteTree($workDir);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function fail(string $reason, array $context = []): null
    {
        $this->lastFailureReason = $reason;
        Log::error('Headless Chrome PDF rendering failed.', array_merge($context, [
            'reason' => $reason,
        ]));

        return null;
    }

    private function skippedDuringTests(): bool
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return false;
        }

        return app()->environment('testing')
            && ! (bool) config('print.chrome_in_tests', false);
    }

    private function timeoutSeconds(): int
    {
        $timeout = (int) config('print.chrome_timeout_seconds', 45);

        return $timeout > 0 ? $timeout : 45;
    }

    private function noSandbox(): bool
    {
        return (bool) config('print.chrome_no_sandbox', PHP_OS_FAMILY !== 'Darwin');
    }

    private function chromeBinary(): ?string
    {
        $configured = config('print.chrome_binary');
        $configured = is_string($configured) ? trim($configured) : '';

        $candidates = $configured !== ''
            ? [$configured]
            : [
                '/usr/bin/google-chrome',
                '/usr/bin/google-chrome-stable',
                '/usr/bin/chromium',
                '/usr/bin/chromium-browser',
                '/usr/lib/chromium/chromium',
                '/usr/lib/chromium-browser/chromium-browser',
                '/opt/google/chrome/chrome',
                '/snap/bin/chromium',
                '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
            ];

        foreach ($candidates as $candidate) {
            if (! is_executable($candidate)) {
                continue;
            }

            $real = realpath($candidate);
            if ($real === false || ! $this->isAllowlistedBinary($real)) {
                $this->lastFailureReason = 'Headless Chrome path is not an allowlisted executable: '.$candidate;

                continue;
            }

            if ($this->isSnapBrowser($candidate, $real)) {
                $this->lastFailureReason = 'Snap Chromium cannot be used for PDF rendering by the PHP process user. Install Google Chrome or a non-snap Chromium binary.';

                continue;
            }

            return $real;
        }

        if ($configured !== '') {
            $this->lastFailureReason ??= 'Configured Headless Chrome binary is missing or not executable: '.$configured;
        } else {
            $this->lastFailureReason ??= 'Headless Chrome executable was not found in the allowlisted install paths.';
        }

        return null;
    }

    private function isSnapBrowser(string $candidate, string $real): bool
    {
        if (str_starts_with($candidate, '/snap/') || str_starts_with($real, '/snap/') || $real === '/usr/lib/snapd/snapd') {
            return true;
        }

        $size = is_readable($real) ? filesize($real) : false;
        if ($size === false || $size > 16384) {
            return false;
        }

        $head = (string) file_get_contents($real, false, null, 0, 4096);

        return str_contains($head, 'snap') && str_contains($head, 'chromium');
    }

    private function isAllowlistedBinary(string $path): bool
    {
        $prefixes = [
            '/usr/bin/',
            '/usr/lib/',
            '/opt/',
            '/snap/',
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

    /**
     * @return array<string, string>
     */
    private function processEnvironment(string $workDir, string $cacheDir, string $configDir): array
    {
        $environment = [];
        foreach (array_merge($_ENV, $_SERVER) as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $environment[$key] = $value;
            }
        }

        $home = $environment['HOME'] ?? '';
        if ($home === '' || ! is_dir($home) || ! is_writable($home)) {
            $environment['HOME'] = $workDir;
        }

        $environment['XDG_CACHE_HOME'] = $cacheDir;
        $environment['XDG_CONFIG_HOME'] = $configDir;

        return $environment;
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
