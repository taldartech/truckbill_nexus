<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Reports\BrokerOperationalReportService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BrokerReportController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly BrokerOperationalReportService $reports,
        private readonly FreightAmountPresentation $freightPresentation,
        private readonly PartyOptionQuery $partyOptions,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanViewReports($actor, $company, $branch);

        $validated = $this->validatedFilters($request);
        $report = (string) ($validated['report'] ?? 'dispatch');
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $dataset = $this->reports->build($company, $branch, $report, $validated, $maySeeFreight);

        $parties = $this->partyOptions->forRoles(
            $company,
            $branch,
            [
                PartyRoleType::Customer,
                PartyRoleType::TruckOwner,
                PartyRoleType::Transporter,
                PartyRoleType::Consignor,
                PartyRoleType::Consignee,
            ],
            limit: 300,
        );

        return Inertia::render('broker/reports/index', [
            'report' => $dataset,
            'filters' => [
                'report' => $dataset['report'],
                'from_date' => $validated['from_date'] ?? '',
                'to_date' => $validated['to_date'] ?? '',
                'party_id' => $validated['party_id'] ?? '',
                'consignor_id' => $validated['consignor_id'] ?? '',
                'consignee_id' => $validated['consignee_id'] ?? '',
                'customer_id' => $validated['customer_id'] ?? '',
                'transporter_id' => $validated['transporter_id'] ?? '',
                'vehicle_id' => $validated['vehicle_id'] ?? '',
                'branch_id' => $validated['branch_id'] ?? $branch->id,
                'profit_loss' => $validated['profit_loss'] ?? '',
                'invoice_id' => $validated['invoice_id'] ?? '',
                'lr_id' => $validated['lr_id'] ?? '',
                'show_freight' => (bool) ($validated['show_freight'] ?? false),
                'payment_mode' => $validated['payment_mode'] ?? '',
                'status' => $validated['status'] ?? '',
                'search' => $validated['search'] ?? '',
            ],
            'options' => [
                'parties' => array_map(fn (array $party): array => [
                    'id' => $party['id'],
                    'name' => $party['name'],
                ], $parties),
                'pumps' => array_map(fn (array $party): array => [
                    'id' => $party['id'],
                    'name' => $party['name'],
                ], $this->partyOptions->forRoles($company, $branch, [PartyRoleType::PumpVendor], limit: 300)),
                'customers' => array_map(fn (array $party): array => [
                    'id' => $party['id'],
                    'name' => $party['name'],
                ], $this->partyOptions->forRoles($company, $branch, [PartyRoleType::Customer], limit: 300)),
                'paymentModes' => array_map(fn (VoucherPaymentMode $mode): array => [
                    'value' => $mode->value,
                    'label' => $mode->label(),
                ], VoucherPaymentMode::cases()),
                'voucherStatuses' => array_map(fn (VoucherStatus $status): array => [
                    'value' => $status->value,
                    'label' => $status->label(),
                ], VoucherStatus::cases()),
                'vehicles' => Vehicle::query()
                    ->where('company_id', $company->id)
                    ->whereNull('deleted_at')
                    ->orderBy('registration_number')
                    ->limit(300)
                    ->get(['id', 'registration_number'])
                    ->map(fn ($v): array => ['id' => $v->id, 'registration_number' => $v->registration_number])
                    ->all(),
                'branches' => Branch::query()
                    ->where('company_id', $company->id)
                    ->whereNull('deleted_at')
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn ($b): array => ['id' => $b->id, 'name' => $b->name])
                    ->all(),
            ],
            'permissions' => [
                'can_view_freight' => $maySeeFreight,
            ],
            'urls' => [
                'index' => route('branch.broker.reports.index', absolute: false),
                'export' => route('branch.broker.reports.export', absolute: false),
            ],
        ]);
    }

    public function export(Request $request, Company $company, Branch $branch): StreamedResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanViewReports($actor, $company, $branch);

        $validated = $this->validatedFilters($request);
        $report = (string) ($validated['report'] ?? 'dispatch');
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return $this->reports->streamCsv($company, $branch, $report, $validated, $maySeeFreight);
    }

    public function lrCopyExport(Request $request, Company $company, Branch $branch): View
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanViewReports($actor, $company, $branch);

        $validated = $request->validate([
            'lr_id' => ['required', 'uuid'],
            'show_freight' => ['nullable', 'boolean'],
            'print' => ['nullable', 'boolean'],
        ]);

        $lr = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->whereNull('deleted_at')
            ->where('id', (string) $validated['lr_id'])
            ->with([
                'consignor',
                'consignee',
                'billingCustomer',
                'vehicle',
                'fromStation',
                'toStation',
                'goodsRows.goodsType',
                'goodsRows.packageType',
                'ewayBills',
                'lorryHire.transporter',
            ])
            ->firstOrFail();

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $showFreight = $maySeeFreight && (bool) ($validated['show_freight'] ?? false);

        return view('print.template.broker-lr-copy-a4', [
            'company' => $company,
            'branch' => $branch,
            'lr' => $lr,
            'showFreight' => $showFreight,
            'autoPrint' => (bool) ($validated['print'] ?? false),
        ]);
    }

    /**
     * @return array{
     *     report?: string|null,
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     party_id?: string|null,
     *     payment_mode?: string|null,
     *     status?: string|null,
     *     search?: string|null
     * }
     */
    private function validatedFilters(Request $request): array
    {
        /** @var array{
         *     report?: string|null,
         *     from_date?: string|null,
         *     to_date?: string|null,
         *     party_id?: string|null,
         *     payment_mode?: string|null,
         *     status?: string|null,
         *     search?: string|null
         * }
         */
        return $request->validate([
            'report' => ['nullable', Rule::in(BrokerOperationalReportService::REPORTS)],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'party_id' => ['nullable', 'uuid'],
            'consignor_id' => ['nullable', 'uuid'],
            'consignee_id' => ['nullable', 'uuid'],
            'customer_id' => ['nullable', 'uuid'],
            'transporter_id' => ['nullable', 'uuid'],
            'vehicle_id' => ['nullable', 'uuid'],
            'branch_id' => ['nullable', 'uuid'],
            'profit_loss' => ['nullable', 'string', 'in:profit,loss'],
            'invoice_id' => ['nullable', 'uuid'],
            'lr_id' => ['nullable', 'uuid'],
            'show_freight' => ['nullable', 'boolean'],
            'payment_mode' => ['nullable', Rule::in(array_map(fn (VoucherPaymentMode $m): string => $m->value, VoucherPaymentMode::cases()))],
            'status' => ['nullable', Rule::in(array_map(fn (VoucherStatus $s): string => $s->value, VoucherStatus::cases()))],
            'search' => ['nullable', 'string', 'max:120'],
        ]);
    }

    private function assertCanViewReports(User $actor, Company $company, Branch $branch): void
    {
        foreach ([
            PermissionCodes::BROKER_LORRY_HIRE_VIEW,
            PermissionCodes::BROKER_VOUCHER_VIEW,
            PermissionCodes::BROKER_INVOICE_VIEW,
            PermissionCodes::LR_VIEW,
        ] as $permission) {
            if ($this->authorizer->allowsCustomer($actor, $permission, $company, $branch)) {
                return;
            }
        }

        abort(403, 'Not authorized to view Broker operational reports.');
    }
}
