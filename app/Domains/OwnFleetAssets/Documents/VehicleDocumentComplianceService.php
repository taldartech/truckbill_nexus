<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Documents;

use App\Domains\Master\Support\MasterAccess;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Enums\DocumentCompliancePolicy;
use App\Domains\OwnFleetAssets\Enums\VehicleDocumentStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

final class VehicleDocumentComplianceService
{
    public function __construct(
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * Evaluate current compliance warnings and blocking issues per vehicle ID (§20).
     *
     * @param  list<string>  $vehicleIds
     * @return array<string, array{
     *     warnings: list<string>,
     *     blocking_issues: list<string>,
     *     expiring_count: int,
     *     expired_count: int
     * }>
     */
    public function evaluateForVehicles(Company $company, array $vehicleIds, ?CarbonInterface $asOf = null): array
    {
        if ($vehicleIds === []) {
            return [];
        }

        $resolver = app(CompanyCapabilityResolver::class);
        if (! $resolver->allowsRead($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)) {
            return [];
        }

        $today = $asOf !== null
            ? CarbonImmutable::instance($asOf)->startOfDay()
            : CompanyBusinessClock::now($company)->startOfDay();

        $docs = VehicleDocument::query()
            ->with('documentType')
            ->where('company_id', $company->id)
            ->whereIn('vehicle_id', array_values(array_unique($vehicleIds)))
            ->where('is_current', true)
            ->whereNull('deleted_at')
            ->get();

        $summary = [];
        foreach ($docs as $doc) {
            $type = $doc->documentType;
            if ($type === null || ! $type->is_active || ! $type->is_expiry_applicable) {
                continue;
            }

            $status = $doc->derivedStatus($today);
            if ($status !== VehicleDocumentStatus::Expired && $status !== VehicleDocumentStatus::ExpiringSoon) {
                continue;
            }

            $vid = $doc->vehicle_id;
            $summary[$vid] ??= [
                'warnings' => [],
                'blocking_issues' => [],
                'expiring_count' => 0,
                'expired_count' => 0,
            ];

            $expiryLabel = $doc->expiry_date?->format('d M Y') ?? '—';
            if ($status === VehicleDocumentStatus::Expired) {
                $summary[$vid]['expired_count']++;
                $message = "{$type->name} expired on {$expiryLabel}";
                if ($type->compliance_policy === DocumentCompliancePolicy::Block) {
                    $summary[$vid]['blocking_issues'][] = $message;
                } elseif ($type->compliance_policy === DocumentCompliancePolicy::Warn) {
                    $summary[$vid]['warnings'][] = $message;
                }
            } else {
                $summary[$vid]['expiring_count']++;
                if ($type->compliance_policy !== DocumentCompliancePolicy::Ignore) {
                    $summary[$vid]['warnings'][] = "{$type->name} expiring on {$expiryLabel}";
                }
            }
        }

        return $summary;
    }

    /**
     * Assert compliance for OwnFleet operational allocation (Trip / Bilty).
     * Never silently blocks unless the configured DocumentType policy is `block`.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string> Non-blocking warnings
     */
    public function assertOperationalCompliance(
        Company $company,
        ?Branch $branch,
        Vehicle $vehicle,
        User $actor,
        array $payload = [],
    ): array {
        if ($vehicle->ownership !== VehicleOwnership::Own) {
            return [];
        }

        $eval = $this->evaluateForVehicles($company, [$vehicle->id])[$vehicle->id] ?? null;
        if ($eval === null) {
            return [];
        }

        if ($eval['blocking_issues'] !== []) {
            $override = filter_var($payload['allow_document_compliance_override'] ?? false, FILTER_VALIDATE_BOOL);
            $canOverride = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_FINANCIAL_APPROVE, $company, $branch)
                || $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_MANAGE_SETTINGS, $company, $branch);

            if (! $override || ! $canOverride) {
                throw ValidationException::withMessages([
                    'vehicle_id' => 'Vehicle '.$vehicle->registration_number.' has blocking expired compliance document(s): '
                        .implode('; ', $eval['blocking_issues']).'.',
                ]);
            }

            $remark = trim((string) ($payload['document_compliance_override_remark'] ?? ''));
            if ($remark === '') {
                throw ValidationException::withMessages([
                    'document_compliance_override_remark' => 'An audit remark is required to override blocking document compliance.',
                ]);
            }

            $this->masterAccess->withTenant($actor, $company, $branch, function () use ($vehicle, $remark, $eval): void {
                $this->audit->write(
                    AuditAction::Updated,
                    Vehicle::class,
                    $vehicle->id,
                    remark: 'Audited document compliance override: '.$remark,
                    before: ['blocking_issues' => $eval['blocking_issues']],
                    after: ['override_approved' => true],
                );
            });
        }

        return $eval['warnings'];
    }
}
