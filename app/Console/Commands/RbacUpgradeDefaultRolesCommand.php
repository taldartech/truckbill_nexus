<?php

namespace App\Console\Commands;

use App\Domains\Rbac\DefaultRoleUpgradeService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('rbac:upgrade-default-roles {--apply : Grant missing defaults only to roles that still match the legacy baseline}')]
#[Description('Report or apply default-role permission upgrades without changing customized roles')]
class RbacUpgradeDefaultRolesCommand extends Command
{
    public function handle(DefaultRoleUpgradeService $upgrades): int
    {
        $report = $upgrades->inspect();

        $this->table(
            ['Domain', 'Role', 'Status', 'Missing', 'Unexpected'],
            array_map(static fn (array $row): array => [
                $row['domain'],
                $row['slug'],
                $row['status'],
                (string) count($row['missing']),
                (string) count($row['unexpected']),
            ], $report),
        );

        foreach ($report as $row) {
            if ($row['status'] === 'customized') {
                $this->warn($row['slug'].' differs from both the legacy baseline and the current default matrix. Review before granting: '.implode(', ', $row['missing']));
            }
        }

        if (! $this->option('apply')) {
            $this->info('Dry run only. Re-run with --apply to upgrade roles that still match the legacy baseline.');

            return self::SUCCESS;
        }

        $result = $upgrades->applyLegacyBaselineUpgrades();
        $this->info('Upgraded: '.($result['applied'] === [] ? 'none' : implode(', ', $result['applied'])));
        $this->info('Left unchanged: '.count($result['skipped']).' role(s).');

        return self::SUCCESS;
    }
}
