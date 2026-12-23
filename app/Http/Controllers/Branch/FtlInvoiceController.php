<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Enums\InvoiceAdjustmentEntryKind;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceAuthorizationException;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceAccess;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceChargeType;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceParticularsMode;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerInvoice\PreviewFtlInvoiceRequest;
use App\Http\Requests\CustomerInvoice\StoreFtlInvoiceRequest;
use App\Http\Requests\CustomerInvoice\UpdateFtlInvoiceRequest;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceCharge;
use App\Models\BrokerInvoiceLine;
use App\Models\Company;
use App\Models\Party;
use App\Models\TripRouteLeg;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Presentation\FtlInvoicePresentation;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Unified FTL invoice creation and revision for Broker and OwnFleet Bilties:
 * Customer first, Delivered Bilties grouped by Memo / POD, server-authoritative totals.
 */
class FtlInvoiceController extends Controller
{
    use AuthorizesBranchPanel;

    private const CREDIT_DAYS = BrokerInvoice::DEFAULT_CREDIT_DAYS;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly FtlInvoiceAccess $invoiceAccess,
        private readonly FtlInvoiceService $invoices,
        private readonly FtlInvoicePresentation $presentation,
        private readonly FreightAmountPresentation $freight,
        private readonly PartyOptionQuery $partyOptions,
    ) {}

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($this->invoiceAccess->creatableContexts($actor, $company, $branch) === []) {
            abort(403, 'Not authorized to create FTL customer invoices.');
        }

        $maySeeFreight = $this->freight->viewerMaySeeFreight($actor, $company, $branch);
        $customer = $this->selectedCustomer($request, $company, $branch);
        $eligibleReceipts = $customer === null
            ? collect()
            : $this->invoices->eligibleReceipts($actor, $company, $branch, $customer);
        $entryCopy = 'ftl';
        if ($eligibleReceipts->isNotEmpty() && $eligibleReceipts->every(
            static fn ($receipt): bool => $receipt->workflow_context === LrWorkflowContext::Partload,
        )) {
            $entryCopy = 'partload';
        }

        return Inertia::render('branch/invoices/ftl/form', [
            'mode' => 'create',
            'invoice' => null,
            'customer' => $customer === null ? null : $this->presentation->customer($customer),
            'customerOptions' => $this->partyOptions->forFtlInvoiceParties(
                $company,
                $branch,
                50,
                selectedId: $customer?->id,
            ),
            'groups' => $customer === null
                ? []
                : $this->presentation->groups($eligibleReceipts, $maySeeFreight),
            'eligibleLegs' => $customer === null
                ? []
                : $this->invoices->eligibleLegs($actor, $company, $branch, $customer)->map(fn (TripRouteLeg $leg): array => [
                    'id' => $leg->id,
                    'lorry_receipt_id' => $leg->lorry_receipt_id,
                    'lr_number' => $leg->lorryReceipt?->lr_number,
                    'sequence_no' => $leg->sequence_no,
                    'from_station_name' => $leg->fromStation->name,
                    'to_station_name' => $leg->toStation->name,
                    'freight_amount' => $maySeeFreight ? (string) $leg->freight_amount : null,
                    'charged_weight' => (string) $leg->charged_weight,
                    'goods_description' => $leg->goods_description,
                ])->values()->all(),
            'entryCopy' => $entryCopy,
            'selectedLorryReceiptIds' => [],
            'selectedTripRouteLegIds' => [],
            'previous' => null,
            'defaults' => [
                'invoice_date' => CarbonImmutable::now($this->timezone($company))->toDateString(),
                'invoice_number' => $this->invoices->suggestedInvoiceNumber($company, $branch->id),
                'credit_days' => self::CREDIT_DAYS,
            ],
            'permissions' => ['can_view_freight' => $maySeeFreight],
            'particularsOptions' => $this->particularsOptions(),
            'chargeTypeOptions' => $this->chargeOptions(),
            'chargeDefaults' => [],
            'deductionDefaults' => [],
            'urls' => $this->urls(),
        ]);
    }

    public function preview(PreviewFtlInvoiceRequest $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $invoice = $request->filled('invoice_id')
            ? $this->tenantInvoice($request->string('invoice_id')->toString(), $company, $branch)
            : null;
        $customer = $this->invoices->resolveCustomer($company, $branch, $request->string('billing_customer_party_id')->toString());

        try {
            $preview = $this->invoices->preview(
                $actor,
                $company,
                $branch,
                $customer,
                $request->lorryReceiptIds(),
                $invoice,
                $request->charges(),
                $request->deductions(),
                $request->tripRouteLegIds(),
            );
        } catch (FtlInvoiceConflictException $e) {
            throw ValidationException::withMessages(['lorry_receipt_ids' => $e->getMessage()]);
        }

        $maySeeFreight = $this->freight->viewerMaySeeFreight($actor, $company, $branch);

        return response()->json([
            'totals' => $this->presentation->totals($preview['totals'], $maySeeFreight),
            'charges' => array_map(fn (array $charge): array => [
                'charge_type' => $charge['charge_type']->value,
                'description' => $charge['description'],
                'amount' => $this->freight->presentAmount($charge['amount'], $maySeeFreight),
                'label' => $this->chargeLabel($charge['charge_type']),
            ], $preview['charges']),
            'deductions' => array_map(fn (array $deduction): array => [
                'description' => $deduction['description'],
                'amount' => $this->freight->presentAmount($deduction['amount'], $maySeeFreight),
                'tax_treatment' => $deduction['tax_treatment']->value,
            ], $preview['deductions']),
        ]);
    }

    public function store(StoreFtlInvoiceRequest $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        try {
            $invoice = $this->invoices->create($actor, $company, $branch, $request->payload());
        } catch (FtlInvoiceAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (FtlInvoiceConflictException $e) {
            throw ValidationException::withMessages(['lorry_receipt_ids' => $e->getMessage()]);
        } catch (AccountingDomainException $e) {
            throw ValidationException::withMessages(['invoice' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.broker.invoices.show', [$invoice])
            ->with('success', 'Invoice '.$invoice->invoice_number.' created.');
    }

    public function edit(Request $request, BrokerInvoice $brokerInvoice, Company $company, Branch $branch): Response|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);
        $maySeeFreight = $this->freight->viewerMaySeeFreight($actor, $company, $branch);

        try {
            $this->invoices->assertEditable($actor, $company, $branch, $brokerInvoice);
        } catch (FtlInvoiceAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (FtlInvoiceConflictException $e) {
            return redirect()
                ->route('branch.broker.invoices.show', [$brokerInvoice])
                ->with('error', $e->getMessage());
        }

        $customer = $this->invoices->resolveCustomer($company, $branch, (string) $brokerInvoice->billing_customer_party_id);
        $brokerInvoice->load(['lines.lorryReceipt', 'charges']);
        $selectedIds = $brokerInvoice->lines->pluck('lorry_receipt_id')->filter()->values()->all();
        $invoiceReceipts = $brokerInvoice->lines
            ->map(fn ($line) => $line->lorryReceipt)
            ->filter();
        $entryCopy = 'ftl';
        if ($invoiceReceipts->isNotEmpty() && $invoiceReceipts->every(
            static fn ($receipt): bool => $receipt->workflow_context === LrWorkflowContext::Partload,
        )) {
            $entryCopy = 'partload';
        }

        return Inertia::render('branch/invoices/ftl/form', [
            'mode' => 'edit',
            'invoice' => [
                'id' => $brokerInvoice->id,
                'invoice_number' => $brokerInvoice->invoice_number,
                'invoice_date' => $brokerInvoice->invoice_date?->toDateString(),
                'due_date' => $brokerInvoice->due_date?->toDateString(),
                'remark' => $brokerInvoice->remark,
                'particulars_mode' => $brokerInvoice->particulars_mode ?? TripInvoiceParticularsMode::SeparateLines->value,
            ],
            'customer' => $this->presentation->customer($customer),
            'customerOptions' => [],
            'groups' => $this->presentation->groups(
                $this->invoices->eligibleReceipts($actor, $company, $branch, $customer, $brokerInvoice),
                $maySeeFreight,
            ),
            'entryCopy' => $entryCopy,
            'selectedLorryReceiptIds' => $selectedIds,
            'previous' => $this->previousState($brokerInvoice, $maySeeFreight),
            'defaults' => [
                'invoice_date' => $brokerInvoice->invoice_date?->toDateString(),
                'invoice_number' => $brokerInvoice->invoice_number,
                'credit_days' => self::CREDIT_DAYS,
            ],
            'permissions' => ['can_view_freight' => $maySeeFreight],
            'particularsOptions' => $this->particularsOptions(),
            'chargeTypeOptions' => $this->chargeOptions(),
            'chargeDefaults' => $brokerInvoice->charges
                ->filter(fn (BrokerInvoiceCharge $charge): bool => $charge->entry_kind !== InvoiceAdjustmentEntryKind::Deduction)
                ->map(fn (BrokerInvoiceCharge $charge): array => [
                    'charge_type' => $charge->charge_type->value,
                    'description' => $charge->description,
                    'amount' => $this->freight->presentAmount($charge->amount, $maySeeFreight) ?? '0.00',
                    'tax_treatment' => $charge->tax_treatment->value,
                ])->values()->all(),
            'deductionDefaults' => $brokerInvoice->charges
                ->filter(fn (BrokerInvoiceCharge $deduction): bool => $deduction->entry_kind === InvoiceAdjustmentEntryKind::Deduction)
                ->map(fn (BrokerInvoiceCharge $deduction): array => [
                    'description' => $deduction->description,
                    'amount' => $this->freight->presentAmount($deduction->amount, $maySeeFreight) ?? '0.00',
                    'tax_treatment' => $deduction->tax_treatment->value,
                ])->values()->all(),
            'urls' => array_merge($this->urls(), [
                'update' => route('branch.ftl-invoices.update', [$brokerInvoice], absolute: false),
                'show' => route('branch.broker.invoices.show', [$brokerInvoice], absolute: false),
            ]),
        ]);
    }

    public function update(UpdateFtlInvoiceRequest $request, BrokerInvoice $brokerInvoice, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);

        try {
            $invoice = $this->invoices->update($actor, $brokerInvoice, $request->payload());
        } catch (FtlInvoiceAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (FtlInvoiceConflictException $e) {
            throw ValidationException::withMessages(['lorry_receipt_ids' => $e->getMessage()]);
        } catch (AccountingDomainException $e) {
            throw ValidationException::withMessages(['invoice' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.broker.invoices.show', [$invoice])
            ->with('success', 'Invoice '.$invoice->invoice_number.' updated.');
    }

    private function selectedCustomer(Request $request, Company $company, Branch $branch): ?Party
    {
        $customerId = $request->string('customer_id')->toString();
        if ($customerId === '' || ! str($customerId)->isUuid()) {
            return null;
        }

        try {
            return $this->invoices->resolveCustomer($company, $branch, $customerId);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Stored invoice values for the edit comparison (Field | Previous | Revised).
     *
     * @return array<string, mixed>
     */
    private function previousState(BrokerInvoice $invoice, bool $maySeeFreight): array
    {
        $lines = $invoice->lines->whereNull('deleted_at');
        $sum = fn (string $column): string => DecimalMoney::sum(
            $lines->map(fn (BrokerInvoiceLine $line): mixed => $line->{$column}),
            2,
        );
        $amount = fn (mixed $value): ?string => $this->freight->presentAmount($value, $maySeeFreight);
        $snapshot = $invoice->gst_rate_snapshot ?? [];

        return [
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'remark' => $invoice->remark,
            'bilties' => $lines->map(fn (BrokerInvoiceLine $line): array => [
                'id' => $line->lorry_receipt_id,
                'lr_number' => $line->lorryReceipt->lr_number ?? $line->description,
                'net_amount' => $amount($line->line_total),
            ])->values()->all(),
            'totals' => [
                'bilty_count' => $lines->count(),
                'freight_total' => $amount($sum('freight_amount')),
                'charges_total' => $amount($sum('charges_amount')),
                'invoice_charges_total' => $amount($invoice->additional_charges_total ?? '0.00'),
                'invoice_deductions_total' => $amount($invoice->invoice_deductions_total ?? '0.00'),
                'deduction_total' => $amount($sum('shortage_damage_amount')),
                'taxable_total' => $amount($invoice->taxable_total),
                'invoice_tds_rate_percent' => $invoice->invoice_tds_rate_percent,
                'tds_basis_freight' => $amount($invoice->tds_basis_freight),
                'cgst_amount' => $amount($snapshot['cgst_amount'] ?? '0.00'),
                'sgst_amount' => $amount($snapshot['sgst_amount'] ?? '0.00'),
                'igst_amount' => $amount($snapshot['igst_amount'] ?? '0.00'),
                'gst_amount' => $amount($invoice->gst_amount),
                'round_off' => $amount($snapshot['round_off'] ?? '0.00'),
                'invoice_total' => $amount($invoice->invoice_total),
            ],
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function chargeOptions(): array
    {
        return collect(TripInvoiceChargeType::cases())->map(fn (TripInvoiceChargeType $type): array => [
            'value' => $type->value,
            'label' => $this->chargeLabel($type),
        ])->values()->all();
    }

    private function chargeLabel(TripInvoiceChargeType $type): string
    {
        return match ($type) {
            TripInvoiceChargeType::Detention => 'Detention',
            TripInvoiceChargeType::Demurrage => 'Demurrage',
            TripInvoiceChargeType::Halting => 'Halting',
            TripInvoiceChargeType::LoadingSurcharge => 'Loading surcharge',
            TripInvoiceChargeType::Other => 'Other',
        };
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function particularsOptions(): array
    {
        return collect(TripInvoiceParticularsMode::cases())->map(fn (TripInvoiceParticularsMode $mode): array => [
            'value' => $mode->value,
            'label' => match ($mode) {
                TripInvoiceParticularsMode::SeparateLines => 'Separate LR lines',
                TripInvoiceParticularsMode::CombinedFreight => 'Combined freight + annexure',
            },
        ])->values()->all();
    }

    /**
     * @return array<string, string>
     */
    private function urls(): array
    {
        return [
            'index' => route('branch.invoices.index', absolute: false),
            'create' => route('branch.ftl-invoices.create', absolute: false),
            'preview' => route('branch.ftl-invoices.preview', absolute: false),
            'store' => route('branch.ftl-invoices.store', absolute: false),
            'parties_options' => route('branch.parties.options', absolute: false),
        ];
    }

    private function tenantInvoice(string $invoiceId, Company $company, Branch $branch): BrokerInvoice
    {
        $invoice = BrokerInvoice::query()->whereKey($invoiceId)->whereNull('deleted_at')->firstOrFail();
        $this->assertInvoiceTenant($invoice, $company, $branch);

        return $invoice;
    }

    private function assertInvoiceTenant(BrokerInvoice $invoice, Company $company, Branch $branch): void
    {
        if ($invoice->company_id !== $company->id || $invoice->branch_id !== $branch->id) {
            abort(404);
        }
    }

    private function timezone(Company $company): string
    {
        return filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata';
    }
}
