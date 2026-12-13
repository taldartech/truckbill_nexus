<?php

declare(strict_types=1);

namespace App\Domains\E2e;

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\Crm\Lead;
use App\Models\DirectPaymentReceipt;
use App\Models\Enquiry;
use App\Models\GlLedger;
use App\Models\JobCard;
use App\Models\LinkedBiltyGroup;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadInwardRegister;
use App\Models\PartloadMainChallan;
use App\Models\Party;
use App\Models\PaymentIntent;
use App\Models\PlatformBillingProfile;
use App\Models\Role;
use App\Models\Station;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionInvoice;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketAttachment;
use App\Models\TransporterVoucher;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Support\Audit\AuditEntry;
use Database\Seeders\LocalDemoWorkspaceSeeder;
use Illuminate\Support\Str;

/**
 * Resolves Playwright global-UX dynamic GET routes against LocalDemoWorkspaceSeeder fixtures.
 *
 * @phpstan-type RouteInventoryRoute array{
 *     path: string,
 *     uri: string,
 *     name: string|null,
 *     module: string,
 *     sweepTier: string,
 * }
 * @phpstan-type ResolvedRouteFixture array{
 *     fixtureId: string,
 *     routeTemplate: string,
 *     uri: string,
 *     module: string,
 *     persona: string,
 *     resolution: 'resolved'|'not-applicable'|'blocked',
 *     resolvedPath: string|null,
 *     blockedReason: string|null,
 * }
 */
final class CertificationRouteFixtureResolver
{
    private readonly Company $company;

    private readonly Branch $branch;

    public function __construct(Company $company, Branch $branch)
    {
        $this->company = $company;
        $this->branch = $branch;
    }

    public static function forDemoAlpha(): ?self
    {
        $company = Company::query()
            ->where('name', LocalDemoWorkspaceSeeder::COMPANY_A_NAME)
            ->whereNull('deactivated_at')
            ->first();

        if ($company === null) {
            return null;
        }

        $branch = $company->branches()
            ->whereNull('deactivated_at')
            ->orderBy('created_at')
            ->first();

        if ($branch === null) {
            return null;
        }

        return new self($company, $branch);
    }

    /**
     * @param  list<RouteInventoryRoute>  $routes
     * @return list<ResolvedRouteFixture>
     */
    public function resolveDynamicRoutes(array $routes): array
    {
        $out = [];

        foreach ($routes as $route) {
            if ($route['sweepTier'] !== 'dynamic') {
                continue;
            }

            $out[] = $this->resolveOne($route);
        }

        return $out;
    }

    /**
     * @param  RouteInventoryRoute  $route
     * @return ResolvedRouteFixture
     */
    private function resolveOne(array $route): array
    {
        $fixtureId = $route['name'] ?? Str::slug(trim($route['path'], '/'), '.');
        $persona = $this->personaForModule($route['module'], $route['uri']);

        $nonPageReason = $this->nonPageDynamicReason($route['uri']);
        if ($nonPageReason !== null) {
            return $this->entry($route, $fixtureId, $persona, 'not-applicable', null, $nonPageReason);
        }

        $legacy = $this->legacyRedirectTarget($route['uri']);
        if ($legacy !== null) {
            return $this->entry($route, $fixtureId, $persona, 'resolved', $legacy, null);
        }

        $params = $this->extractParams($route['uri']);
        $values = [];
        foreach ($params as $param) {
            $value = $this->resolveParam($param, $route['uri']);
            if ($value === null) {
                return $this->entry(
                    $route,
                    $fixtureId,
                    $persona,
                    'blocked',
                    null,
                    "Missing demo fixture for parameter {{$param}}",
                );
            }
            $values[$param] = (string) $value;
        }

        $resolvedPath = '/'.preg_replace_callback(
            '/\{([^}]+)\}/',
            static function (array $matches) use ($values): string {
                $key = $matches[1];

                return $values[$key] ?? $matches[0];
            },
            $route['uri'],
        );

        return $this->entry($route, $fixtureId, $persona, 'resolved', $resolvedPath, null);
    }

    /**
     * @param  RouteInventoryRoute  $route
     * @param  'resolved'|'not-applicable'|'blocked'  $resolution
     * @return ResolvedRouteFixture
     */
    private function entry(
        array $route,
        string $fixtureId,
        string $persona,
        string $resolution,
        ?string $resolvedPath,
        ?string $blockedReason,
    ): array {
        return [
            'fixtureId' => $fixtureId,
            'routeTemplate' => $route['path'],
            'uri' => $route['uri'],
            'module' => $route['module'],
            'persona' => $persona,
            'resolution' => $resolution,
            'resolvedPath' => $resolvedPath,
            'blockedReason' => $blockedReason,
        ];
    }

    private function personaForModule(string $module, string $uri): string
    {
        if (str_starts_with($uri, 'admin/')) {
            return 'super-admin';
        }
        if (str_starts_with($uri, 'management/') || str_starts_with($uri, 'owner/') || $module === 'owner') {
            return 'owner';
        }
        if (str_starts_with($uri, 'reset-password/')) {
            return 'public';
        }

        return 'broker-branch';
    }

    private function nonPageDynamicReason(string $uri): ?string
    {
        if (preg_match('#/(proof|logo|memo-print|download)$#', $uri) === 1) {
            return 'Non-page download or binary response';
        }
        if (str_contains($uri, '/attachments/')) {
            return 'Non-page attachment download';
        }
        if ($uri === 'reset-password/{token}') {
            return 'Ephemeral password-reset token cannot be seeded deterministically';
        }
        if ($uri === 'branch/companies/{company}/branches/{branch}/{any?}') {
            return 'Legacy branch UUID entry — intentional workspace gate redirect';
        }
        if (str_contains($uri, 'subscription/checkout/{subscription}')) {
            return 'Legacy subscription checkout URI is shadowed by PaymentIntent checkout binding';
        }

        return null;
    }

    private function legacyRedirectTarget(string $uri): ?string
    {
        if ($uri === 'owner/{any?}') {
            return '/management';
        }
        if ($uri === 'branch/{any?}') {
            return '/operations';
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function extractParams(string $uri): array
    {
        preg_match_all('/\{([^}]+)\}/', $uri, $matches);

        return $matches[1];
    }

    private function resolveParam(string $param, string $uri): ?string
    {
        $companyId = $this->company->id;
        $branchId = $this->branch->id;
        $fixtureRoot = 'demo-broker:'.$companyId;
        $partloadPrefix = 'demo-partload:'.$companyId.':';

        return match ($param) {
            'company' => $companyId,
            'branch' => $branchId,
            'any?' => '',
            'lorryReceipt' => $this->resolveLorryReceiptId($uri, $fixtureRoot, $partloadPrefix),
            'lorryHire' => LorryHire::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->value('id'),
            'trip' => $this->resolveTripId($uri),
            'party' => $this->resolvePartyId($uri),
            'vehicle' => $this->resolveVehicleId($uri),
            'station' => Station::query()
                ->where('owner_user_id', $this->company->owner_user_id)
                ->whereNull('deleted_at')
                ->orderBy('created_at')
                ->value('id'),
            'bankCashAccount' => BankCashAccount::query()
                ->where('company_id', $companyId)
                ->whereNull('deleted_at')
                ->orderBy('created_at')
                ->value('id'),
            'enquiry' => Enquiry::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->value('id'),
            'brokerInvoice' => $this->resolveBrokerInvoiceId($uri),
            'linkedBiltyGroup' => LinkedBiltyGroup::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->value('id'),
            'voucher' => TransporterVoucher::query()
                ->where('company_id', $companyId)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->value('id'),
            'partloadChallan' => PartloadChallan::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->value('id'),
            'partloadMainChallan' => PartloadMainChallan::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->value('id'),
            'partloadInward' => PartloadInwardRegister::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->value('id'),
            'partloadDeliveryReceipt' => PartloadDeliveryReceipt::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->value('id'),
            'glLedger' => GlLedger::query()
                ->where('company_id', $companyId)
                ->orderBy('name')
                ->value('id'),
            'accountingVoucher' => AccountingVoucher::query()
                ->where('company_id', $companyId)
                ->orderByDesc('created_at')
                ->value('id'),
            'jobCard' => JobCard::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->orderByDesc('created_at')
                ->value('id'),
            'document' => VehicleDocument::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->orderByDesc('created_at')
                ->value('id'),
            'membership' => CompanyMembership::query()
                ->where('company_id', $companyId)
                ->orderBy('created_at')
                ->value('id'),
            'user' => $this->resolveUserId($uri),
            'lead' => Lead::query()->orderByDesc('created_at')->value('id'),
            'ticket' => $this->resolveTicketId($uri),
            'attachment' => $this->resolveAttachmentId($uri),
            'profile' => PlatformBillingProfile::query()->orderBy('created_at')->value('id'),
            'receipt' => DirectPaymentReceipt::query()->orderByDesc('created_at')->value('id'),
            'invoice' => $this->resolveInvoiceId($uri),
            'subscription' => CompanySubscription::query()
                ->where('company_id', $companyId)
                ->orderByDesc('created_at')
                ->value('id'),
            'intent' => PaymentIntent::query()
                ->where('company_id', $companyId)
                ->where('status', '!=', 'paid')
                ->orderByDesc('created_at')
                ->value('id'),
            'version' => SubscriptionCatalogueVersion::query()->orderByDesc('created_at')->value('id'),
            'role' => Role::query()->orderBy('created_at')->value('id'),
            'uuid' => $this->resolveAuditUuid($uri),
            'parentType' => 'lorry_receipt',
            'parentId' => LorryReceipt::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->value('id'),
            default => null,
        };
    }

    private function resolveLorryReceiptId(string $uri, string $fixtureRoot, string $partloadPrefix): ?string
    {
        $companyId = $this->company->id;
        $branchId = $this->branch->id;

        if (str_contains($uri, '/archived/')) {
            $archived = LorryReceipt::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->onlyTrashed()
                ->orderByDesc('deleted_at');
            if (str_starts_with($uri, 'partload/bilties/')) {
                $archived->where('external_gr_number', 'like', $partloadPrefix.'%');
            } else {
                $archived->where('workflow_context', LrWorkflowContext::Broker);
            }

            return $archived->value('id');
        }

        if (str_starts_with($uri, 'partload/bilties/')) {
            $partload = LorryReceipt::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->where('external_gr_number', 'like', $partloadPrefix.'%')
                ->whereNull('deleted_at');
            if (str_contains($uri, '/edit')) {
                $partload->where('status', LrStatus::Pending);
            }

            return $partload->orderByDesc('created_at')->value('id');
        }

        $marker = str_contains($uri, 'broker/') ? $fixtureRoot.':active' : null;
        if ($marker !== null) {
            $id = LorryReceipt::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->where('external_gr_number', $marker)
                ->whereNull('deleted_at')
                ->value('id');
            if ($id !== null) {
                return $id;
            }
        }

        $query = LorryReceipt::query()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->whereNull('deleted_at');
        if (str_contains($uri, 'create-lorry-hire')) {
            $query->where('workflow_context', LrWorkflowContext::Broker);
        }
        if (str_contains($uri, '/edit')) {
            $query->where('status', LrStatus::Pending);
        }

        return $query->orderByDesc('created_at')->value('id');
    }

    private function resolveUserId(string $uri): ?string
    {
        if (str_starts_with($uri, 'admin/identities/')) {
            return $this->stringId(
                User::query()->where('email', 'sa.demo.lifecycle@demo.test')->value('id'),
            );
        }

        return $this->stringId(
            User::query()
                ->where('email', LocalDemoWorkspaceSeeder::OPERATOR_A_EMAIL)
                ->value('id'),
        ) ?? $this->stringId(
            User::query()
                ->where('email', LocalDemoWorkspaceSeeder::OWNER_A_EMAIL)
                ->value('id'),
        );
    }

    private function resolveAuditUuid(string $uri): ?string
    {
        if (str_starts_with($uri, 'admin/')) {
            return AuditEntry::query()->orderByDesc('created_at')->value('uuid');
        }

        return AuditEntry::query()
            ->where('company_id', $this->company->id)
            ->where('is_internal', false)
            ->orderByDesc('created_at')
            ->value('uuid');
    }

    private function stringId(mixed $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return (string) $id;
    }

    private function resolveTicketId(string $uri): ?string
    {
        if (str_starts_with($uri, 'admin/crm/tickets/')) {
            return SupportTicket::query()
                ->where('source', SupportTicketSource::CrmCompat->value)
                ->orderByDesc('created_at')
                ->value('id');
        }

        return SupportTicket::query()
            ->where('company_id', $this->company->id)
            ->orderByDesc('created_at')
            ->value('id');
    }

    private function resolveAttachmentId(string $uri): ?string
    {
        return SupportTicketAttachment::query()
            ->orderByDesc('created_at')
            ->value('id');
    }

    private function resolvePartyId(string $uri): ?string
    {
        if (str_starts_with($uri, 'drivers/')) {
            return Party::query()
                ->where('company_id', $this->company->id)
                ->whereNull('deleted_at')
                ->whereHas(
                    'roles',
                    fn ($query) => $query->where('role', PartyRoleType::Driver->value),
                )
                ->orderBy('created_at')
                ->value('id');
        }

        return Party::query()
            ->where('company_id', $this->company->id)
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->value('id');
    }

    private function resolveBrokerInvoiceId(string $uri): ?string
    {
        $query = BrokerInvoice::query()
            ->where('company_id', $this->company->id)
            ->where('branch_id', $this->branch->id);

        if (str_contains($uri, '/archived/')) {
            return $query->onlyTrashed()->orderByDesc('deleted_at')->value('id');
        }

        return $query->whereNull('deleted_at')->orderByDesc('created_at')->value('id');
    }

    private function resolveTripId(string $uri): ?string
    {
        $query = Trip::query()
            ->where('company_id', $this->company->id)
            ->where('branch_id', $this->branch->id);

        if (str_contains($uri, '/archived/')) {
            return $query->onlyTrashed()->orderByDesc('deleted_at')->value('id');
        }

        return $query->whereNull('deleted_at')->orderByDesc('created_at')->value('id');
    }

    private function resolveVehicleId(string $uri): ?string
    {
        $query = Vehicle::query()
            ->where('company_id', $this->company->id)
            ->where('branch_id', $this->branch->id);

        if (str_contains($uri, '/archived/')) {
            return $query->onlyTrashed()->orderByDesc('deleted_at')->value('id');
        }

        return $query->whereNull('deleted_at')->orderBy('created_at')->value('id');
    }

    private function resolveInvoiceId(string $uri): ?string
    {
        if (str_contains($uri, 'subscription')) {
            return SubscriptionInvoice::query()
                ->where('company_id', $this->company->id)
                ->orderByDesc('created_at')
                ->value('id');
        }

        return BrokerInvoice::query()
            ->where('company_id', $this->company->id)
            ->orderByDesc('created_at')
            ->value('id');
    }
}
