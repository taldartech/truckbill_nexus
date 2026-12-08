<?php

namespace App\Support\Audit;

use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\TransporterVoucher;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Present audit entries for Owner / Internal UI with redacted diffs.
 */
final class AuditPresentationService
{
    public function __construct(
        private readonly SensitiveFieldFilter $sensitiveFieldFilter = new SensitiveFieldFilter,
        private readonly AuditChangeDiff $changeDiff = new AuditChangeDiff,
        private readonly AuditSubjectCatalog $catalog = new AuditSubjectCatalog,
    ) {}

    /**
     * @param  list<AuditEntry>  $entries
     * @return array{
     *     lrs: array<string, LorryReceipt>,
     *     hires: array<string, LorryHire>,
     *     vouchers: array<string, TransporterVoucher>,
     *     invoices: array<string, BrokerInvoice>,
     *     companies: array<string, string>,
     *     branches: array<string, string>
     * }
     */
    public function loadContext(array $entries): array
    {
        $lrIds = [];
        $hireIds = [];
        $voucherIds = [];
        $invoiceIds = [];
        $companyIds = [];
        $branchIds = [];

        foreach ($entries as $entry) {
            if (is_string($entry->company_id) && Str::isUuid($entry->company_id)) {
                $companyIds[] = $entry->company_id;
            }
            if (is_string($entry->branch_id) && Str::isUuid($entry->branch_id)) {
                $branchIds[] = $entry->branch_id;
            }

            if (! Str::isUuid($entry->subject_id)) {
                continue;
            }

            $base = class_basename($entry->subject_type);
            if ($base === 'LorryReceipt' || in_array($entry->subject_type, ['lorry_receipt', 'partload_bilty'], true)) {
                $lrIds[] = $entry->subject_id;
            } elseif ($base === 'LorryHire' || in_array($entry->subject_type, ['lorry_hire', 'freight_booking'], true)) {
                $hireIds[] = $entry->subject_id;
            } elseif ($base === 'TransporterVoucher' || in_array($entry->subject_type, ['transporter_voucher', 'voucher_payment'], true)) {
                $voucherIds[] = $entry->subject_id;
            } elseif ($base === 'BrokerInvoice' || $entry->subject_type === 'broker_invoice') {
                $invoiceIds[] = $entry->subject_id;
            }
        }

        $companyIds = array_values(array_unique($companyIds));

        $vouchers = $voucherIds === []
            ? []
            : TransporterVoucher::withTrashed()
                ->when($companyIds !== [], fn ($q) => $q->whereIn('company_id', $companyIds))
                ->whereIn('id', array_unique($voucherIds))
                ->get()->keyBy('id')->all();

        foreach ($vouchers as $voucher) {
            if (Str::isUuid((string) $voucher->lorry_hire_id)) {
                $hireIds[] = $voucher->lorry_hire_id;
            }
        }

        $hires = $hireIds === []
            ? []
            : LorryHire::withTrashed()
                ->when($companyIds !== [], fn ($q) => $q->whereIn('company_id', $companyIds))
                ->whereIn('id', array_unique($hireIds))
                ->get()->keyBy('id')->all();

        foreach ($hires as $hire) {
            if (Str::isUuid((string) $hire->lorry_receipt_id)) {
                $lrIds[] = $hire->lorry_receipt_id;
            }
        }

        $lrs = $lrIds === []
            ? []
            : LorryReceipt::withTrashed()
                ->when($companyIds !== [], fn ($q) => $q->whereIn('company_id', $companyIds))
                ->whereIn('id', array_unique($lrIds))
                ->get()->keyBy('id')->all();

        $invoices = $invoiceIds === []
            ? []
            : BrokerInvoice::withTrashed()
                ->when($companyIds !== [], fn ($q) => $q->whereIn('company_id', $companyIds))
                ->whereIn('id', array_unique($invoiceIds))
                ->get()->keyBy('id')->all();

        $companies = $companyIds === []
            ? []
            : Company::query()->whereIn('id', $companyIds)->pluck('name', 'id')->all();

        $branches = $branchIds === []
            ? []
            : Branch::query()->whereIn('id', array_unique($branchIds))->pluck('name', 'id')->all();

        return [
            'lrs' => $lrs,
            'hires' => $hires,
            'vouchers' => $vouchers,
            'invoices' => $invoices,
            'companies' => $companies,
            'branches' => $branches,
        ];
    }

    /**
     * @param  array{
     *     lrs: array<string, LorryReceipt>,
     *     hires: array<string, LorryHire>,
     *     vouchers: array<string, TransporterVoucher>,
     *     invoices: array<string, BrokerInvoice>,
     *     companies: array<string, string>,
     *     branches: array<string, string>
     * }  $context
     * @return array<string, mixed>
     */
    public function presentListRow(AuditEntry $entry, array $context, ?string $detailUrl = null, ?string $companyAuditUrl = null): array
    {
        $before = $this->sensitiveFieldFilter->filter(is_array($entry->before) ? $entry->before : null) ?? [];
        $after = $this->sensitiveFieldFilter->filter(is_array($entry->after) ? $entry->after : null) ?? [];
        $diff = $this->changeDiff->withPresentedRows($this->changeDiff->diff($before, $after));
        $labels = $this->subjectLabels($entry, $context, $after, $before);

        return [
            'id' => $entry->id,
            'uuid' => $entry->uuid,
            'action' => $entry->action,
            'module' => $entry->module,
            'submodule' => $entry->submodule,
            'record_number' => $entry->record_number ?? $labels['record_name'],
            'subject_type' => class_basename($entry->subject_type),
            'subject_type_raw' => $entry->subject_type,
            'subject_id' => $entry->subject_id,
            'subject_label' => $labels['subject_label'],
            'summary' => $labels['summary'],
            'changed_fields' => $diff['changed_fields'],
            'changed_field_count' => $diff['changed_field_count'],
            'remark' => $entry->remark ?? $entry->cancellation_reason,
            'actor_type' => $entry->actor_type,
            'actor_id' => $entry->actor_id,
            'actor_label' => $entry->actor_label ?? $entry->actor_id,
            'actor_role_snapshot' => $entry->actor_role_snapshot,
            'created_at' => $entry->created_at?->toIso8601String(),
            'company' => [
                'id' => $entry->company_id,
                'name' => $context['companies'][$entry->company_id] ?? '—',
            ],
            'branch' => [
                'id' => $entry->branch_id,
                'name' => $entry->branch_id !== null
                    ? ($context['branches'][$entry->branch_id] ?? '—')
                    : '—',
            ],
            'is_internal' => (bool) $entry->is_internal,
            'owner_id' => $entry->owner_id,
            'correlation_id' => $entry->correlation_id,
            'detail_url' => $detailUrl,
            'company_audit_url' => $companyAuditUrl,
        ];
    }

    /**
     * @param  array{
     *     lrs?: array<string, LorryReceipt>,
     *     hires?: array<string, LorryHire>,
     *     vouchers?: array<string, TransporterVoucher>,
     *     invoices?: array<string, BrokerInvoice>,
     *     companies?: array<string, string>,
     *     branches?: array<string, string>
     * }|null  $context
     * @return array<string, mixed>
     */
    public function presentDetail(AuditEntry $entry, ?array $context = null): array
    {
        $context ??= $this->loadContext([$entry]);
        $row = $this->presentListRow($entry, $context);
        $before = $this->sensitiveFieldFilter->filter(is_array($entry->before) ? $entry->before : null);
        $after = $this->sensitiveFieldFilter->filter(is_array($entry->after) ? $entry->after : null);
        $diff = $this->changeDiff->withPresentedRows($this->changeDiff->diff($before, $after));

        return [
            ...$row,
            'cancellation_reason' => $entry->cancellation_reason,
            'cancellation_at' => $entry->cancellation_at?->toIso8601String(),
            'diff' => [
                'rows' => array_map(static fn (array $change): array => [
                    'field' => $change['path'],
                    'previous' => $change['previous'],
                    'revised' => $change['revised'],
                    'kind' => $change['kind'],
                ], $diff['rows']),
                'added' => $diff['added'],
                'removed' => $diff['removed'],
                'modified' => $diff['modified'],
                'changed_field_count' => $diff['changed_field_count'],
            ],
            'before' => $before,
            'after' => $after,
        ];
    }

    /**
     * @return array{modules: list<string>, submodules: list<string>, subject_types: list<array{value: string, label: string}>, actions: list<string>}
     */
    public function filterOptions(): array
    {
        return [
            'modules' => $this->catalog->moduleOptions(),
            'submodules' => $this->catalog->submoduleOptions(),
            'subject_types' => array_map(
                static fn (array $option): array => [
                    'value' => $option['value'],
                    'label' => $option['label'],
                ],
                $this->catalog->subjectTypeOptions(),
            ),
            'actions' => array_map(
                static fn (AuditAction $action): string => $action->value,
                AuditAction::cases(),
            ),
            'actor_types' => ['user', 'system'],
            'scopes' => ['platform', 'company'],
        ];
    }

    /**
     * @param  Collection<int, Company>  $companies
     * @return array<string, string>
     */
    public function companyNameMap(Collection $companies): array
    {
        return $companies->mapWithKeys(
            fn (Company $company): array => [$company->id => $company->name],
        )->all();
    }

    /**
     * @param  array{
     *     lrs: array<string, LorryReceipt>,
     *     hires: array<string, LorryHire>,
     *     vouchers: array<string, TransporterVoucher>,
     *     invoices: array<string, BrokerInvoice>,
     *     companies: array<string, string>,
     *     branches: array<string, string>
     * }  $context
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $before
     * @return array{subject_label: string, summary: string, record_name: string}
     */
    private function subjectLabels(AuditEntry $entry, array $context, array $after, array $before): array
    {
        $base = class_basename($entry->subject_type);
        $subjectLabel = Str::headline($entry->submodule ?? $base);
        $recordName = $entry->record_number ?? $entry->subject_id;
        $lrRef = null;

        if ($base === 'LorryReceipt' || in_array($entry->subject_type, ['lorry_receipt', 'partload_bilty'], true)) {
            $subjectLabel = $entry->subject_type === 'partload_bilty' ? 'Partload Bilty' : 'Bilty (Lorry Receipt)';
            $lr = $context['lrs'][$entry->subject_id] ?? null;
            $num = $lr !== null ? $lr->lr_number : ($after['lr_number'] ?? $before['lr_number'] ?? $entry->record_number);
            $recordName = is_string($num) && $num !== '' ? 'LR '.$num : $recordName;
        } elseif ($base === 'LorryHire' || in_array($entry->subject_type, ['lorry_hire', 'freight_booking'], true)) {
            $subjectLabel = 'Lorry Hire';
            $hire = $context['hires'][$entry->subject_id] ?? null;
            $num = $hire !== null ? $hire->hire_number : ($after['hire_number'] ?? $before['hire_number'] ?? $entry->record_number);
            $lr = $hire !== null ? ($context['lrs'][$hire->lorry_receipt_id] ?? null) : null;
            $lrRef = $lr?->lr_number;
            $recordName = is_string($num) && $num !== '' ? $num : $recordName;
        } elseif ($base === 'TransporterVoucher' || in_array($entry->subject_type, ['transporter_voucher', 'voucher_payment'], true)) {
            $subjectLabel = 'Voucher Payment';
            $voucher = $context['vouchers'][$entry->subject_id] ?? null;
            $num = $voucher !== null ? $voucher->voucher_number : ($after['voucher_number'] ?? $before['voucher_number'] ?? $entry->record_number);
            $hire = $voucher !== null ? ($context['hires'][$voucher->lorry_hire_id] ?? null) : null;
            $lr = $hire !== null ? ($context['lrs'][$hire->lorry_receipt_id] ?? null) : null;
            $lrRef = $lr?->lr_number;
            $recordName = is_string($num) && $num !== '' ? $num : $recordName;
        } elseif ($base === 'BrokerInvoice' || $entry->subject_type === 'broker_invoice') {
            $subjectLabel = 'Broker Invoice';
            $invoice = $context['invoices'][$entry->subject_id] ?? null;
            $num = $invoice !== null ? $invoice->invoice_number : ($after['invoice_number'] ?? $before['invoice_number'] ?? $entry->record_number);
            $recordName = is_string($num) && $num !== '' ? $num : $recordName;
        } elseif ($base === 'Party' || $entry->subject_type === 'party') {
            $subjectLabel = 'Party';
            $num = $after['name'] ?? $before['name'] ?? $entry->record_number;
            $recordName = is_string($num) && $num !== '' ? $num : $recordName;
        }

        $verb = match ($entry->action) {
            'created' => 'created',
            'updated' => 'updated',
            'deleted', 'soft_deleted' => 'deleted',
            'cancelled' => 'cancelled',
            default => str_replace('_', ' ', $entry->action),
        };

        $summary = trim(sprintf(
            '%s %s was %s%s.',
            $subjectLabel,
            $recordName !== '' ? $recordName : 'record',
            $verb,
            $lrRef !== null ? ' for LR '.$lrRef : '',
        ));

        return [
            'subject_label' => $subjectLabel,
            'summary' => $summary,
            'record_name' => is_string($recordName) ? $recordName : (string) $entry->subject_id,
        ];
    }
}
