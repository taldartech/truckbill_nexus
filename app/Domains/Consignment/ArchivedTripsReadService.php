<?php

namespace App\Domains\Consignment;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleet\Trip\TripService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\Trip;
use App\Support\Audit\ArchivedAuditLookup;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Money\DecimalMoney;
use App\Support\Time\CompanyBusinessClock;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Read-only archived operations query combining soft-deleted OwnFleet Trips
 * and soft-deleted Broker LorryReceipts (and their linked soft-deleted Lorry Hires).
 */
final class ArchivedTripsReadService
{
    public const SOURCE_OWN_FLEET = 'own_fleet';

    public const SOURCE_BROKER = 'broker';

    public const SOURCE_PARTLOAD = 'partload';

    public function __construct(
        private readonly TripService $trips,
        private readonly ArchivedAuditLookup $auditLookup,
    ) {}

    /**
     * @param  Closure(Trip, ?array{deleted_by_name: string|null, remark: string|null, audited_at: Carbon|null}, string): array<string, mixed>  $mapOwnFleetTrip
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function search(
        Company $company,
        Branch $branch,
        bool $includeOwnFleet,
        bool $includeBroker,
        Closure $mapOwnFleetTrip,
        bool $maySeeFreight,
        ?string $workflow = null,
        ?string $status = null,
        ?string $query = null,
        ?string $fromDate = null,
        ?string $toDate = null,
        int $perPage = 15,
        int $page = 1,
        bool $includePartload = false,
    ): LengthAwarePaginator {
        $workflowFilter = $workflow !== null ? trim($workflow) : '';
        $useOwnFleet = $includeOwnFleet && ($workflowFilter === '' || $workflowFilter === self::SOURCE_OWN_FLEET);
        $useBroker = $includeBroker && ($workflowFilter === '' || $workflowFilter === self::SOURCE_BROKER);
        $usePartload = $includePartload && ($workflowFilter === '' || $workflowFilter === self::SOURCE_PARTLOAD);

        $fromYmd = $fromDate !== null && trim($fromDate) !== '' ? trim($fromDate) : null;
        $toYmd = $toDate !== null && trim($toDate) !== '' ? trim($toDate) : null;
        if ($fromYmd !== null && $toYmd !== null && $fromYmd > $toYmd) {
            throw ValidationException::withMessages(['to_date' => 'To date cannot be earlier than from date.']);
        }

        $queries = [];
        if ($useOwnFleet) {
            $ownFleetSource = self::SOURCE_OWN_FLEET;
            $queries[] = $this->trips->buildArchivedSearchQuery(
                company: $company,
                branch: $branch,
                status: $status,
                query: $query,
                fromDate: $fromYmd,
                toDate: $toYmd,
            )
                ->select(['id', DB::raw("'{$ownFleetSource}' as source"), 'deleted_at', 'created_at'])
                ->toBase();
        }

        if ($useBroker) {
            $brokerSource = self::SOURCE_BROKER;
            $queries[] = $this->buildLrArchivedQuery(
                company: $company,
                branch: $branch,
                context: LrWorkflowContext::Broker,
                status: $status,
                query: $query,
                fromDate: $fromYmd,
                toDate: $toYmd,
            )
                ->select(['id', DB::raw("'{$brokerSource}' as source"), 'deleted_at', 'created_at'])
                ->toBase();
        }

        if ($usePartload) {
            $partloadSource = self::SOURCE_PARTLOAD;
            $queries[] = $this->buildLrArchivedQuery(
                company: $company,
                branch: $branch,
                context: LrWorkflowContext::Partload,
                status: $status,
                query: $query,
                fromDate: $fromYmd,
                toDate: $toYmd,
            )
                ->select(['id', DB::raw("'{$partloadSource}' as source"), 'deleted_at', 'created_at'])
                ->toBase();
        }

        if ($queries === []) {
            /** @var Collection<int, array<string, mixed>> $empty */
            $empty = collect();

            return new Paginator(
                $empty,
                0,
                $perPage,
                $page,
                ['path' => request()->url(), 'query' => request()->query()],
            );
        }

        $union = array_shift($queries);
        foreach ($queries as $q) {
            $union = $union->unionAll($q);
        }

        $total = (int) DB::query()->fromSub($union, 'archived_operations')->count();

        /** @var Collection<int, stdClass> $slice */
        $slice = DB::query()
            ->fromSub($union, 'archived_operations')
            ->orderByDesc('deleted_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        $tripIds = array_values($slice
            ->where('source', self::SOURCE_OWN_FLEET)
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());

        $brokerLrIds = array_values($slice
            ->where('source', self::SOURCE_BROKER)
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());

        $partloadLrIds = array_values($slice
            ->where('source', self::SOURCE_PARTLOAD)
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());

        $trips = $tripIds === []
            ? collect()
            : Trip::onlyTrashed()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereIn('id', $tripIds)
                ->with($this->trips->archivedListRelations())
                ->get()
                ->keyBy('id');

        $lrIdsToLoad = array_values(array_unique([...$brokerLrIds, ...$partloadLrIds]));
        $loadedLrs = $lrIdsToLoad === []
            ? collect()
            : LorryReceipt::onlyTrashed()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereIn('workflow_context', [LrWorkflowContext::Broker->value, LrWorkflowContext::Partload->value])
                ->whereIn('id', $lrIdsToLoad)
                ->with([
                    'fromStation',
                    'toStation',
                    'vehicle' => fn ($q) => $q->withTrashed(),
                    'driver' => fn ($q) => $q->withTrashed(),
                    'billingCustomer' => fn ($q) => $q->withTrashed(),
                    'intendedPayee' => fn ($q) => $q->withTrashed(),
                    'lorryHire' => fn ($q) => $q->withTrashed()->with([
                        'transporter' => fn ($tq) => $tq->withTrashed(),
                    ]),
                ])
                ->get()
                ->keyBy('id');

        $tripLrIds = array_values($trips->pluck('lorry_receipt_id')->filter()->map(fn (mixed $id): string => (string) $id)->all());
        $allLrIds = array_values(array_unique([...$tripLrIds, ...$lrIdsToLoad]));

        $auditMeta = $this->auditLookup->forDeletedSubjects($company->id, [
            Trip::class => $tripIds,
            LorryReceipt::class => $allLrIds,
        ]);

        $timezone = CompanyBusinessClock::timezone($company);

        $rows = $slice->map(function (stdClass $entry) use ($trips, $loadedLrs, $auditMeta, $timezone, $mapOwnFleetTrip, $maySeeFreight): ?array {
            $id = (string) $entry->id;

            if ($entry->source === self::SOURCE_OWN_FLEET) {
                $trip = $trips->get($id);
                if (! $trip instanceof Trip) {
                    return null;
                }

                $audit = $auditMeta[Trip::class.':'.$trip->id]
                    ?? ($auditMeta[LorryReceipt::class.':'.$trip->lorry_receipt_id] ?? null);

                return $mapOwnFleetTrip($trip, $audit, $timezone);
            }

            $lr = $loadedLrs->get($id);
            if (! $lr instanceof LorryReceipt) {
                return null;
            }

            $audit = $auditMeta[LorryReceipt::class.':'.$lr->id] ?? null;

            return $entry->source === self::SOURCE_PARTLOAD
                ? $this->mapPartloadLrRow($lr, $audit, $timezone, $maySeeFreight)
                : $this->mapBrokerLrRow($lr, $audit, $timezone, $maySeeFreight);
        })->filter()->values();

        /** @var Collection<int, array<string, mixed>> $rows */
        return new Paginator(
            $rows,
            $total,
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()],
        );
    }

    /**
     * @return Builder<LorryReceipt>
     */
    private function buildLrArchivedQuery(
        Company $company,
        Branch $branch,
        LrWorkflowContext $context,
        ?string $status = null,
        ?string $query = null,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): Builder {
        $builder = LorryReceipt::onlyTrashed()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', $context->value);

        if ($status !== null && trim($status) !== '') {
            $builder->where('status', trim($status));
        }

        if ($fromDate !== null) {
            $builder->whereDate('lr_date', '>=', $fromDate);
        }

        if ($toDate !== null) {
            $builder->whereDate('lr_date', '<=', $toDate);
        }

        $q = trim((string) $query);
        if ($q !== '') {
            $builder->where(function (Builder $sub) use ($q): void {
                CaseInsensitiveLike::whereAnyContains($sub, ['lr_number', 'from_text', 'to_text'], $q)
                    ->orWhereHas('vehicle', function (Builder $v) use ($q): void {
                        $v->withTrashed();
                        CaseInsensitiveLike::whereContains($v, 'registration_number', $q);
                    })
                    ->orWhereHas('billingCustomer', function (Builder $p) use ($q): void {
                        $p->withTrashed();
                        CaseInsensitiveLike::whereContains($p, 'name', $q);
                    })
                    ->orWhereHas('intendedPayee', function (Builder $p) use ($q): void {
                        $p->withTrashed();
                        CaseInsensitiveLike::whereContains($p, 'name', $q);
                    })
                    ->orWhereHas('fromStation', function (Builder $s) use ($q): void {
                        CaseInsensitiveLike::whereContains($s, 'name', $q);
                    })
                    ->orWhereHas('toStation', function (Builder $s) use ($q): void {
                        CaseInsensitiveLike::whereContains($s, 'name', $q);
                    })
                    ->orWhereHas('lorryHire', function (Builder $hire) use ($q): void {
                        $hire->withTrashed()
                            ->where(function (Builder $hireSub) use ($q): void {
                                CaseInsensitiveLike::whereContains($hireSub, 'hire_number', $q)
                                    ->orWhereHas('transporter', function (Builder $t) use ($q): void {
                                        $t->withTrashed();
                                        CaseInsensitiveLike::whereContains($t, 'name', $q);
                                    });
                            });
                    });
            });
        }

        return $builder;
    }

    /**
     * @param  array{deleted_by_name: string|null, remark: string|null, audited_at: Carbon|null}|null  $audit
     * @return array<string, mixed>
     */
    private function mapBrokerLrRow(
        LorryReceipt $lr,
        ?array $audit,
        string $timezone,
        bool $maySeeFreight,
    ): array {
        $hire = $lr->lorryHire;
        $hireTransporterName = $hire?->transporter?->name;
        $transporterName = $hireTransporterName ?? $lr->intendedPayee?->name;
        $fromStation = $lr->fromStation?->name;
        $toStation = $lr->toStation?->name;
        $fromStationName = $fromStation ?? $lr->from_text;
        $toStationName = $toStation ?? $lr->to_text;

        $agreedFreight = $maySeeFreight ? DecimalMoney::normalize($lr->freight_total) : null;
        $hireFreight = $maySeeFreight && $hire !== null ? DecimalMoney::normalize($hire->freight_total) : null;
        $margin = $maySeeFreight && $hire !== null
            ? bcsub(DecimalMoney::normalize($lr->freight_total), DecimalMoney::normalize($hire->freight_total), 2)
            : null;

        return [
            'id' => $lr->id,
            'workflow_context' => self::SOURCE_BROKER,
            'workflow_label' => 'Broker',
            'lr_number' => $lr->lr_number,
            'lr_date' => $lr->lr_date?->format('d-m-Y'),
            'trip_type' => self::SOURCE_BROKER,
            'hire_number' => $hire?->hire_number,
            'transporter_name' => $transporterName,
            'customer_name' => $lr->billingCustomer?->name,
            'status' => $lr->status->value,
            'vehicle_registration' => $lr->vehicle?->registration_number,
            'driver_name' => $lr->driver?->name,
            'substitute_driver_name' => null,
            'from_station_name' => $fromStationName,
            'to_station_name' => $toStationName,
            'departure_at' => null,
            'actual_arrival_at' => $lr->delivered_at?->timezone($timezone)->format('d-m-Y H:i'),
            'agreed_freight' => $agreedFreight,
            'total_expenses' => $hireFreight,
            'trip_profit' => $margin,
            'deleted_at' => $lr->deleted_at?->timezone($timezone)->format('d-m-Y H:i'),
            'deleted_by_name' => $audit['deleted_by_name'] ?? null,
            'deletion_reason' => $audit['remark'] ?? null,
            'show_url' => route('branch.lorry-receipts.archived.show', [$lr->id], absolute: false),
        ];
    }

    /**
     * @param  array{deleted_by_name: string|null, remark: string|null, audited_at: Carbon|null}|null  $audit
     * @return array<string, mixed>
     */
    private function mapPartloadLrRow(
        LorryReceipt $lr,
        ?array $audit,
        string $timezone,
        bool $maySeeFreight,
    ): array {
        $fromStationName = $lr->fromStation->name ?? $lr->from_text;
        $toStationName = $lr->toStation->name ?? $lr->to_text;

        return [
            'id' => $lr->id,
            'workflow_context' => self::SOURCE_PARTLOAD,
            'workflow_label' => 'Partload',
            'lr_number' => $lr->lr_number,
            'lr_date' => $lr->lr_date?->format('d-m-Y'),
            'trip_type' => self::SOURCE_PARTLOAD,
            'hire_number' => null,
            'transporter_name' => null,
            'customer_name' => $lr->billingCustomer?->name,
            'status' => $lr->status->value,
            'vehicle_registration' => $lr->vehicle?->registration_number,
            'driver_name' => $lr->driver?->name,
            'substitute_driver_name' => null,
            'from_station_name' => $fromStationName,
            'to_station_name' => $toStationName,
            'departure_at' => null,
            'actual_arrival_at' => $lr->delivered_at?->timezone($timezone)->format('d-m-Y H:i'),
            'agreed_freight' => $maySeeFreight ? DecimalMoney::normalize($lr->freight_total) : null,
            'total_expenses' => null,
            'trip_profit' => null,
            'deleted_at' => $lr->deleted_at?->timezone($timezone)->format('d-m-Y H:i'),
            'deleted_by_name' => $audit['deleted_by_name'] ?? null,
            'deletion_reason' => $audit['remark'] ?? null,
            'show_url' => route('branch.partload.bilties.archived.show', [$lr->id], absolute: false),
        ];
    }
}
