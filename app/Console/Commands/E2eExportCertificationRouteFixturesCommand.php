<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\E2e\CertificationRouteFixtureResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

#[Signature('e2e:export-certification-route-fixtures')]
#[Description('Export resolved dynamic route fixtures for global UX Playwright sweeps (local demo only)')]
class E2eExportCertificationRouteFixturesCommand extends Command
{
    private const INVENTORY_RELATIVE = 'tests/e2e/certification/global-ux/route-inventory.json';

    private const OUTPUT_RELATIVE = 'storage/app/e2e/certification-route-fixtures.json';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Refused: e2e:export-certification-route-fixtures must not run in production.');

            return self::FAILURE;
        }

        $this->useDevelopmentDatabaseForE2eWhenConfigured();

        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->error('Database connection failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $databaseName = (string) DB::connection()->getDatabaseName();
        if (
            in_array($databaseName, ['nexus_test', 'nexus_mysql_test'], true)
            && ! config('local_demo.e2e.force_test_database', false)
        ) {
            $this->error(
                "Refused: certification route fixtures must not use the PHPUnit database ({$databaseName}).",
            );

            return self::FAILURE;
        }

        $inventoryPath = base_path(self::INVENTORY_RELATIVE);
        if (! File::isFile($inventoryPath)) {
            $this->error('Missing '.self::INVENTORY_RELATIVE.' — run generate-route-inventory.mjs first.');

            return self::FAILURE;
        }

        /** @var array{routes: list<array<string, mixed>>} $inventory */
        $inventory = json_decode(File::get($inventoryPath), true, 512, JSON_THROW_ON_ERROR);

        $resolver = CertificationRouteFixtureResolver::forDemoAlpha();
        if ($resolver === null) {
            $this->error('Demo Logistics Alpha not found — seed LocalDemoWorkspaceSeeder first.');

            return self::FAILURE;
        }

        $normalizedRoutes = [];
        foreach ($inventory['routes'] as $route) {
            if (! is_string($route['path'] ?? null) || ! is_string($route['uri'] ?? null)) {
                continue;
            }

            $normalizedRoutes[] = [
                'path' => $route['path'],
                'uri' => $route['uri'],
                'name' => isset($route['name']) && is_string($route['name']) ? $route['name'] : null,
                'module' => is_string($route['module'] ?? null) ? $route['module'] : 'branch',
                'sweepTier' => is_string($route['sweepTier'] ?? null) ? $route['sweepTier'] : '',
            ];
        }

        $entries = $resolver->resolveDynamicRoutes($normalizedRoutes);

        $counts = [
            'resolved' => 0,
            'blocked' => 0,
            'not-applicable' => 0,
        ];
        foreach ($entries as $entry) {
            $counts[$entry['resolution']]++;
        }

        $payload = [
            'generatedAt' => now()->toIso8601String(),
            'inventoryPath' => self::INVENTORY_RELATIVE,
            'dynamicRouteCount' => count($entries),
            'counts' => $counts,
            'entries' => $entries,
        ];

        $outputPath = base_path(self::OUTPUT_RELATIVE);
        File::ensureDirectoryExists(dirname($outputPath));
        File::put($outputPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $this->info('Certification route fixtures exported.');
        $this->line('  path: '.self::OUTPUT_RELATIVE);
        $this->line('  resolved: '.$counts['resolved'].' / blocked: '.$counts['blocked'].' / not-applicable: '.$counts['not-applicable']);

        return self::SUCCESS;
    }

    private function useDevelopmentDatabaseForE2eWhenConfigured(): void
    {
        $e2eConnection = trim((string) config('local_demo.e2e.connection', ''));

        if ($e2eConnection !== '') {
            config(['database.default' => $e2eConnection]);
        }

        $connection = (string) config('database.default');
        $devDatabase = trim((string) config('local_demo.e2e.dev_database', ''));

        if ($devDatabase !== '') {
            config([
                "database.connections.{$connection}.database" => $devDatabase,
            ]);
        }

        DB::purge($connection);
    }
}
