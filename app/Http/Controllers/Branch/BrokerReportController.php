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
use App\Support\Time\CompanyBusinessClock;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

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

        // TTC-parity date filter workflow (all reports except Memo Copy / Party Bill):
        // generate only when both dates submitted; swap inverted range; clamp to max 3 months.
        $usesDateApply = BrokerOperationalReportService::usesDateApplyWorkflow($report);
        if ($usesDateApply) {
            $validated = $this->applyDateFilterWorkflow($validated);
        }

        $dataset = $this->reports->build($company, $branch, $report, $validated, $maySeeFreight);

        $parties = $this->partyOptions->forRoles(
            $company,
            $branch,
            [
                PartyRoleType::Customer,
                PartyRoleType::TruckOwner,
                PartyRoleType::Transporter,
            ],
            limit: 300,
        );

        return Inertia::render('broker/reports/index', [
            'report' => $dataset,
            'filters' => [
                'report' => $dataset['report'],
                // Keep empty until Apply — UI shows display defaults separately (TTC parity).
                'from_date' => $validated['from_date'] ?? '',
                'to_date' => $validated['to_date'] ?? '',
                'balance_as_on_date' => $validated['balance_as_on_date'] ?? '',
                'party_id' => $validated['party_id'] ?? '',
                'consignor_id' => $validated['consignor_id'] ?? '',
                'consignee_id' => $validated['consignee_id'] ?? '',
                'customer_id' => $validated['customer_id'] ?? '',
                'transporter_id' => $validated['transporter_id'] ?? '',
                'vehicle_id' => $validated['vehicle_id'] ?? '',
                'reference_by' => $validated['reference_by'] ?? '',
                'memo_number' => $validated['memo_number'] ?? '',
                'branch_id' => $validated['branch_id'] ?? $branch->id,
                'profit_loss' => $validated['profit_loss'] ?? '',
                'invoice_id' => $validated['invoice_id'] ?? '',
                'lr_id' => $validated['lr_id'] ?? '',
                'show_freight' => (bool) ($validated['show_freight'] ?? false),
                'payment_mode' => $validated['payment_mode'] ?? '',
                'status' => $validated['status'] ?? '',
                'search' => $validated['search'] ?? '',
            ],
            'date_defaults' => $usesDateApply ? [
                'from_date' => CompanyBusinessClock::now($company)->subDays(6)->toDateString(),
                'to_date' => CompanyBusinessClock::today($company),
            ] : null,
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
                'transporters' => array_map(fn (array $party): array => [
                    'id' => $party['id'],
                    'name' => $party['name'],
                ], $this->partyOptions->forRoles($company, $branch, [PartyRoleType::Transporter, PartyRoleType::TruckOwner], limit: 300)),
                'references' => LorryReceipt::query()
                    ->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)
                    ->whereNotNull('reference_by')
                    ->where('reference_by', '!=', '')
                    ->distinct()
                    ->orderBy('reference_by')
                    ->limit(200)
                    ->pluck('reference_by')
                    ->values()
                    ->all(),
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
                'can_export' => $this->canExportReports($actor, $company, $branch),
            ],
            'urls' => [
                'index' => route('branch.broker.reports.index', absolute: false),
                'export' => route('branch.broker.reports.export', absolute: false),
            ],
        ]);
    }

    public function export(Request $request, Company $company, Branch $branch): \Symfony\Component\HttpFoundation\Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanViewReports($actor, $company, $branch);
        $this->assertCanExportReports($actor, $company, $branch);

        $validated = $this->validatedFilters($request);
        $report = (string) ($validated['report'] ?? 'dispatch');
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        if (BrokerOperationalReportService::usesDateApplyWorkflow($report)) {
            $validated = $this->applyDateFilterWorkflow($validated);
        }

        if ($report === 'party_bill') {
            $built = $this->reports->build($company, $branch, $report, $validated, $maySeeFreight);
            $meta = $built['party_bill']['meta'] ?? null;
            if (is_array($meta) && ! empty($meta)) {
                $html = $this->renderPartyBillExcelHtml($built);
                $billNo = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($meta['bill_no'] ?? 'party-bill'));

                return response($html, 200, [
                    'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="'.$billNo.'.xls"',
                ]);
            }
        }

        if ($report === 'memo_copy') {
            $built = $this->reports->build($company, $branch, $report, $validated, $maySeeFreight);
            $memo = $built['memo_copy'] ?? null;
            if (is_array($memo) && ! empty($memo['selected_memo'])) {
                $html = $this->renderMemoCopyExcelHtml($memo);
                $memoNo = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $memo['selected_memo']);

                return response($html, 200, [
                    'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
                    'Content-Disposition' => 'attachment; filename="memo-'.$memoNo.'.xls"',
                ]);
            }
        }

        return $this->reports->streamCsv($company, $branch, $report, $validated, $maySeeFreight);
    }

    /**
     * @param  array<string, mixed>  $built
     */
    private function renderPartyBillExcelHtml(array $built): string
    {
        $meta = $built['party_bill']['meta'] ?? [];
        $columns = $built['columns'] ?? [];
        $rows = $built['rows'] ?? [];
        $summary = $built['summary'] ?? [];
        $colCount = max(13, count($columns));
        $e = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');

        $html = '<html><head><meta charset="UTF-8"></head><body>';
        $html .= '<table border="1" cellspacing="0" cellpadding="4" style="border-collapse:collapse;font-family:Arial,sans-serif;font-size:12px;">';
        $html .= '<tr><td colspan="'.$colCount.'" align="center" style="font-weight:bold;font-size:16px;">'.$e($meta['company_name'] ?? '').'</td></tr>';
        if (! empty($meta['company_address'])) {
            $html .= '<tr><td colspan="'.$colCount.'" align="center" style="font-weight:bold;">'.$e($meta['company_address']).'</td></tr>';
        }
        $html .= '<tr><td colspan="'.$colCount.'" align="center" style="font-weight:bold;">TRANSPORTATION BILL</td></tr>';
        $html .= '<tr><td colspan="7" valign="top"><b>To,</b><br><b>'.$e($meta['customer_name'] ?? '').'</b><br>'.$e($meta['customer_address'] ?? '').'<br>GSTIN: '.$e($meta['customer_gstin'] ?? '').'<br>PAN No.: '.$e($meta['customer_pan'] ?? '').'<br>State: '.$e($meta['customer_state'] ?? '').'</td>';
        $html .= '<td colspan="'.($colCount - 7).'" valign="top" align="right"><b>PAN No.:</b> '.$e($meta['company_pan'] ?? '').'<br><b>Bill No.:</b> '.$e($meta['bill_no'] ?? '').'<br><b>Bill Date:</b> '.$e($meta['bill_date'] ?? '').'<br><b>GSTIN:</b> '.$e($meta['company_gstin'] ?? '').'<br><b>Reverse Charge:</b> '.$e($meta['reverse_charge'] ?? '').'<br><b>SAC Code:</b> '.$e($meta['sac_code'] ?? '').'</td></tr>';

        $html .= '<tr style="background:#f2f2f2;font-weight:bold;">';
        foreach ($columns as $col) {
            $html .= '<th>'.$e($col['label'] ?? '').'</th>';
        }
        $html .= '</tr>';

        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $col) {
                $key = $col['key'] ?? '';
                $align = ($col['align'] ?? 'left') === 'right' ? ' align="right"' : '';
                $html .= '<td'.$align.'>'.$e($row[$key] ?? '').'</td>';
            }
            $html .= '</tr>';
        }

        foreach ($summary as $metric) {
            $html .= '<tr><td colspan="'.($colCount - 1).'" align="right"><b>'.$e($metric['label'] ?? '').'</b></td><td align="right"><b>'.$e($metric['value'] ?? '').'</b></td></tr>';
        }

        $html .= '<tr><td colspan="'.$colCount.'" align="right" style="padding-top:20px;"><b>For '.$e($meta['company_name'] ?? '').'</b><br><br><b>Authorized Signature</b></td></tr>';
        $html .= '</table></body></html>';

        return $html;
    }

    /**
     * @param  array<string, mixed>  $memo
     */
    private function renderMemoCopyExcelHtml(array $memo): string
    {
        $e = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $company = $memo['company'] ?? [];
        $customer = $memo['customer'] ?? null;
        $totals = $memo['totals'] ?? ['loading_mt' => 0, 'unloading_mt' => 0, 'damage' => 0, 'shortage' => 0, 'amount' => 0];
        $net = (float) ($totals['amount'] ?? 0) - (float) ($totals['shortage'] ?? 0) - (float) ($totals['damage'] ?? 0);

        $html = '<html><head><meta charset="UTF-8"></head><body>';
        $html .= '<table border="1" cellspacing="0" cellpadding="4" style="border-collapse:collapse;font-family:Arial,sans-serif;font-size:12px;">';
        $html .= '<tr><td colspan="14" align="center" style="font-weight:bold;font-size:16px;">'.$e($company['name'] ?? '').'</td></tr>';
        $html .= '<tr><td colspan="14" align="center" style="font-weight:bold;">'.$e($company['address'] ?? '').'</td></tr>';
        $html .= '<tr><td colspan="14" align="center" style="font-weight:bold;">Phone No '.$e($company['phone'] ?? '—').'</td></tr>';
        $custText = $customer !== null ? ($customer['name'].(! empty($customer['address']) ? ', '.$customer['address'] : '')) : '—';
        $html .= '<tr><td colspan="2"><b>Memo No.: '.$e($memo['selected_memo'] ?? '').'</b></td><td colspan="9"><b>'.$e($custText).'</b></td><td colspan="3"><b>Dt: '.$e($memo['date'] ?? '').'</b></td></tr>';
        $html .= '<tr><td colspan="14" align="center"><b>Summary</b></td></tr>';
        $html .= '<tr style="background:#f2f2f2;font-weight:bold;"><td colspan="7">Charge Type</td><td colspan="3" align="right">QTY (MT)</td><td colspan="4" align="right">Amount</td></tr>';
        foreach (($memo['summary_rows'] ?? []) as $s) {
            $html .= '<tr><td colspan="7">'.$e($s['lane'] ?? '').'</td><td colspan="3" align="right">'.number_format((float) ($s['weight'] ?? 0), 2).'</td><td colspan="4" align="right">'.number_format((float) ($s['amount'] ?? 0), 2).'</td></tr>';
        }
        $html .= '<tr style="background:#f2f2f2;font-weight:bold;"><th>Truck No</th><th>From Place</th><th>To Place</th><th>Consignment No</th><th>Date</th><th>Lane</th><th>Loading QTY(MT)</th><th>Unloading QTY(MT)</th><th>Rate</th><th>Damage</th><th>Shortage</th><th>Amt.</th><th>S.Tax</th><th>S.B.Cess</th></tr>';
        foreach (($memo['rows'] ?? []) as $r) {
            $html .= '<tr><td>'.$e($r['truck_no'] ?? '').'</td><td>'.$e($r['from_place'] ?? '').'</td><td>'.$e($r['to_place'] ?? '').'</td><td>'.$e($r['lr_number'] ?? '').'</td><td>'.$e($r['lr_date'] ?? '').'</td><td>'.$e($r['lane'] ?? '').'</td><td align="right">'.number_format((float) ($r['loading_mt'] ?? 0), 3).'</td><td align="right">'.number_format((float) ($r['unloading_mt'] ?? 0), 3).'</td><td align="right">'.number_format((float) ($r['rate'] ?? 0), 2).'</td><td align="right">'.number_format((float) ($r['damage'] ?? 0), 2).'</td><td align="right">'.number_format((float) ($r['shortage'] ?? 0), 2).'</td><td align="right">'.number_format((float) ($r['amount'] ?? 0), 2).'</td><td align="right">0.00</td><td align="right">0.00</td></tr>';
        }
        $html .= '<tr><td colspan="11" align="right"><b>Gross Total:</b></td><td align="right"><b>'.number_format((float) ($totals['amount'] ?? 0), 2).'</b></td><td colspan="2"></td></tr>';
        $html .= '<tr><td colspan="11" align="right"><b>Less :Shortage</b></td><td align="right">'.number_format((float) ($totals['shortage'] ?? 0), 2).'</td><td colspan="2"></td></tr>';
        $html .= '<tr><td colspan="11" align="right"><b>Less: Damage</b></td><td align="right">'.number_format((float) ($totals['damage'] ?? 0), 2).'</td><td colspan="2"></td></tr>';
        $html .= '<tr><td colspan="11" align="right"><b>Net Total</b></td><td align="right"><b>'.number_format($net, 2).'</b></td><td colspan="2"></td></tr>';
        $html .= '<tr><td colspan="11" align="right"><b>Service Tax</b></td><td align="right">0.00</td><td colspan="2"></td></tr>';
        $html .= '<tr><td colspan="11" align="right"><b>Swachh Bharat cess</b></td><td align="right">0.00</td><td colspan="2"></td></tr>';
        $html .= '<tr><td colspan="11" align="right"><b>Total Value :</b></td><td align="right"><b>'.number_format($net, 2).'</b></td><td colspan="2"></td></tr>';
        $html .= '<tr><td colspan="14" align="center"><b>DECLARATION</b></td></tr>';
        $html .= '<tr><td colspan="14">We hereby declare that we have not availed GST credit paid on input or capital goods used for providing services under GST rules 2017. GST service file under RCM &amp; GST liabilities is of service recipient.</td></tr>';
        $html .= '<tr><td colspan="14" align="right" style="padding-top:20px;"><b>For '.$e($company['name'] ?? '').'</b><br><br><b>Authorized Signatory</b></td></tr>';
        $html .= '</table></body></html>';

        return $html;
    }

    public function memoCopyPrint(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanViewReports($actor, $company, $branch);

        $memoNumber = trim((string) $request->query('memo_number', ''));
        $customerId = trim((string) $request->query('customer_id', ''));

        if ($memoNumber === '') {
            abort(404, 'Select a memo number before downloading the Memo Copy PDF.');
        }

        // Always download through the unified Memo / POD print pipeline so the PDF
        // uses the company's Print Configuration template (broker_classic | standard | pod).
        $receipt = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->whereHas('delivery', fn ($d) => $d->where('memo_number', $memoNumber)->whereNull('deleted_at'))
            ->when($customerId !== '', fn ($q) => $q->where('billing_customer_party_id', $customerId))
            ->with(['lorryHire:id,lorry_receipt_id', 'delivery:id,lorry_receipt_id,memo_number'])
            ->orderBy('lr_date')
            ->first();

        if ($receipt === null) {
            abort(404, 'No memo document found for PDF download.');
        }

        $subjectId = $receipt->lorryHire?->id
            ?: $receipt->delivery?->id
            ?: $receipt->id;

        return redirect()->route('branch.documents.pdf', [
            'subjectType' => 'memo_pod',
            'subjectId' => $subjectId,
        ]);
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
     *     balance_as_on_date?: string|null,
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
         *     balance_as_on_date?: string|null,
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
            'balance_as_on_date' => ['nullable', 'date'],
            'party_id' => ['nullable', 'uuid'],
            'consignor_id' => ['nullable', 'uuid'],
            'consignee_id' => ['nullable', 'uuid'],
            'customer_id' => ['nullable', 'uuid'],
            'transporter_id' => ['nullable', 'uuid'],
            'vehicle_id' => ['nullable', 'uuid'],
            'reference_by' => ['nullable', 'string', 'max:150'],
            'memo_number' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'uuid'],
            'profit_loss' => ['nullable', 'string', 'in:profit,loss'],
            'invoice_id' => ['nullable', 'uuid'],
            'lr_id' => ['nullable', 'uuid'],
            'show_freight' => ['nullable', 'boolean'],
            'payment_mode' => ['nullable', Rule::in(array_map(fn (VoucherPaymentMode $m): string => $m->value, VoucherPaymentMode::cases()))],
            'status' => ['nullable', Rule::in([
                ...array_map(fn (VoucherStatus $s): string => $s->value, VoucherStatus::cases()),
                'transporter',
                'truck_owner',
                'both',
                'created',
                'in_transit',
                'pending',
                'in_progress',
                'delivered',
                'invoiced',
            ])],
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

    private function assertCanExportReports(User $actor, Company $company, Branch $branch): void
    {
        abort_unless(
            $this->canExportReports($actor, $company, $branch),
            403,
            'Not authorized to export Broker operational reports.',
        );
    }

    private function canExportReports(User $actor, Company $company, Branch $branch): bool
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return true;
        }

        return $this->authorizer->allowsCustomer($actor, PermissionCodes::REPORTS_EXPORT, $company, $branch)
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_EXPORT, $company, $branch);
    }

    /**
     * TTC ReportController::normalizeDateRange parity for date-apply report workflow.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function applyDateFilterWorkflow(array $filters): array
    {
        $startInput = isset($filters['from_date']) && is_string($filters['from_date']) && $filters['from_date'] !== ''
            ? $filters['from_date']
            : null;
        $endInput = isset($filters['to_date']) && is_string($filters['to_date']) && $filters['to_date'] !== ''
            ? $filters['to_date']
            : null;

        if ($startInput === null || $endInput === null) {
            unset($filters['from_date'], $filters['to_date']);

            return $filters;
        }

        $start = Carbon::parse($startInput)->startOfDay();
        $end = Carbon::parse($endInput)->startOfDay();

        if ($start->gt($end)) {
            [$start, $end] = [$end, $start];
        }

        $monthsLimit = 3;
        $clamped = false;
        $minStart = $end->copy()->subMonths($monthsLimit);
        if ($start->lt($minStart)) {
            $start = $minStart;
            $clamped = true;
        }

        if ($clamped) {
            session()->flash('error', "Maximum allowed date range is {$monthsLimit} months. Your selection was limited automatically.");
        }

        $filters['from_date'] = $start->toDateString();
        $filters['to_date'] = $end->toDateString();

        return $filters;
    }
}
