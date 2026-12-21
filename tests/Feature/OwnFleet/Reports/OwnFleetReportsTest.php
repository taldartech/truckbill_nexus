<?php

declare(strict_types=1);

namespace Tests\Feature\OwnFleet\Reports;

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\OwnFleet\Reporting\OwnFleetTripReportService;
use App\Models\User;
use Tests\TestCase;

class OwnFleetReportsTest extends TestCase
{
    public function test_available_reports_hides_profitability_when_freight_permission_is_denied(): void
    {
        $service = new OwnFleetTripReportService;

        $withFreight = array_column($service->availableReports(true), 'value');
        $withoutFreight = array_column($service->availableReports(false), 'value');

        $this->assertContains('trip_profitability', $withFreight);
        $this->assertContains('route_profitability', $withFreight);
        $this->assertNotContains('trip_profitability', $withoutFreight);
        $this->assertNotContains('route_profitability', $withoutFreight);
    }

    public function test_unauthenticated_user_cannot_access_ownfleet_reports(): void
    {
        $this->get('/ownfleet/reports')->assertRedirect('/login');
        $this->get('/ownfleet/reports/export')->assertRedirect('/login');
    }

    public function test_company_isolation_on_ownfleet_reports_service(): void
    {
        $ownerA = User::factory()->create();
        $companyA = app(CompanyWorkspaceService::class)->createCompany($ownerA, 'Alpha Fleet', 'HQ');
        $branchA = $companyA->branches()->firstOrFail();

        $built = (new OwnFleetTripReportService)->build($companyA, $branchA, 'trip_profitability', [], true);

        $this->assertSame('trip_profitability', $built['report']);
        $this->assertSame([], $built['rows']);
    }
}
