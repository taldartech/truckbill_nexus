<?php

namespace App\Console\Commands;

use App\Domains\Rbac\DefaultRoleUpgradeService;
use App\Domains\Rbac\Exceptions\RbacDomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('rbac:upgrade-default-roles
    {--apply : Apply approved defaults to uninitialized roles and recognized previous matrices}
    {--reset= : Reset one system default role slug to the approved matrix}')]
#[Description('Report or apply default-role permission upgrades without changing customized roles')]
class RbacUpgradeDefaultRolesCommand extends Command
{
    public function handle(DefaultRoleUpgradeService $upgrades): int
    {
        $resetSlug = $this->option('reset');
        if (is_string($resetSlug) && $resetSlug !== '') {
            return $this->handleReset($upgrades, $resetSlug);
        }

        $report = $upgrades->inspect();

        $this->table(
            ['Domain', 'Role', 'Status', 'Current', 'Expected', 'Missing', 'Unexpected'],
            array_map(static fn (array $row): array => [
                $row['domain'],
                $row['slug'],
                $row['status'],
                (string) $row['current_count'],
                (string) $row['expected_count'],
                (string) count($row['missing']),
                (string) count($row['unexpected']),
            ], $report),
        );

        $initialization = [];
        $customized = [];

        foreach ($report as $row) {
            if ($row['missing'] !== []) {
                $this->line($row['slug'].' missing: '.implode(', ', $row['missing']));
            }
            if ($row['unexpected'] !== []) {
                $this->line($row['slug'].' unexpected: '.implode(', ', $row['unexpected']));
            }
            if (in_array($row['status'], ['uninitialized', 'missing_role'], true)) {
                $initialization[] = $row['slug'];
            }
            if ($row['status'] === 'customized') {
                $customized[] = $row['slug'];
                $this->warn($row['slug'].' differs from recognized default matrices and needs review.');
            }
        }

        $this->info('Roles requiring initialization: '.($initialization === [] ? 'none' : implode(', ', $initialization)));
        $this->info('Customized roles requiring review: '.($customized === [] ? 'none' : implode(', ', $customized)));

        if (! $this->option('apply')) {
            $this->info('Dry run only. Re-run with --apply to upgrade uninitialized roles and recognized previous matrices.');

            return self::SUCCESS;
        }

        $result = $upgrades->applyApprovedUpgrades();
        $this->info('Upgraded: '.($result['applied'] === [] ? 'none' : implode(', ', $result['applied'])));
        $this->info('Left unchanged: '.count($result['skipped']).' role(s).');

        return self::SUCCESS;
    }

    private function handleReset(DefaultRoleUpgradeService $upgrades, string $slug): int
    {
        try {
            $report = collect($upgrades->inspect())->firstWhere('slug', $slug);
        } catch (RbacDomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (! is_array($report)) {
            $this->error("Unknown system default role [{$slug}].");

            return self::FAILURE;
        }

        $this->table(
            ['Domain', 'Role', 'Status', 'Current', 'Expected', 'Missing', 'Unexpected'],
            [[
                $report['domain'],
                $report['slug'],
                $report['status'],
                (string) $report['current_count'],
                (string) $report['expected_count'],
                (string) count($report['missing']),
                (string) count($report['unexpected']),
            ]],
        );

        if (! $this->option('apply')) {
            $this->info("Dry run only. Re-run with --reset={$slug} --apply to restore approved defaults for this role.");

            return self::SUCCESS;
        }

        try {
            $result = $upgrades->resetSystemRole($slug);
        } catch (RbacDomainException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info($result['changed']
            ? "Reset {$result['slug']} to {$result['current_count']} approved permissions."
            : "{$result['slug']} already matches the approved defaults.");

        return self::SUCCESS;
    }
}
