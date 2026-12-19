<?php

declare(strict_types=1);

namespace App\Domains\Consignment\QuickBilty;

use App\Domains\Broker\Enums\BrokerDeliveryStatus;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\QuickBilty\Enums\LifecycleStageStatus;
use App\Domains\Consignment\QuickBilty\Enums\PartloadQuickPath;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Models\BrokerInvoice;
use App\Models\LorryReceipt;
use App\Models\PartloadMainChallan;
use App\Models\Trip;
use Illuminate\Support\Collection;

/**
 * Derives a business-model-specific lifecycle timeline from existing records.
 */
final class BiltyLifecycleProjector
{
    public function __construct(
        private readonly PartloadQuickPathResolver $partloadPathResolver = new PartloadQuickPathResolver,
    ) {}

    /**
     * @return array{
     *     stages: list<array{key: string, label: string, status: string, status_label: string, detail: string|null}>,
     *     path: string|null
     * }
     */
    public function project(LorryReceipt $lr): array
    {
        $context = $lr->workflow_context instanceof LrWorkflowContext
            ? $lr->workflow_context
            : LrWorkflowContext::from((string) $lr->workflow_context);

        $partloadPath = $context === LrWorkflowContext::Partload
            ? $this->partloadPathResolver->resolve($lr)
            : null;

        $stages = match ($context) {
            LrWorkflowContext::OwnFleet => $this->ownFleetStages($lr),
            LrWorkflowContext::Broker => $this->brokerStages($lr),
            LrWorkflowContext::Partload => $this->partloadStages($lr, $partloadPath),
        };

        $visible = array_values(array_filter(
            $stages,
            static fn (array $stage): bool => $stage['status'] !== LifecycleStageStatus::NotApplicable->value,
        ));

        return [
            'stages' => $visible,
            'path' => $partloadPath?->value,
        ];
    }

    /**
     * @return list<array{key: string, label: string, status: string, status_label: string, detail: string|null}>
     */
    private function ownFleetStages(LorryReceipt $lr): array
    {
        $status = $this->lrStatus($lr);
        $trip = $this->resolveTrip($lr);
        $tripStatus = $trip?->status instanceof TripStatus
            ? $trip->status
            : ($trip !== null ? TripStatus::tryFrom((string) $trip->status) : null);

        $invoices = $this->activeInvoices($lr);
        $paymentStatus = $this->aggregatePaymentStatus($invoices);

        $cancelled = $status === LrStatus::Cancelled
            || $tripStatus === TripStatus::Cancelled;

        // OwnFleet: bilty/vehicle/driver/route exist at create — not separate lifecycle stages.
        // Lifecycle tracks bilty status (not trip wording): expenses → delivery/POD → invoice → settlement.
        return [
            $this->stage(
                'expenses',
                'Expenses & advances',
                $this->expensesStatus($trip, $tripStatus, $cancelled),
                $this->expensesDetail($trip),
            ),
            $this->stage(
                'delivery',
                'Delivery / POD',
                match (true) {
                    $cancelled => LifecycleStageStatus::Cancelled,
                    in_array($status, [LrStatus::Delivered, LrStatus::Invoiced], true) => LifecycleStageStatus::Completed,
                    $status === LrStatus::InProgress => LifecycleStageStatus::InProgress,
                    default => LifecycleStageStatus::Pending,
                },
                $lr->delivered_at?->toDateTimeString(),
            ),
            $this->stage(
                'invoice',
                'Customer invoice',
                $this->invoiceStageStatus($invoices, $status, $cancelled),
                $this->invoiceStageDetail($invoices),
            ),
            $this->stage(
                'settlement',
                'Payment / outstanding',
                $this->paymentStageStatus($paymentStatus, $invoices, $cancelled),
                $this->paymentStageDetail($paymentStatus, $invoices),
            ),
        ];
    }

    /**
     * @return list<array{key: string, label: string, status: string, status_label: string, detail: string|null}>
     */
    private function brokerStages(LorryReceipt $lr): array
    {
        $status = $this->lrStatus($lr);
        $hire = $lr->lorryHire;
        $hireStatus = $hire?->status instanceof LorryHireStatus
            ? $hire->status
            : ($hire !== null ? LorryHireStatus::tryFrom((string) $hire->status) : null);
        $delivery = $lr->delivery;
        $deliveryStatus = $delivery?->status instanceof BrokerDeliveryStatus
            ? $delivery->status
            : ($delivery !== null ? BrokerDeliveryStatus::tryFrom((string) $delivery->status) : null);
        $invoices = $this->activeInvoices($lr);
        $paymentStatus = $this->aggregatePaymentStatus($invoices);
        $vouchers = $hire?->relationLoaded('vouchers') ? $hire->vouchers : collect();
        $adjustments = $hire?->relationLoaded('adjustments') ? $hire->adjustments : collect();
        $cancelled = $status === LrStatus::Cancelled || $hireStatus === LorryHireStatus::Cancelled;

        return [
            $this->stage(
                'hire',
                'Lorry hire / transporter',
                match (true) {
                    $hireStatus === LorryHireStatus::Cancelled => LifecycleStageStatus::Cancelled,
                    $hire !== null => LifecycleStageStatus::Completed,
                    $cancelled => LifecycleStageStatus::Cancelled,
                    default => LifecycleStageStatus::Pending,
                },
                $hire?->hire_number,
            ),
            $this->stage(
                'transporter_freight',
                'Transporter freight',
                match (true) {
                    $hire === null => LifecycleStageStatus::Pending,
                    $cancelled => LifecycleStageStatus::Cancelled,
                    default => LifecycleStageStatus::Completed,
                },
                $hire?->freight_total !== null ? (string) $hire->freight_total : null,
            ),
            $this->stage(
                'vouchers',
                'Advances & vouchers',
                $this->voucherStageStatus($vouchers, $hire !== null, $cancelled),
                $vouchers->isEmpty() ? null : $vouchers->count().' voucher(s)',
            ),
            $this->stage(
                'delivery',
                'Delivery / Memo / POD',
                match (true) {
                    $cancelled => LifecycleStageStatus::Cancelled,
                    $deliveryStatus === BrokerDeliveryStatus::Delivered
                        || in_array($status, [LrStatus::Delivered, LrStatus::Invoiced], true) => LifecycleStageStatus::Completed,
                    $hire !== null => LifecycleStageStatus::Pending,
                    default => LifecycleStageStatus::Pending,
                },
                $this->brokerDeliveryDetail($delivery),
            ),
            $this->stage(
                'adjustments',
                'Shortage & other',
                $this->brokerShortageStageStatus(
                    $adjustments,
                    $status,
                    $deliveryStatus,
                    $cancelled,
                ),
                $adjustments->isEmpty() ? null : $adjustments->count().' adjustment(s)',
            ),
            $this->stage(
                'invoice',
                'Customer invoice',
                $this->invoiceStageStatus($invoices, $status, $cancelled),
                $this->invoiceStageDetail($invoices),
            ),
            $this->stage(
                'settlement',
                'Receivables & payables',
                $this->paymentStageStatus($paymentStatus, $invoices, $cancelled),
                $this->paymentStageDetail($paymentStatus, $invoices),
            ),
        ];
    }

    /**
     * Path-specific Partload lifecycle (dynamic — only stages for the active path).
     *
     * @return list<array{key: string, label: string, status: string, status_label: string, detail: string|null}>
     */
    private function partloadStages(LorryReceipt $lr, PartloadQuickPath $path): array
    {
        $analysis = $this->partloadPathResolver->analyze($lr);
        $status = $this->lrStatus($lr);
        $cancelled = $status === LrStatus::Cancelled;
        $term = $lr->freight_payment_term instanceof PartloadFreightPaymentTerm
            ? $lr->freight_payment_term
            : PartloadFreightPaymentTerm::tryFrom((string) ($lr->freight_payment_term ?? ''));
        $challanLines = $analysis['challan_lines'];
        $inwardLines = $analysis['inward_lines'];
        $mainChallan = $analysis['main_challan'];
        $hasDispatch = $analysis['has_dispatch'];
        $dr = $lr->partloadDeliveryReceipt;
        $invoices = $this->activeInvoices($lr);
        $paymentStatus = $this->aggregatePaymentStatus($invoices);
        $tbb = $term === PartloadFreightPaymentTerm::ToBeBilled;
        $includeMain = $path === PartloadQuickPath::DirectMain
            || ($path === PartloadQuickPath::InwardForward && $mainChallan !== null);

        $stages = [
            $this->stage(
                'bilty',
                'Bilty created',
                $cancelled ? LifecycleStageStatus::Cancelled : LifecycleStageStatus::Completed,
                $lr->lr_number,
            ),
        ];

        if ($path->usesInward()) {
            $stages[] = $this->stage(
                'inward',
                'Inward',
                match (true) {
                    $cancelled => LifecycleStageStatus::Cancelled,
                    $inwardLines->isNotEmpty() => LifecycleStageStatus::Completed,
                    default => LifecycleStageStatus::Pending,
                },
                $inwardLines->isEmpty()
                    ? null
                    : $inwardLines->count().' inward line(s)',
            );
        }

        if ($path === PartloadQuickPath::InwardForward) {
            $stages[] = $this->stage(
                'forward',
                'Forward',
                match (true) {
                    $cancelled => LifecycleStageStatus::Cancelled,
                    $analysis['has_forward'] => LifecycleStageStatus::Completed,
                    default => LifecycleStageStatus::Pending,
                },
                $analysis['has_forward'] ? 'Forward disposition' : null,
            );
        }

        if ($path === PartloadQuickPath::InwardDelivery) {
            $stages[] = $this->stage(
                'pending_delivery',
                'Pending delivery',
                match (true) {
                    $cancelled => LifecycleStageStatus::Cancelled,
                    $dr !== null => LifecycleStageStatus::Completed,
                    $analysis['has_delivery_disposition'] => LifecycleStageStatus::InProgress,
                    default => LifecycleStageStatus::Pending,
                },
                $analysis['has_delivery_disposition'] ? 'Marked for local delivery' : null,
            );
            $stages[] = $this->stage(
                'delivery',
                'Delivery',
                match (true) {
                    $cancelled => LifecycleStageStatus::Cancelled,
                    $dr !== null => LifecycleStageStatus::Completed,
                    default => LifecycleStageStatus::Pending,
                },
                $dr?->dr_number,
            );
        }

        if ($path->usesChallan()) {
            $mainStatus = $includeMain
                ? $this->mainChallanDispatchStatus($mainChallan, $cancelled)
                : null;
            $stages[] = $this->stage(
                'challan',
                $includeMain ? 'Challan' : 'Challan dispatch',
                match (true) {
                    $cancelled => LifecycleStageStatus::Cancelled,
                    $includeMain && $mainStatus === LifecycleStageStatus::Completed => LifecycleStageStatus::Completed,
                    $includeMain && $challanLines->isNotEmpty() => LifecycleStageStatus::InProgress,
                    $hasDispatch => LifecycleStageStatus::Completed,
                    $challanLines->isNotEmpty() => LifecycleStageStatus::InProgress,
                    default => LifecycleStageStatus::Pending,
                },
                $challanLines->map(fn ($line) => $line->challan?->challan_number)->filter()->unique()->implode(', ') ?: null,
            );

            if ($includeMain) {
                $stages[] = $this->stage(
                    'main_challan',
                    'Main challan dispatch',
                    $mainStatus ?? LifecycleStageStatus::Pending,
                    $mainChallan?->main_challan_number ?? $mainChallan?->challan_number,
                );
            }
        }

        // Invoice applies on challan paths and on inward-delivery when term is TBB.
        $stages[] = $this->stage(
            'invoice',
            'Invoice',
            match (true) {
                ! $tbb => LifecycleStageStatus::NotApplicable,
                default => $this->invoiceStageStatus($invoices, $status, $cancelled),
            },
            $tbb ? $this->invoiceStageDetail($invoices) : null,
        );

        $stages[] = $this->stage(
            'settlement',
            'Payment',
            match (true) {
                $cancelled => LifecycleStageStatus::Cancelled,
                $term === PartloadFreightPaymentTerm::Foc,
                $term === PartloadFreightPaymentTerm::Paid => LifecycleStageStatus::Completed,
                $term === PartloadFreightPaymentTerm::ToPay => ($dr !== null || in_array($status, [LrStatus::Delivered, LrStatus::Invoiced], true)
                    ? LifecycleStageStatus::Completed
                    : LifecycleStageStatus::Pending),
                $tbb => $this->paymentStageStatus($paymentStatus, $invoices, $cancelled),
                default => LifecycleStageStatus::Pending,
            },
            $term?->value,
        );

        return $stages;
    }

    private function mainChallanDispatchStatus(?PartloadMainChallan $main, bool $cancelled): LifecycleStageStatus
    {
        if ($cancelled) {
            return LifecycleStageStatus::Cancelled;
        }
        if ($main === null) {
            return LifecycleStageStatus::Pending;
        }

        $status = $main->status instanceof PartloadMainChallanStatus
            ? $main->status
            : PartloadMainChallanStatus::tryFrom((string) $main->status);

        return match (true) {
            $status === PartloadMainChallanStatus::Cancelled => LifecycleStageStatus::Cancelled,
            $status === PartloadMainChallanStatus::Dispatched || $main->dispatched_at !== null => LifecycleStageStatus::Completed,
            $status === PartloadMainChallanStatus::Created => LifecycleStageStatus::InProgress,
            default => LifecycleStageStatus::Pending,
        };
    }

    /**
     * @return array{key: string, label: string, status: string, status_label: string, detail: string|null}
     */
    private function stage(string $key, string $label, LifecycleStageStatus $status, ?string $detail): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'status' => $status->value,
            'status_label' => $status->label(),
            'detail' => $detail !== null && trim($detail) !== '' ? $detail : null,
        ];
    }

    private function lrStatus(LorryReceipt $lr): LrStatus
    {
        return $lr->status instanceof LrStatus
            ? $lr->status
            : LrStatus::from((string) $lr->status);
    }

    private function resolveTrip(LorryReceipt $lr): ?Trip
    {
        return $lr->linkedTrip ?? $lr->trip;
    }

    /**
     * @return Collection<int, BrokerInvoice>
     */
    private function activeInvoices(LorryReceipt $lr): Collection
    {
        if (! $lr->relationLoaded('brokerInvoiceLines')) {
            return collect();
        }

        return $lr->brokerInvoiceLines
            ->filter(static fn ($line): bool => $line->deleted_at === null)
            ->map(static fn ($line) => $line->brokerInvoice)
            ->filter(static function ($invoice): bool {
                if (! $invoice instanceof BrokerInvoice || $invoice->deleted_at !== null) {
                    return false;
                }
                $status = $invoice->status instanceof BrokerInvoiceStatus
                    ? $invoice->status
                    : BrokerInvoiceStatus::tryFrom((string) $invoice->status);

                return $status !== BrokerInvoiceStatus::Cancelled;
            })
            ->unique('id')
            ->values();
    }

    /**
     * @param  Collection<int, BrokerInvoice>  $invoices
     */
    private function aggregatePaymentStatus(Collection $invoices): ?BrokerInvoicePaymentStatus
    {
        if ($invoices->isEmpty()) {
            return null;
        }

        $statuses = $invoices->map(function (BrokerInvoice $invoice): BrokerInvoicePaymentStatus {
            return $invoice->payment_status instanceof BrokerInvoicePaymentStatus
                ? $invoice->payment_status
                : BrokerInvoicePaymentStatus::from((string) $invoice->payment_status);
        });

        if ($statuses->every(fn (BrokerInvoicePaymentStatus $s): bool => $s === BrokerInvoicePaymentStatus::Paid)) {
            return BrokerInvoicePaymentStatus::Paid;
        }
        if ($statuses->contains(BrokerInvoicePaymentStatus::Partial)
            || $statuses->contains(BrokerInvoicePaymentStatus::Paid)) {
            return BrokerInvoicePaymentStatus::Partial;
        }

        return BrokerInvoicePaymentStatus::Unpaid;
    }

    private function expensesStatus(?Trip $trip, ?TripStatus $tripStatus, bool $cancelled): LifecycleStageStatus
    {
        if ($cancelled) {
            return LifecycleStageStatus::Cancelled;
        }
        if ($trip === null) {
            return LifecycleStageStatus::Pending;
        }
        // Delivered / completed bilty implies expense stage closed (recorded or none required).
        if ($tripStatus === TripStatus::Completed) {
            return LifecycleStageStatus::Completed;
        }
        $count = $trip->relationLoaded('expenses') ? $trip->expenses->count() : 0;
        $hasAdvance = $trip->planned_driver_advance !== null
            && bccomp((string) $trip->planned_driver_advance, '0', 2) === 1;

        return match (true) {
            $count > 0 || $hasAdvance => LifecycleStageStatus::Completed,
            default => LifecycleStageStatus::Pending,
        };
    }

    private function expensesDetail(?Trip $trip): ?string
    {
        if ($trip === null) {
            return null;
        }
        $count = $trip->relationLoaded('expenses') ? $trip->expenses->count() : 0;
        $advance = $trip->planned_driver_advance;

        return collect([
            $count > 0 ? $count.' expense(s)' : null,
            $advance !== null && bccomp((string) $advance, '0', 2) === 1 ? 'Advance '.$advance : null,
        ])->filter()->implode(' · ') ?: null;
    }

    /**
     * @param  Collection<int, BrokerInvoice>  $invoices
     */
    private function invoiceStageStatus(Collection $invoices, LrStatus $status, bool $cancelled): LifecycleStageStatus
    {
        return match (true) {
            $cancelled => LifecycleStageStatus::Cancelled,
            $invoices->isNotEmpty() || $status === LrStatus::Invoiced => LifecycleStageStatus::Completed,
            in_array($status, [LrStatus::Delivered, LrStatus::InProgress], true) => LifecycleStageStatus::Pending,
            default => LifecycleStageStatus::Pending,
        };
    }

    /**
     * @param  Collection<int, BrokerInvoice>  $invoices
     */
    private function invoiceStageDetail(Collection $invoices): ?string
    {
        if ($invoices->isEmpty()) {
            return null;
        }

        return $invoices->pluck('invoice_number')->filter()->implode(', ');
    }

    /**
     * @param  Collection<int, BrokerInvoice>  $invoices
     */
    private function paymentStageStatus(?BrokerInvoicePaymentStatus $paymentStatus, Collection $invoices, bool $cancelled): LifecycleStageStatus
    {
        return match (true) {
            $cancelled => LifecycleStageStatus::Cancelled,
            $invoices->isEmpty() => LifecycleStageStatus::Pending,
            $paymentStatus === BrokerInvoicePaymentStatus::Paid => LifecycleStageStatus::Completed,
            $paymentStatus === BrokerInvoicePaymentStatus::Partial => LifecycleStageStatus::Partial,
            default => LifecycleStageStatus::Pending,
        };
    }

    /**
     * @param  Collection<int, BrokerInvoice>  $invoices
     */
    private function paymentStageDetail(?BrokerInvoicePaymentStatus $paymentStatus, Collection $invoices): ?string
    {
        if ($invoices->isEmpty()) {
            return null;
        }

        return $paymentStatus?->value;
    }

    /**
     * Shortage & other appears only after Delivery/POD; invoiced auto-completes.
     *
     * @param  Collection<int, mixed>  $adjustments
     */
    private function brokerShortageStageStatus(
        Collection $adjustments,
        LrStatus $status,
        ?BrokerDeliveryStatus $deliveryStatus,
        bool $cancelled,
    ): LifecycleStageStatus {
        if ($cancelled) {
            return LifecycleStageStatus::Cancelled;
        }

        if ($status === LrStatus::Invoiced) {
            return LifecycleStageStatus::Completed;
        }

        if ($adjustments->isNotEmpty()) {
            return LifecycleStageStatus::Completed;
        }

        $deliveryComplete = $deliveryStatus === BrokerDeliveryStatus::Delivered
            || $status === LrStatus::Delivered;

        if (! $deliveryComplete) {
            return LifecycleStageStatus::NotApplicable;
        }

        return LifecycleStageStatus::Pending;
    }

    /**
     * @param  Collection<int, mixed>  $vouchers
     */
    private function voucherStageStatus(Collection $vouchers, bool $hireExists, bool $cancelled): LifecycleStageStatus
    {
        if ($cancelled) {
            return LifecycleStageStatus::Cancelled;
        }
        if (! $hireExists) {
            return LifecycleStageStatus::Pending;
        }
        if ($vouchers->isEmpty()) {
            return LifecycleStageStatus::Pending;
        }

        $allPaid = $vouchers->every(function ($voucher): bool {
            $status = $voucher->status instanceof VoucherStatus
                ? $voucher->status
                : VoucherStatus::tryFrom((string) $voucher->status);

            return $status === VoucherStatus::Paid;
        });

        return $allPaid ? LifecycleStageStatus::Completed : LifecycleStageStatus::Partial;
    }

    private function brokerDeliveryDetail(mixed $delivery): ?string
    {
        if ($delivery === null) {
            return null;
        }

        return collect([
            filled($delivery->memo_number) ? 'Memo '.$delivery->memo_number : null,
            filled($delivery->pod_number) ? 'POD '.$delivery->pod_number : null,
        ])->filter()->implode(' · ') ?: null;
    }
}
