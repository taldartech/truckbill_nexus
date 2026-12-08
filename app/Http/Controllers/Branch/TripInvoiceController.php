<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Communications\DocumentCommunicationSummaryService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\CustomerInvoice\Enums\CustomerInvoiceSource;
use App\Domains\CustomerInvoice\UnifiedCustomerInvoiceReadFacade;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceChargeType;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceParticularsMode;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceStatus;
use App\Domains\OwnFleet\Invoice\Exceptions\TripInvoiceAuthorizationException;
use App\Domains\OwnFleet\Invoice\Exceptions\TripInvoiceConflictException;
use App\Domains\OwnFleet\Invoice\Exceptions\TripInvoiceDomainException;
use App\Domains\OwnFleet\Invoice\TripInvoicePaymentService;
use App\Domains\OwnFleet\Invoice\TripInvoiceService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Tax\CustomerTaxInvoicePresentation;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\ResolvesBranchPrintTemplate;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BrokerInvoicePayment;
use App\Models\Company;
use App\Models\LrGoodsRow;
use App\Models\PartloadInvoicePayment;
use App\Models\PaymentMode;
use App\Models\TripInvoice;
use App\Models\TripInvoiceCharge;
use App\Models\TripInvoiceLine;
use App\Models\TripInvoicePayment;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Presentation\FtlInvoicePresentation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * @phpstan-import-type TripInvoiceDraft from TripInvoiceService
 */
class TripInvoiceController extends Controller
{
    use AuthorizesBranchPanel;
    use ResolvesBranchPrintTemplate;

    private readonly CompanyCapabilityResolver $capabilities;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly TripInvoiceService $invoices,
        private readonly TripInvoicePaymentService $payments,
        private readonly FreightAmountPresentation $freightPresentation,
        private readonly FtlInvoicePresentation $ftlPresentation,
        private readonly CustomerTaxInvoicePresentation $taxInvoicePresentation,
        ?CompanyCapabilityResolver $capabilities = null,
    ) {
        $this->capabilities = $capabilities ?? app(CompanyCapabilityResolver::class);
    }

    private function taxWorkspaceNotice(Company $company, Branch $branch): ?string
    {
        return $this->taxInvoicePresentation->workspaceNotice($company, $branch);
    }

    private function taxInvoiceScreenBanner(
        Company $company,
        Branch $branch,
        TripInvoice $invoice,
        bool $isPreview = false,
    ): ?string {
        return $this->taxInvoicePresentation->printBanner(
            $company,
            $branch,
            $isPreview,
            $invoice->status->value,
            is_array($invoice->gst_rate_snapshot) ? $invoice->gst_rate_snapshot : null,
            $invoice->workflow_state,
        );
    }

    public function index(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::INVOICE_VIEW);

        return redirect()->route('branch.invoices.index', array_merge(
            $request->query(),
            ['source' => 'own_fleet'],
        ));
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::INVOICE_CREATE);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $preselectedLrId = $request->string('lorry_receipt_id')->toString() ?: null;

        return Inertia::render('branch/trip-invoices/create', [
            'preselectedLrId' => $preselectedLrId,
            'eligibleReceipts' => $this->invoices->listInvoiceEligibleLorryReceipts($company, $branch)
                ->map(fn ($lr) => [
                    'id' => $lr->id,
                    'lr_number' => $lr->lr_number,
                    'freight_total' => $this->freightPresentation->presentAmount($lr->freight_total, $maySeeFreight),
                    'billing_customer_name' => $lr->billingCustomer?->name,
                    'billing_customer_party_id' => $lr->billing_customer_party_id,
                    'lr_date' => $lr->lr_date?->format('d-m-Y'),
                ]),
            'chargeTypeOptions' => $this->chargeOptions(),
            'particularsOptions' => $this->particularsOptions(),
            'previewUrl' => route('branch.trip-invoices.preview', absolute: false),
            'permissions' => array_merge(
                $this->invoicePermissions($actor, $company, $branch),
                ['can_view_freight' => $maySeeFreight],
            ),
            'sampleBanner' => $this->taxWorkspaceNotice($company, $branch),
        ]);
    }

    public function consolidate(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::INVOICE_CREATE);

        $billingCustomerId = $request->string('billing_customer_party_id')->toString() ?: null;
        $preselectedLrIds = array_values(array_unique(array_filter(
            array_map('strval', (array) $request->input('lorry_receipt_ids', [])),
            static fn (string $id): bool => $id !== '',
        )));

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $allEligible = $this->invoices->listInvoiceEligibleLorryReceipts($company, $branch);
        $customerOptions = $allEligible
            ->filter(fn ($lr): bool => $lr->billing_customer_party_id !== null && $lr->billingCustomer !== null)
            ->map(fn ($lr): array => [
                'id' => (string) $lr->billing_customer_party_id,
                'name' => (string) $lr->billingCustomer->name,
            ])
            ->unique('id')
            ->sortBy('name')
            ->values()
            ->all();

        $filteredEligible = $billingCustomerId !== null
            ? $allEligible->filter(fn ($lr): bool => (string) $lr->billing_customer_party_id === $billingCustomerId)->values()
            : $allEligible;

        return Inertia::render('branch/trip-invoices/consolidate', [
            'preselectedLrIds' => $preselectedLrIds,
            'customerOptions' => $customerOptions,
            'eligibleReceipts' => $filteredEligible
                ->map(fn ($lr) => [
                    'id' => $lr->id,
                    'lr_number' => $lr->lr_number,
                    'freight_total' => $this->freightPresentation->presentAmount($lr->freight_total, $maySeeFreight),
                    'billing_customer_name' => $lr->billingCustomer?->name,
                    'billing_customer_party_id' => $lr->billing_customer_party_id,
                    'lr_date' => $lr->lr_date?->format('d-m-Y'),
                ]),
            'chargeTypeOptions' => $this->chargeOptions(),
            'particularsOptions' => $this->particularsOptions(),
            'previewUrl' => route('branch.trip-invoices.preview', absolute: false),
            'filters' => ['billing_customer_party_id' => $billingCustomerId],
            'permissions' => array_merge(
                $this->invoicePermissions($actor, $company, $branch),
                ['can_view_freight' => $maySeeFreight],
            ),
            'sampleBanner' => $this->taxWorkspaceNotice($company, $branch),
        ]);
    }

    /**
     * Server-calculated review payload for the create confirmation; nothing is persisted.
     */
    public function preview(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::INVOICE_CREATE);

        $validated = $request->validate([
            'lorry_receipt_ids' => ['required', 'array', 'min:1'],
            'lorry_receipt_ids.*' => ['uuid'],
            ...$this->chargeRules(),
        ]);

        try {
            $draft = $this->invoices->preview($company, $branch, $actor, $validated['lorry_receipt_ids'], $validated);
        } catch (TripInvoiceAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripInvoiceConflictException|TripInvoiceDomainException $e) {
            throw ValidationException::withMessages(['lorry_receipt_ids' => $e->getMessage()]);
        }

        return response()->json($this->presentDraft(
            $draft,
            $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch),
        ));
    }

    public function storeIndividual(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $validated = $request->validate([
            'lorry_receipt_id' => ['required', 'uuid'],
            'invoice_date' => ['nullable', 'date'],
            'particulars_mode' => ['nullable', 'string'],
            'number_mode' => ['nullable', 'in:auto,manual'],
            'manual_number' => ['nullable', 'string', 'max:64'],
            ...$this->chargeRules(),
        ]);

        try {
            $invoice = $this->invoices->createIndividual($company, $branch, $actor, (string) $validated['lorry_receipt_id'], $validated);
        } catch (TripInvoiceAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripInvoiceConflictException|TripInvoiceDomainException $e) {
            throw ValidationException::withMessages(['lorry_receipt_id' => $e->getMessage()]);
        }

        return redirect()->route('branch.trip-invoices.show', [$invoice]);
    }

    public function storeConsolidated(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $validated = $request->validate([
            'lorry_receipt_ids' => ['required', 'array', 'min:2'],
            'lorry_receipt_ids.*' => ['uuid'],
            'invoice_date' => ['nullable', 'date'],
            'particulars_mode' => ['nullable', 'string'],
            'number_mode' => ['nullable', 'in:auto,manual'],
            'manual_number' => ['nullable', 'string', 'max:64'],
            ...$this->chargeRules(),
        ]);

        try {
            $invoice = $this->invoices->createConsolidated($company, $branch, $actor, $validated['lorry_receipt_ids'], $validated);
        } catch (TripInvoiceAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripInvoiceConflictException|TripInvoiceDomainException $e) {
            throw ValidationException::withMessages(['lorry_receipt_ids' => $e->getMessage()]);
        }

        return redirect()->route('branch.trip-invoices.show', [$invoice]);
    }

    public function show(Request $request, TripInvoice $tripInvoice, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertTripInvoiceTenant($tripInvoice, $company, $branch);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::INVOICE_VIEW);

        $tripInvoice->load(['lines.lorryReceipt', 'charges', 'payments.paymentMode', 'billingCustomer']);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return Inertia::render('branch/trip-invoices/show', [
            'invoice' => $this->presentInvoiceDetail($tripInvoice, $maySeeFreight),
            'permissions' => array_merge(
                $this->invoicePermissions($actor, $company, $branch, $tripInvoice),
                $this->paymentPermissions($actor, $company, $branch),
                ['can_view_freight' => $maySeeFreight],
            ),
            'paymentModes' => PaymentMode::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'sampleBanner' => $this->taxInvoiceScreenBanner($company, $branch, $tripInvoice),
            'communication' => app(DocumentCommunicationSummaryService::class)->forSubject(
                actor: $actor,
                company: $company,
                branch: $branch,
                subjectType: 'trip_invoice',
                subjectId: $tripInvoice->id,
                documentLabel: 'Trip Invoice '.$tripInvoice->invoice_number,
                eventCode: 'ownfleet.invoice.issued',
                candidateRecipients: [
                    ['role' => 'customer', 'label' => 'Billing Customer', 'party' => $tripInvoice->billingCustomer],
                ],
            ),
        ]);
    }

    public function print(Request $request, TripInvoice $tripInvoice, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertTripInvoiceTenant($tripInvoice, $company, $branch);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::INVOICE_PRINT);

        $tripInvoice->load([
            'lines.lorryReceipt.consignor',
            'lines.lorryReceipt.consignee',
            'lines.lorryReceipt.fromStation',
            'lines.lorryReceipt.toStation',
            'lines.lorryReceipt.vehicle',
            'lines.lorryReceipt.driver',
            'lines.lorryReceipt.goodsRows.goodsType',
            'lines.trip',
            'charges',
            'billingCustomer',
            'company',
            'branch',
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $snapshotGstin = data_get($tripInvoice->gst_rate_snapshot, 'supplier_gstin');
        $snapshotName = data_get($tripInvoice->gst_rate_snapshot, 'supplier_name');
        $snapshotPan = data_get($tripInvoice->gst_rate_snapshot, 'supplier_pan');
        $snapshotAddress = data_get($tripInvoice->gst_rate_snapshot, 'supplier_address');

        return $this->renderPrintPage(
            'branch/trip-invoices/print',
            $company,
            $branch,
            PrintDocumentType::TripInvoice,
            [
                'invoice' => $this->presentInvoiceDetail($tripInvoice, $maySeeFreight),
                'company' => [
                    'name' => filled($snapshotName) ? (string) $snapshotName : $company->name,
                    // Prefer issued snapshot details so later Company/Branch updates never rewrite prints.
                    'gstin' => filled($snapshotGstin) ? (string) $snapshotGstin : $company->gstin,
                    'pan' => filled($snapshotPan) ? (string) $snapshotPan : $company->pan,
                    'registered_address' => filled($snapshotAddress) ? (string) $snapshotAddress : $company->registered_address,
                    'city' => $company->city,
                    'state' => $company->state,
                    'pin' => $company->pin,
                    'mobile' => $company->mobile,
                    'logo_url' => $company->logo_file_id !== null
                        ? route('branch.company.logo', absolute: false)
                        : null,
                    'signature_url' => $company->signature_file_id !== null
                        ? route('branch.company.signature', absolute: false)
                        : null,
                ],
                'branch' => [
                    'name' => $branch->name,
                    'address' => $branch->address,
                    'contact_number' => $branch->contact_number,
                ],
                'urls' => [
                    'show' => route('branch.trip-invoices.show', [$tripInvoice], absolute: false),
                    'index' => route('branch.invoices.index', ['source' => 'own_fleet'], absolute: false),
                    'pdf' => route('branch.documents.pdf', ['trip_invoice', $tripInvoice->id], absolute: false),
                ],
                'sampleBanner' => $this->taxInvoiceScreenBanner($company, $branch, $tripInvoice),
            ],
        );
    }

    public function printPaymentReceipt(
        Request $request,
        TripInvoice $tripInvoice,
        TripInvoicePayment $payment,
        Company $company,
        Branch $branch,
    ): Response {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertTripInvoiceTenant($tripInvoice, $company, $branch);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::INVOICE_PRINT);

        if ($payment->trip_invoice_id !== $tripInvoice->id) {
            abort(404);
        }

        $tripInvoice->load(['billingCustomer']);
        $payment->load(['paymentMode']);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return $this->renderPrintPage(
            'broker/invoices/payment-receipt-print',
            $company,
            $branch,
            PrintDocumentType::PaymentReceipt,
            [
                'invoice' => [
                    'id' => $tripInvoice->id,
                    'invoice_number' => $tripInvoice->invoice_number,
                    'invoice_date' => $tripInvoice->invoice_date->format('d-m-Y'),
                    'billing_customer_name' => $tripInvoice->billingCustomer?->name,
                    'invoice_total' => $this->freightPresentation->presentAmount($tripInvoice->invoice_total, $maySeeFreight),
                    'balance_due' => $this->freightPresentation->presentAmount($tripInvoice->balance_due, $maySeeFreight),
                    'payment_status' => $tripInvoice->payment_status->value,
                    'source_label' => 'Own Fleet',
                ],
                'payment' => [
                    'id' => $payment->id,
                    'receipt_number' => 'OF-REC-'.strtoupper(substr($payment->id, 0, 8)),
                    'payment_date' => $payment->payment_date->format('d-m-Y'),
                    'payment_mode' => $payment->paymentMode->name ?? '—',
                    'amount_received' => $this->freightPresentation->presentAmount($payment->amount_received, $maySeeFreight),
                    'tds_amount' => $this->freightPresentation->presentAmount($payment->tds_amount, $maySeeFreight),
                    'deduction_amount' => $this->freightPresentation->presentAmount(
                        bcadd(
                            number_format((float) $payment->shortage_damage, 2, '.', ''),
                            number_format((float) $payment->discount, 2, '.', ''),
                            2,
                        ),
                        $maySeeFreight,
                    ),
                    'deduction_reason' => $payment->discount_reason,
                    'settled_amount' => $this->freightPresentation->presentAmount($payment->settlement_amount, $maySeeFreight),
                    'reference_number' => $payment->reference,
                    'remark' => null,
                ],
                'company' => [
                    'name' => $company->name,
                    'gstin' => $company->gstin,
                    'registered_address' => $company->registered_address,
                    'mobile' => $company->mobile,
                    'branch_name' => $branch->name,
                    'logo_url' => $company->logo_file_id !== null
                        ? route('branch.company.logo', absolute: false)
                        : null,
                    'signature_url' => $company->signature_file_id !== null
                        ? route('branch.company.signature', absolute: false)
                        : null,
                ],
                'urls' => [
                    'invoice' => route('branch.trip-invoices.show', [$tripInvoice], absolute: false),
                    'payments' => route('branch.payments.index', absolute: false),
                    'pdf' => route('branch.documents.pdf', ['trip_invoice_payment', $payment->id], absolute: false),
                ],
            ],
            preserveFallbackPage: true,
        );
    }

    public function cancel(Request $request, TripInvoice $tripInvoice, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertTripInvoiceTenant($tripInvoice, $company, $branch);

        $validated = $request->validate([
            'cancellation_remark' => ['required', 'string', 'max:2000'],
        ]);

        $this->invoices->cancel($tripInvoice, $actor, $validated['cancellation_remark']);

        return back()->with('flash.success', 'Invoice cancelled.');
    }

    public function editCharges(Request $request, TripInvoice $tripInvoice, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertTripInvoiceTenant($tripInvoice, $company, $branch);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::INVOICE_EDIT);

        $tripInvoice->load(['charges']);

        if (! $this->invoicePermissions($actor, $company, $branch, $tripInvoice)['can_edit_charges']) {
            abort(403, 'Additional charges cannot be edited.');
        }

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return Inertia::render('branch/trip-invoices/edit-charges', [
            'invoice' => [
                'id' => $tripInvoice->id,
                'invoice_number' => $tripInvoice->invoice_number,
                'charges' => $tripInvoice->charges->map(fn (TripInvoiceCharge $charge) => [
                    'charge_type' => $charge->charge_type->value,
                    'description' => $charge->description,
                    'amount' => $this->freightPresentation->presentAmount($charge->amount, $maySeeFreight),
                ]),
            ],
            'chargeTypeOptions' => $this->chargeOptions(),
            'chargesPreviewUrl' => route('branch.trip-invoices.charges.preview', [$tripInvoice], absolute: false),
            'permissions' => array_merge(
                $this->invoicePermissions($actor, $company, $branch, $tripInvoice),
                ['can_view_freight' => $maySeeFreight],
            ),
            'sampleBanner' => $this->taxInvoiceScreenBanner($company, $branch, $tripInvoice),
        ]);
    }

    /**
     * Server-calculated additional-charge review. Nothing is persisted.
     */
    public function previewCharges(Request $request, TripInvoice $tripInvoice, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertTripInvoiceTenant($tripInvoice, $company, $branch);

        $validated = $request->validate($this->chargeRules());

        try {
            $revision = $this->invoices->previewChargeRevision($tripInvoice, $actor, $validated);
        } catch (TripInvoiceAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripInvoiceConflictException|TripInvoiceDomainException $e) {
            throw ValidationException::withMessages(['charges' => $e->getMessage()]);
        }

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $chargeLabels = array_column($this->chargeOptions(), 'label', 'value');

        return response()->json([
            'charges' => array_map(fn (array $charge): array => [
                'charge_type' => $charge['charge_type']->value,
                'label' => $chargeLabels[$charge['charge_type']->value] ?? $charge['charge_type']->value,
                'description' => $charge['description'],
                'amount' => $this->freightPresentation->presentAmount($charge['amount'], $maySeeFreight),
            ], $revision['charges']),
            'previous' => $this->presentChargeMoney($revision['previous'], $maySeeFreight),
            'revised' => $this->presentChargeMoney($revision['revised'], $maySeeFreight),
        ]);
    }

    public function updateCharges(Request $request, TripInvoice $tripInvoice, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertTripInvoiceTenant($tripInvoice, $company, $branch);

        $validated = $request->validate([
            'edit_remark' => ['required', 'string', 'max:2000'],
            ...$this->chargeRules(),
        ]);

        $this->invoices->updateCharges($tripInvoice, $actor, $validated);

        return redirect()
            ->route('branch.trip-invoices.show', [$tripInvoice])
            ->with('flash.success', 'Additional charges updated.');
    }

    public function destroy(Request $request, TripInvoice $tripInvoice, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertTripInvoiceTenant($tripInvoice, $company, $branch);

        $validated = $request->validate([
            'delete_remark' => ['nullable', 'string', 'max:500'],
        ]);
        $remark = isset($validated['delete_remark']) ? trim((string) $validated['delete_remark']) : null;

        if (! app(UnifiedCustomerInvoiceReadFacade::class)->isLatestAcrossModules(
            $company,
            $branch,
            CustomerInvoiceSource::OwnFleet->value,
            (string) $tripInvoice->id,
        )) {
            throw ValidationException::withMessages([
                'delete_remark' => 'Only the latest unpaid invoice across all modules can be deleted.',
            ]);
        }

        try {
            $this->invoices->softDelete($tripInvoice, $actor, $remark !== '' ? $remark : null);
        } catch (TripInvoiceAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripInvoiceConflictException|TripInvoiceDomainException $e) {
            throw ValidationException::withMessages(['delete_remark' => $e->getMessage()]);
        }

        return redirect()->route('branch.trip-invoices.index')
            ->with('success', 'Invoice deleted.');
    }

    public function storePayment(Request $request, TripInvoice $tripInvoice, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertTripInvoiceTenant($tripInvoice, $company, $branch);

        $validated = $request->validate([
            'payment_date' => ['nullable', 'date'],
            'payment_mode_id' => ['nullable', 'uuid'],
            'reference' => ['nullable', 'string', 'max:128'],
            'amount_received' => ['nullable', 'numeric', 'min:0'],
            'tds_amount' => ['nullable', 'numeric', 'min:0'],
            'shortage_damage' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'discount_reason' => ['nullable', 'string', 'max:1000'],
            'fill_net' => ['nullable', 'boolean'],
        ]);

        $this->payments->record($tripInvoice, $actor, $validated);

        return back()->with('flash.success', 'Payment recorded.');
    }

    public function paymentsIndex(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $canOwnFleetPayments = $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::PAYMENT_VIEW, $company, $branch);
        $canBrokerPayments = $this->capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch);
        $canPartloadPayments = $this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && ($this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch)
                || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_DR_VIEW, $company, $branch));

        if (! $canOwnFleetPayments && ! $canBrokerPayments && ! $canPartloadPayments) {
            abort(403, 'Not authorized to view customer invoice payments.');
        }

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $rows = collect();

        if ($canOwnFleetPayments) {
            $tripRows = TripInvoicePayment::query()
                ->where('company_id', $company->id)
                ->whereHas('invoice', fn ($q) => $q->where('branch_id', $branch->id))
                ->with(['invoice', 'paymentMode'])
                ->orderByDesc('payment_date')
                ->limit(200)
                ->get()
                ->map(fn (TripInvoicePayment $payment): array => [
                    'id' => 'trip:'.$payment->id,
                    'payment_date' => $payment->payment_date->toDateString(),
                    'invoice_number' => $payment->invoice?->invoice_number,
                    'invoice_id' => $payment->trip_invoice_id,
                    'source' => 'own_fleet',
                    'source_label' => 'Own Fleet',
                    'amount_received' => $this->freightPresentation->presentAmount($payment->amount_received, $maySeeFreight),
                    'tds_amount' => $this->freightPresentation->presentAmount($payment->tds_amount, $maySeeFreight),
                    'settlement_amount' => $this->freightPresentation->presentAmount($payment->settlement_amount, $maySeeFreight),
                    'payment_mode' => $payment->paymentMode?->name,
                    'invoice_show_url' => $payment->invoice
                        ? route('branch.trip-invoices.show', [$payment->invoice], absolute: false)
                        : null,
                    'receipt_print_url' => $payment->invoice
                        ? route('branch.trip-invoices.payments.print', [$payment->trip_invoice_id, $payment->id], absolute: false)
                        : null,
                ]);

            $rows = $rows->merge($tripRows);
        }

        // Unified FTL payments persist on BrokerInvoicePayment for both Broker and OwnFleet sources.
        // OwnFleet-only companies must see OwnFleet-sourced rows without Broker Invoice entitlement.
        if ($canBrokerPayments || $canOwnFleetPayments) {
            $brokerRows = BrokerInvoicePayment::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->whereHas('brokerInvoice', fn ($q) => $q->where('branch_id', $branch->id)->whereNull('deleted_at'))
                ->with(['brokerInvoice.lines.lorryReceipt:id,workflow_context'])
                ->orderByDesc('payment_date')
                ->limit(200)
                ->get()
                ->map(function (BrokerInvoicePayment $payment) use ($maySeeFreight, $canBrokerPayments, $canOwnFleetPayments): ?array {
                    $isOwnFleet = $payment->brokerInvoice?->lines->contains(
                        fn ($line): bool => $line->lorryReceipt?->workflow_context?->value === 'own_fleet',
                    ) ?? false;

                    if ($isOwnFleet && ! $canOwnFleetPayments) {
                        return null;
                    }
                    if (! $isOwnFleet && ! $canBrokerPayments) {
                        return null;
                    }

                    $settled = bcadd(
                        number_format((float) $payment->amount_received, 2, '.', ''),
                        bcadd(number_format((float) $payment->tds_amount, 2, '.', ''), number_format((float) $payment->deduction_amount, 2, '.', ''), 2),
                        2,
                    );

                    return [
                        'id' => 'broker:'.$payment->id,
                        'payment_date' => $payment->payment_date?->toDateString(),
                        'invoice_number' => $payment->brokerInvoice?->invoice_number,
                        'invoice_id' => $payment->broker_invoice_id,
                        'source' => $isOwnFleet ? 'own_fleet' : 'broker',
                        'source_label' => $isOwnFleet ? 'Own Fleet' : 'Broker',
                        'amount_received' => $this->freightPresentation->presentAmount($payment->amount_received, $maySeeFreight),
                        'tds_amount' => $this->freightPresentation->presentAmount($payment->tds_amount, $maySeeFreight),
                        'settlement_amount' => $this->freightPresentation->presentAmount($settled, $maySeeFreight),
                        'payment_mode' => $payment->payment_mode,
                        'invoice_show_url' => $payment->brokerInvoice
                            ? route('branch.broker.invoices.show', [$payment->brokerInvoice], absolute: false)
                            : null,
                        'receipt_print_url' => $payment->brokerInvoice
                            ? route('branch.broker.invoices.payments.print', [$payment->broker_invoice_id, $payment->id], absolute: false)
                            : null,
                    ];
                })
                ->filter()
                ->values();

            $rows = $rows->merge($brokerRows);
        }

        if ($canPartloadPayments) {
            $partloadRows = PartloadInvoicePayment::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->whereHas('invoice', fn ($q) => $q->where('branch_id', $branch->id)->whereNull('deleted_at'))
                ->with(['invoice'])
                ->orderByDesc('payment_date')
                ->limit(200)
                ->get()
                ->map(fn (PartloadInvoicePayment $payment): array => [
                    'id' => 'partload:'.$payment->id,
                    'payment_date' => $payment->payment_date->toDateString(),
                    'invoice_number' => $payment->invoice?->invoice_number,
                    'invoice_id' => $payment->partload_invoice_id,
                    'source' => 'partload',
                    'source_label' => 'Partload',
                    'amount_received' => $this->freightPresentation->presentAmount($payment->amount_received, $maySeeFreight),
                    'tds_amount' => $this->freightPresentation->presentAmount($payment->tds_amount, $maySeeFreight),
                    'settlement_amount' => $this->freightPresentation->presentAmount(
                        bcadd(
                            number_format((float) $payment->amount_received, 2, '.', ''),
                            bcadd(number_format((float) $payment->tds_amount, 2, '.', ''), number_format((float) $payment->deduction_amount, 2, '.', ''), 2),
                            2,
                        ),
                        $maySeeFreight,
                    ),
                    'payment_mode' => $payment->payment_mode,
                    'invoice_show_url' => $payment->invoice
                        ? route('branch.partload.invoices.show', [$payment->invoice], absolute: false)
                        : null,
                    'receipt_print_url' => $payment->invoice
                        ? route('branch.partload.invoices.payments.print', [$payment->partload_invoice_id, $payment->id], absolute: false)
                        : null,
                ]);

            $rows = $rows->merge($partloadRows);
        }

        $sorted = $rows
            ->sortByDesc('payment_date')
            ->values()
            ->all();

        return Inertia::render('branch/payments/index', [
            'payments' => $sorted,
            'permissions' => array_merge(
                $this->paymentPermissions($actor, $company, $branch),
                ['can_view_freight' => $maySeeFreight],
            ),
        ]);
    }

    private function assertTripInvoiceTenant(TripInvoice $invoice, Company $company, Branch $branch): void
    {
        if ($invoice->company_id !== $company->id || $invoice->branch_id !== $branch->id) {
            abort(404);
        }
    }

    /**
     * @return array<string, bool>
     */
    private function invoicePermissions(User $actor, Company $company, Branch $branch, ?TripInvoice $invoice = null): array
    {
        $canEdit = $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_EDIT, $company, $branch);
        $canEditCharges = false;

        if ($invoice !== null) {
            $hasPayments = $invoice->relationLoaded('payments')
                ? $invoice->payments->isNotEmpty()
                : $invoice->payments()->exists();

            $canEditCharges = $canEdit
                && $invoice->status === TripInvoiceStatus::Pending
                && $invoice->charges_locked_at === null
                && ! $hasPayments;
        }

        $deletableTarget = $invoice !== null
            ? app(UnifiedCustomerInvoiceReadFacade::class)->latestDeletableInvoiceTarget($actor, $company, $branch)
            : null;
        $canDeleteLatest = $invoice !== null
            && $deletableTarget !== null
            && $deletableTarget['source'] === CustomerInvoiceSource::OwnFleet->value
            && $deletableTarget['id'] === (string) $invoice->id;

        return [
            'can_view' => $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch),
            'can_create' => $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_CREATE, $company, $branch),
            'can_edit_charges' => $canEditCharges,
            'can_cancel' => $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_CANCEL, $company, $branch),
            'can_delete' => $canDeleteLatest,
            'can_print' => $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_PRINT, $company, $branch),
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function paymentPermissions(User $actor, Company $company, Branch $branch): array
    {
        $canOwnFleet = $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::PAYMENT_VIEW, $company, $branch);
        $canBroker = $this->capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch);
        $canPartload = $this->capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && ($this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch)
                || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_DR_VIEW, $company, $branch));

        return [
            'can_view_payments' => $canOwnFleet || $canBroker || $canPartload,
            'can_record_payment' => $this->authorizer->allowsCustomer($actor, PermissionCodes::PAYMENT_CREATE, $company, $branch),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentInvoiceDetail(TripInvoice $invoice, bool $maySeeFreight): array
    {
        $snapshot = is_array($invoice->gst_rate_snapshot) ? $invoice->gst_rate_snapshot : [];
        $cgstAmount = (string) ($snapshot['cgst_amount'] ?? '0.00');
        $sgstAmount = (string) ($snapshot['sgst_amount'] ?? '0.00');
        $igstAmount = (string) ($snapshot['igst_amount'] ?? '0.00');

        $payload = [
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->invoice_date->format('d-m-Y'),
            'invoice_type' => $invoice->invoice_type->value,
            'particulars_mode' => $invoice->particulars_mode->value,
            'status' => $invoice->status->value,
            'payment_status' => $invoice->payment_status->value,
            'workflow_state' => $invoice->workflow_state,
            'charges_locked_at' => $invoice->charges_locked_at?->toIso8601String(),
            'billing_customer' => $invoice->billingCustomer ? [
                'id' => $invoice->billingCustomer->id,
                'name' => $invoice->billingCustomer->name,
                'gstin' => $invoice->billingCustomer->gstin,
                'pan' => $invoice->billingCustomer->pan,
                'address' => $invoice->billingCustomer->address,
                'city' => $invoice->billingCustomer->city,
                'state' => $invoice->billingCustomer->state,
                'contact_number' => $invoice->billingCustomer->contact_number,
            ] : null,
            'base_freight_total' => (string) $invoice->base_freight_total,
            'additional_charges_total' => (string) $invoice->additional_charges_total,
            'taxable_total' => (string) $invoice->taxable_total,
            'gst_amount' => (string) $invoice->gst_amount,
            'cgst_amount' => $cgstAmount,
            'sgst_amount' => $sgstAmount,
            'igst_amount' => $igstAmount,
            'cgst_rate' => $this->snapshotRate($snapshot, 'cgst_rate'),
            'sgst_rate' => $this->snapshotRate($snapshot, 'sgst_rate'),
            'igst_rate' => $this->snapshotRate($snapshot, 'igst_rate'),
            'gst_rate_percent' => $this->snapshotRate($snapshot, 'rate_percent'),
            'supply_type' => $snapshot['supply_type'] ?? null,
            'tax_liability' => $snapshot['tax_liability'] ?? null,
            'invoice_total' => (string) $invoice->invoice_total,
            'amount_received_total' => (string) $invoice->amount_received_total,
            'tds_received_total' => (string) $invoice->tds_received_total,
            'deductions_total' => (string) $invoice->deductions_total,
            'settlement_total' => (string) $invoice->settlement_total,
            'balance_due' => (string) $invoice->balance_due,
            'invoice_tds_rate_percent' => (string) $invoice->invoice_tds_rate_percent,
            'tds_basis_freight' => (string) $invoice->tds_basis_freight,
            'gst_rate_snapshot' => $invoice->gst_rate_snapshot,
            'lines' => $invoice->lines->map(function (TripInvoiceLine $line) use ($maySeeFreight): array {
                $lr = $line->lorryReceipt;
                $firstGoods = $lr?->goodsRows->first();
                $chargedKg = $lr !== null
                    ? $lr->goodsRows->sum(fn ($row): float => (float) ($row->charged_weight ?? 0))
                    : 0.0;

                return [
                    'id' => $line->id,
                    'lr_number' => $line->lr_number,
                    'lr_date' => $lr?->lr_date?->format('d-m-Y'),
                    'consignor_name' => $lr?->consignor?->name,
                    'consignee_name' => $lr?->consignee?->name,
                    'from_station' => $lr !== null ? ($lr->fromStation->name ?? $lr->from_text) : null,
                    'to_station' => $lr !== null ? ($lr->toStation->name ?? $lr->to_text) : null,
                    'vehicle_registration' => $lr?->vehicle?->registration_number,
                    'driver_name' => $lr?->driver?->name,
                    'trip_type' => $line->trip?->trip_type,
                    'pickup_date' => $line->trip?->departure_at?->format('d-m-Y'),
                    'delivery_date' => $line->trip?->actual_arrival_at?->format('d-m-Y'),
                    'goods_label' => filled($firstGoods?->goods_description)
                        ? (string) $firstGoods->goods_description
                        : $firstGoods?->goodsType?->name,
                    'weight_kg' => $chargedKg > 0 ? number_format($chargedKg, 3, '.', '') : null,
                    'base_freight' => $this->freightPresentation->presentAmount($line->base_freight, $maySeeFreight),
                ];
            })->values()->all(),
            'charges' => $invoice->charges->map(fn (TripInvoiceCharge $charge) => [
                'charge_type' => $charge->charge_type->value,
                'description' => $charge->description,
                'amount' => $this->freightPresentation->presentAmount($charge->amount, $maySeeFreight),
            ])->values()->all(),
            'payments' => $invoice->payments->map(fn (TripInvoicePayment $payment) => [
                'id' => $payment->id,
                'payment_date' => $payment->payment_date->format('d-m-Y'),
                'amount_received' => $this->freightPresentation->presentAmount($payment->amount_received, $maySeeFreight),
                'tds_amount' => $this->freightPresentation->presentAmount($payment->tds_amount, $maySeeFreight),
                'shortage_damage' => $this->freightPresentation->presentAmount($payment->shortage_damage, $maySeeFreight),
                'discount' => $this->freightPresentation->presentAmount($payment->discount, $maySeeFreight),
                'discount_reason' => $payment->discount_reason,
                'settlement_amount' => $this->freightPresentation->presentAmount($payment->settlement_amount, $maySeeFreight),
                'reference' => $payment->reference,
                'payment_mode' => $payment->paymentMode?->name,
                'print_url' => route('branch.trip-invoices.payments.print', [$invoice->id, $payment->id], absolute: false),
            ])->values()->all(),
        ];

        return $this->freightPresentation->redactKeys($payload, [
            'base_freight_total',
            'additional_charges_total',
            'taxable_total',
            'gst_amount',
            'cgst_amount',
            'sgst_amount',
            'igst_amount',
            'invoice_total',
            'amount_received_total',
            'tds_received_total',
            'deductions_total',
            'settlement_total',
            'balance_due',
            'tds_basis_freight',
        ], $maySeeFreight);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function snapshotRate(array $snapshot, string $key): ?string
    {
        $value = $snapshot[$key] ?? null;
        if (! is_scalar($value) || $value === '') {
            return null;
        }

        return (string) $value;
    }

    /**
     * @param  array{additional_charges_total: numeric-string, taxable_total: numeric-string, gst_amount: numeric-string, invoice_total: numeric-string, gst_rate_snapshot: array<string, mixed>|null}  $money
     * @return array<string, mixed>
     */
    private function presentChargeMoney(array $money, bool $maySeeFreight): array
    {
        $snapshot = is_array($money['gst_rate_snapshot']) ? $money['gst_rate_snapshot'] : [];
        $amount = fn (mixed $value): ?string => $this->freightPresentation->presentAmount($value, $maySeeFreight);

        return [
            'additional_charges_total' => $amount($money['additional_charges_total']),
            'taxable_total' => $amount($money['taxable_total']),
            'gst_amount' => $amount($money['gst_amount']),
            'cgst_amount' => $amount($snapshot['cgst_amount'] ?? '0.00'),
            'sgst_amount' => $amount($snapshot['sgst_amount'] ?? '0.00'),
            'igst_amount' => $amount($snapshot['igst_amount'] ?? '0.00'),
            'invoice_total' => $amount($money['invoice_total']),
            'gst_rate_percent' => $this->snapshotRate($snapshot, 'rate_percent'),
            'cgst_rate' => $this->snapshotRate($snapshot, 'cgst_rate'),
            'sgst_rate' => $this->snapshotRate($snapshot, 'sgst_rate'),
            'igst_rate' => $this->snapshotRate($snapshot, 'igst_rate'),
            'supply_type' => $snapshot['supply_type'] ?? null,
            'tax_liability' => $snapshot['tax_liability'] ?? null,
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function chargeRules(): array
    {
        return [
            'charges' => ['nullable', 'array'],
            'charges.*.charge_type' => ['required_with:charges', 'string'],
            'charges.*.description' => ['required_with:charges', 'string', 'max:255'],
            'charges.*.amount' => ['required_with:charges', 'numeric', 'min:0.01'],
        ];
    }

    /**
     * Confirmation payload in the unified FTL invoice shape so the review reuses its summary.
     *
     * @param  TripInvoiceDraft  $draft
     * @return array<string, mixed>
     */
    private function presentDraft(array $draft, bool $maySeeFreight): array
    {
        $receipts = EloquentCollection::make(array_column($draft['lines'], 'receipt'))
            ->load(['goodsRows', 'fromStation', 'toStation']);
        EloquentCollection::make(array_column($draft['lines'], 'trip'))->load('vehicle');
        $chargeLabels = array_column($this->chargeOptions(), 'label', 'value');

        $chargedWeight = '0.000';
        $bilties = [];
        foreach ($draft['lines'] as $index => $line) {
            $receipt = $receipts[$index];
            $weight = $receipt->goodsRows->reduce(
                fn (string $sum, LrGoodsRow $row): string => bcadd($sum, number_format((float) $row->charged_weight, 3, '.', ''), 3),
                '0.000',
            );
            $chargedWeight = bcadd($chargedWeight, $weight, 3);
            $bilties[] = [
                'id' => $receipt->id,
                'lr_number' => $receipt->lr_number,
                'lr_date' => $receipt->lr_date?->toDateString(),
                'vehicle_number' => $line['trip']->vehicle?->registration_number,
                'from' => $receipt->fromStation->name ?? $receipt->from_text,
                'to' => $receipt->toStation->name ?? $receipt->to_text,
                'charged_weight_kg' => $weight,
                'freight' => $this->freightPresentation->presentAmount($line['base_freight'], $maySeeFreight),
            ];
        }

        return [
            'customer' => $this->ftlPresentation->customer($draft['customer']),
            'bilties' => $bilties,
            'charges' => array_map(fn (array $charge): array => [
                'label' => $chargeLabels[$charge['charge_type']->value],
                'description' => $charge['description'],
                'amount' => $this->freightPresentation->presentAmount($charge['amount'], $maySeeFreight),
            ], $draft['charges']),
            'totals' => $this->ftlPresentation->totals([
                'bilty_count' => count($bilties),
                'charged_weight_kg' => $chargedWeight,
                'freight_total' => $draft['base_freight_total'],
                'charges_total' => '0.00',
                'invoice_charges_total' => $draft['additional_charges_total'],
                'deduction_total' => '0.00',
                'taxable_total' => $draft['taxable_total'],
                'gst_amount' => $draft['gst_amount'],
                'round_off' => '0.00',
                'invoice_total' => $draft['invoice_total'],
                'gst_rate_snapshot' => $draft['gst_rate_snapshot'] ?? [],
            ], $maySeeFreight),
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function chargeOptions(): array
    {
        return collect(TripInvoiceChargeType::cases())->map(fn (TripInvoiceChargeType $type): array => [
            'value' => $type->value,
            'label' => match ($type) {
                TripInvoiceChargeType::Detention => 'Detention',
                TripInvoiceChargeType::Demurrage => 'Demurrage',
                TripInvoiceChargeType::Halting => 'Halting',
                TripInvoiceChargeType::LoadingSurcharge => 'Loading surcharge',
                TripInvoiceChargeType::Other => 'Other',
            },
        ])->values()->all();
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

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if (! $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)) {
            abort(403, $this->capabilities->denyMessage($company, CompanyCapabilities::OWNFLEET_INVOICES));
        }

        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            abort(403);
        }
    }
}
